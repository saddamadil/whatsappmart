<?php

namespace App\Jobs;

use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Message;
use App\Services\Campaigns\AudienceBuilder;
use App\Services\Campaigns\CampaignService;
use App\Services\Campaigns\Personalizer;
use App\Services\Campaigns\SendLimiter;
use App\Services\WhatsApp\GraphException;
use App\Services\WhatsApp\TemplateValidationException;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one campaign message.
 *
 * Duplicate-send protection: the recipient row is claimed with a conditional UPDATE
 * (queued -> sending), so a job delivered twice, or re-queued by resume, sends at most once.
 * A recipient is never re-sent after an unknown outcome (worker killed, no response from Meta),
 * because Meta may already have accepted it.
 */
class SendWhatsAppMessageJob implements ShouldQueue
{
    use Queueable;

    /** Waiting for rate or 24-hour capacity uses release(); errors are handled inside handle(). */
    public int $maxExceptions = 3;

    public int $timeout = 30;

    /** Graph errors that affect every message of the campaign: pause instead of failing recipients one by one. */
    private const PAUSE_CODES = [132000, 132001, 132005, 132007, 132012, 132015, 132016, 131031, 131042, 368];

    public function __construct(public int $recipientId)
    {
        $this->onQueue('whatsapp-send');
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(48);
    }

    public function handle(WhatsAppService $wa, Personalizer $personalizer, SendLimiter $limiter, CampaignService $campaigns): void
    {
        $r = CampaignRecipient::find($this->recipientId);
        if (! $r || $r->status !== 'queued') {
            return;
        }
        $campaign = Campaign::with(['account.credential', 'template'])->find($r->campaign_id);
        if (! $campaign || $campaign->status !== CampaignStatus::Sending) {
            if ($campaign && in_array($campaign->status, [CampaignStatus::Cancelled, CampaignStatus::Failed], true)) {
                $this->setStatus($r->id, 'queued', 'cancelled');
            }

            return; // paused: resume re-queues it
        }

        // Claim. Only one job can move this row from queued to sending.
        $claimed = DB::table('campaign_recipients')->where('id', $r->id)->where('status', 'queued')
            ->update(['status' => 'sending', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        $r->refresh();

        $account = $campaign->account;
        $template = $campaign->template;

        // Consent and suppression are checked again right before sending.
        $contact = DB::table('contacts')->leftJoin('suppression_list as sup', 'sup.phone_e164', '=', 'contacts.phone_e164')
            ->where('contacts.id', $r->contact_id)
            ->selectRaw('contacts.*, '.app(AudienceBuilder::class)->reasonSql($template).' as skip_reason')
            ->first();
        if (! $contact || $contact->skip_reason) {
            $this->skip($r, $contact->skip_reason ?? 'invalid', $campaign);

            return;
        }

        $custom = $personalizer->customValues([$contact->id])[$contact->id] ?? [];
        $p = $personalizer->valuesFor($campaign, $template, $contact, $custom);
        if ($p['missing']) {
            $this->skip($r, 'missing_variable', $campaign, 'No value for '.implode(', ', $p['missing']));

            return;
        }

        // Rolling 24-hour unique-recipient limit (Meta's messaging limit).
        $slot = $limiter->reserveRecipient($account, $r->phone_e164);
        if (! $slot['ok']) {
            $this->setStatus($r->id, 'sending', 'queued');
            if ($slot['retry_after'] === 0) {
                $campaigns->pause($campaign, 'Meta\'s messaging limit for this number is unknown. Refresh the WhatsApp connection, then resume.');

                return;
            }
            $this->release(min(900, max(60, $slot['retry_after'])));

            return;
        }

        try {
            $result = $limiter->throttle($account, fn () => ['r' => $wa->sendTemplateMessage($account, $r->phone_e164, $template, $p['values'])]);
        } catch (TemplateValidationException $e) {
            $this->giveBack($limiter, $account, $r, $slot);
            $this->fail($r, $campaign, 'invalid_parameter', implode(' ', $e->errors));

            return;
        } catch (GraphException $e) {
            $this->giveBack($limiter, $account, $r, $slot);
            $this->graphError($e, $r, $campaign, $campaigns);

            return;
        } catch (ConnectionException $e) {
            // No answer from Meta: it may or may not have accepted the message. Never send twice.
            $this->fail($r, $campaign, 'no_response', 'Meta did not answer in time. Not retried, to avoid sending the message twice.');

            return;
        }

        if ($result === null) { // no per-second slot came free: try again shortly
            $this->giveBack($limiter, $account, $r, $slot);
            $this->setStatus($r->id, 'sending', 'queued');
            $this->release(1);

            return;
        }

        $sent = $result['r'];
        try {
            $this->recordSent($r, $campaign, $account, $template, $sent, $p);
        } catch (Throwable $e) {
            // Meta accepted the message but saving failed. Never leave it looking unsent: mark the
            // recipient submitted with Meta's id in the error text, and log it for follow-up.
            Log::critical('campaign.sent_but_not_saved', ['recipient_id' => $r->id, 'wamid' => $sent['wamid'], 'error' => $e->getMessage()]);
            DB::table('campaign_recipients')->where('id', $r->id)->update([
                'status' => 'submitted', 'submitted_at' => now(), 'error_code' => 'save_failed',
                'error_message' => mb_substr("Accepted by Meta as {$sent['wamid']}, but saving the message failed: ".$e->getMessage(), 0, 1000), 'updated_at' => now(),
            ]);
            $this->bump($campaign->id, 'submitted_count');
            $this->maybeFinish($campaign->id, $campaigns);

            return;
        }
        $this->bump($campaign->id, 'submitted_count');

        $this->maybeFinish($campaign->id, $campaigns);
    }

    private function recordSent(CampaignRecipient $r, Campaign $campaign, $account, $template, array $sent, array $p): void
    {
        DB::transaction(function () use ($r, $campaign, $account, $template, $sent, $p) {
            $message = Message::create([
                'campaign_id' => $campaign->id, 'contact_id' => $r->contact_id, 'whatsapp_account_id' => $account->id,
                'template_id' => $template->id, 'whatsapp_message_id' => $sent['wamid'], 'message_type' => 'template',
                'transport' => $sent['transport'], 'purpose' => 'campaign', 'direction' => 'outbound', 'status' => 'accepted',
            ]);
            DB::table('campaign_recipients')->where('id', $r->id)->update([
                'status' => 'submitted', 'message_id' => $message->id, 'submitted_at' => now(),
                'values_json' => json_encode($p['values']), 'error_code' => null, 'error_message' => null, 'updated_at' => now(),
            ]);
            $this->batchProgress($r);
        }, 5);
    }

    private function graphError(GraphException $e, CampaignRecipient $r, Campaign $campaign, CampaignService $campaigns): void
    {
        if ($e->isAuthError() || in_array($e->graphCode, self::PAUSE_CODES, true)) {
            $this->setStatus($r->id, 'sending', 'queued');
            $campaigns->pause($campaign, 'Paused automatically: '.$e->friendly());

            return;
        }
        if ($e->isTransient()) {
            $max = max(1, (int) config('campaigns.max_attempts'));
            if ($r->attempts < $max) {
                $base = (int) config('campaigns.retry_base_seconds');
                $delay = min((int) config('campaigns.retry_max_seconds'), $base * (2 ** ($r->attempts - 1)));
                $delay += random_int(0, (int) ceil($delay * 0.3)); // jitter spreads retries out
                DB::table('campaign_recipients')->where('id', $r->id)->update([
                    'status' => 'queued', 'error_code' => (string) $e->graphCode, 'error_message' => mb_substr($e->friendly(), 0, 1000), 'updated_at' => now(),
                ]);
                self::dispatch($r->id)->onQueue('message-retry')->delay(now()->addSeconds($delay));

                return;
            }
            $this->fail($r, $campaign, (string) ($e->graphCode ?? $e->httpStatus), 'Gave up after '.$r->attempts.' attempts. '.$e->friendly());

            return;
        }
        $this->fail($r, $campaign, (string) ($e->graphCode ?? $e->httpStatus), $e->friendly());
    }

    private function skip(CampaignRecipient $r, string $reason, Campaign $campaign, ?string $detail = null): void
    {
        DB::transaction(function () use ($r, $reason, $detail) {
            DB::table('campaign_recipients')->where('id', $r->id)->update([
                'status' => 'skipped', 'skip_reason' => $reason, 'error_message' => $detail, 'updated_at' => now(),
            ]);
            $this->batchProgress($r);
        }, 3);
        $this->bump($campaign->id, 'skipped_count');
        $this->maybeFinish($campaign->id, app(CampaignService::class));
    }

    /** Failed before Meta accepted it. Kept with the reason; the campaign report lists these. */
    private function fail(CampaignRecipient $r, Campaign $campaign, string $code, string $message): void
    {
        DB::transaction(function () use ($r, $code, $message) {
            DB::table('campaign_recipients')->where('id', $r->id)->update([
                'status' => 'failed', 'error_code' => mb_substr($code, 0, 20), 'error_message' => mb_substr($message, 0, 1000), 'updated_at' => now(),
            ]);
            $this->batchProgress($r);
        }, 3);
        $this->bump($campaign->id, 'failed_count');
        $this->maybeFinish($campaign->id, app(CampaignService::class));
    }

    /**
     * Campaign counters are updated on their own, after the transaction commits. Inserting a message
     * takes a shared lock on its campaign row (foreign key); updating the same row inside that
     * transaction made concurrent workers deadlock. A crash between commit and this line can leave a
     * counter one short: GenerateCampaignReportJob recomputes them from the messages when the campaign ends.
     */
    private function bump(int $campaignId, string $column): void
    {
        DB::table('campaigns')->where('id', $campaignId)->update([$column => DB::raw("{$column} + 1"), 'updated_at' => now()]);
    }

    private function giveBack(SendLimiter $limiter, $account, CampaignRecipient $r, array $slot): void
    {
        if ($slot['new']) {
            $limiter->releaseRecipient($account, $r->phone_e164);
        }
    }

    private function setStatus(int $id, string $from, string $to): void
    {
        DB::table('campaign_recipients')->where('id', $id)->where('status', $from)->update(['status' => $to, 'updated_at' => now()]);
    }

    private function batchProgress(CampaignRecipient $r): void
    {
        if ($r->batch_id) {
            DB::table('campaign_batches')->where('id', $r->batch_id)->update(['processed_count' => DB::raw('processed_count + 1'), 'updated_at' => now()]);
        }
    }

    private function maybeFinish(int $campaignId, CampaignService $campaigns): void
    {
        $open = DB::table('campaign_recipients')->where('campaign_id', $campaignId)
            ->whereIn('status', ['pending', 'queued', 'sending'])->exists();
        if (! $open) {
            $campaigns->finishIfDone($campaignId);
        }
    }

    public function failed(?Throwable $e): void
    {
        // Crashed or timed out mid-send: the outcome is unknown, so the recipient is not re-sent.
        Log::error('campaign.send_job_failed', ['recipient_id' => $this->recipientId, 'error' => $e?->getMessage()]);
        $r = CampaignRecipient::find($this->recipientId);
        if ($r && in_array($r->status, ['queued', 'sending'], true)) {
            $campaign = Campaign::find($r->campaign_id);
            if ($campaign) {
                $r->status === 'queued'
                    ? $this->fail($r, $campaign, 'expired', 'Waited 48 hours without sending capacity or a free send slot.')
                    : $this->fail($r, $campaign, 'job_failed', 'The send job stopped unexpectedly. Not retried, to avoid sending the message twice.');
            }
        }
    }
}
