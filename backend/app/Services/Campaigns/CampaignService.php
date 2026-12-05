<?php

namespace App\Services\Campaigns;

use App\Enums\CampaignStatus;
use App\Jobs\CreateRecipientBatchJob;
use App\Jobs\GenerateCampaignReportJob;
use App\Jobs\PrepareCampaignJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Campaign;
use App\Models\WhatsAppTemplate;
use App\Services\Audit\AuditLogger;
use App\Services\WhatsApp\GraphClient;
use App\Services\WhatsApp\TemplateMessageBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Campaign lifecycle (spec section 10): validation, review, launch, pause, resume, cancel, finish.
 * Every status change goes through transition(), which enforces CampaignStatus rules and audits it.
 */
class CampaignService
{
    public function __construct(
        private readonly AudienceBuilder $audience,
        private readonly Personalizer $personalizer,
        private readonly SendLimiter $limiter,
        private readonly AuditLogger $audit,
        private readonly GraphClient $graph,
    ) {}

    public function transition(Campaign $campaign, CampaignStatus $to, array $changes = [], array $meta = []): Campaign
    {
        $from = $campaign->status;
        if ($from !== $to && ! $from->canTransitionTo($to)) {
            throw new CampaignStateException("A {$this->label($from)} campaign can't move to {$this->label($to)}.");
        }
        $campaign->forceFill(['status' => $to] + $changes)->save();
        if ($from !== $to) {
            $this->audit->log('campaign.'.strtolower($to->value), $campaign, metadata: ['from' => $from->value] + $meta);
        }

        return $campaign;
    }

    /**
     * Runs every check for the review step and records the result. A campaign with no blocking
     * problems moves to READY_FOR_REVIEW; otherwise it stays a draft with the problems listed.
     */
    public function validate(Campaign $campaign): array
    {
        if (! in_array($campaign->status, [CampaignStatus::Draft, CampaignStatus::ReadyForReview], true)) {
            throw new CampaignStateException('Only draft campaigns can be checked again.');
        }
        $this->transition($campaign, CampaignStatus::Validating);

        $report = $this->review($campaign);
        $ok = $report['blocking'] === [];
        $this->transition($campaign, $ok ? CampaignStatus::ReadyForReview : CampaignStatus::Draft, [
            'validation_json' => $report,
            'validated_at' => now(),
        ]);

        return $report;
    }

    /** Everything the review screen shows. Read-only. */
    public function review(Campaign $campaign): array
    {
        $blocking = [];
        $warnings = [];

        $account = $campaign->account;
        $template = $campaign->template;

        // Account
        if (! $account || $account->connection_status !== 'connected' || ! $account->credential) {
            $blocking[] = 'Connect a WhatsApp number first.';
        } else {
            if ($account->health_status === 'blocked') {
                $blocking[] = 'Meta reports this number cannot send messages right now (health status: blocked). Check WhatsApp Manager.';
            } elseif ($account->health_status === 'limited') {
                $warnings[] = 'Meta reports limited sending for this number. Some messages may fail.';
            }
            if ($account->dailyRecipientLimit() === 0) {
                $blocking[] = 'The messaging limit is unknown. Click Refresh on the WhatsApp connection page.';
            }
            if (strtoupper((string) $account->quality_rating) === 'RED') {
                $warnings[] = 'Quality rating is low (red). Sending a large campaign now risks further limits.';
            }
        }

        // Template
        if (! $template) {
            $blocking[] = 'Choose an approved template.';
        } else {
            if (! $template->isApproved()) {
                $blocking[] = "Template \"{$template->name}\" is {$template->status}. Only approved templates can be sent.";
            }
            if ($account && $template->whatsapp_account_id !== $account->id) {
                $blocking[] = 'The template belongs to a different WhatsApp number.';
            }
            if (strtoupper((string) $template->quality_status) === 'RED') {
                $warnings[] = 'Meta rates this template\'s quality as low.';
            }
            $blocking = array_merge($blocking, $this->personalizer->validate($campaign, $template));
        }

        // Audience
        $audienceErrors = $this->audience->validate($campaign->audience_json);
        $blocking = array_merge($blocking, $audienceErrors);
        $counts = ['total' => 0, 'eligible' => 0, 'skipped' => array_fill_keys(array_keys(AudienceBuilder::REASONS), 0)];
        $samples = [];
        $missing = [];
        $countries = [];
        if (! $audienceErrors) {
            $counts = $this->audience->breakdown($campaign->audience_json, $template);
            if ($counts['eligible'] === 0) {
                $blocking[] = 'No contact in this audience can receive the campaign (see the reasons below).';
            }
            $countries = $this->audience->countries($campaign->audience_json, $template);
            if ($template) {
                [$samples, $missing] = $this->samples($campaign, $template);
            }
        }
        if ($missing) {
            $warnings[] = 'Some contacts have no value for a mapped field and no fallback: they will be skipped ('.number_format($missing['count']).' in the first 500 checked). Add a fallback to include them.';
        }
        if ($counts['skipped']['us_marketing_pause'] > 0) {
            $warnings[] = number_format($counts['skipped']['us_marketing_pause']).' US (+1) numbers are left out: Meta does not deliver marketing templates to US numbers at present.';
        }

        // Capacity
        $capacity = null;
        if ($account && $account->connection_status === 'connected') {
            $limit = $account->dailyRecipientLimit();
            $used = $this->limiter->usedInWindow($account);
            $capacity = [
                'limit' => $limit, 'used_24h' => $used, 'available' => $limit === null ? null : max(0, $limit - $used),
                'throughput_mps' => (int) $account->throughput_mps,
                'estimated_minutes' => $counts['eligible'] ? (int) ceil($counts['eligible'] / max(1, (int) $account->throughput_mps) / 60) : 0,
            ];
            if ($limit !== null && $limit > 0 && $counts['eligible'] > $capacity['available']) {
                $warnings[] = 'The audience ('.number_format($counts['eligible']).") is larger than today's remaining messaging capacity (".number_format($capacity['available']).'). Sending will wait for capacity to free up over the next 24 hours.';
            }
        }

        return [
            'blocking' => array_values(array_unique($blocking)),
            'warnings' => array_values(array_unique($warnings)),
            'counts' => $counts,
            'reason_labels' => AudienceBuilder::REASONS,
            'account' => $account ? [
                'display_phone' => $account->display_phone, 'connection_status' => $account->connection_status,
                'health_status' => $account->health_status, 'quality_rating' => $account->quality_rating,
                'messaging_limit' => $account->messaging_limit, 'is_coexistence' => (bool) $account->is_coexistence,
            ] : null,
            'template' => $template ? ['id' => $template->id, 'name' => $template->name, 'language' => $template->language, 'category' => $template->category, 'status' => $template->status] : null,
            'capacity' => $capacity,
            'cost' => $template ? $this->estimate($template, $countries) : null,
            'samples' => $samples,
            'mock' => $this->graph->isMock(),
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Launches after explicit confirmation. Safe to call twice: the same idempotency key returns
     * the campaign as it is; a row lock stops two launches racing.
     */
    public function launch(Campaign $campaign, string $key, int $confirmedCount, ?int $userId): Campaign
    {
        return DB::transaction(function () use ($campaign, $key, $confirmedCount, $userId) {
            /** @var Campaign $c */
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if ($c->launch_idempotency_key !== null) {
                if (hash_equals($c->launch_idempotency_key, $key)) {
                    return $c; // repeat of the same launch request
                }
                throw new CampaignStateException('This campaign has already been launched.', 409);
            }
            if ($c->status !== CampaignStatus::ReadyForReview) {
                throw new CampaignStateException('Check the campaign on the review step before launching.', 409);
            }

            $report = $this->review($c);
            if ($report['blocking']) {
                $this->transition($c, CampaignStatus::Draft, ['validation_json' => $report, 'validated_at' => now()]);
                throw new CampaignStateException('The campaign is no longer ready: '.$report['blocking'][0], 422, $report);
            }
            if ($report['counts']['eligible'] !== $confirmedCount) {
                $c->forceFill(['validation_json' => $report, 'validated_at' => now()])->save();
                throw new CampaignStateException('The audience changed since you reviewed it: '.number_format($report['counts']['eligible']).' contacts can now receive it, not '.number_format($confirmedCount).'. Review the new numbers and confirm again.', 409, $report);
            }

            $c->launch_idempotency_key = $key;
            $this->transition($c, CampaignStatus::Approved, ['launched_by' => $userId, 'validation_json' => $report, 'is_mock' => $report['mock']], ['eligible' => $confirmedCount]);
            $this->transition($c, CampaignStatus::Queued);

            PrepareCampaignJob::dispatch($c->id)->afterCommit();

            return $c;
        });
    }

    public function pause(Campaign $campaign, ?string $reason = null): Campaign
    {
        return DB::transaction(function () use ($campaign, $reason) {
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if ($c->status === CampaignStatus::Paused) {
                return $c;
            }
            if (! in_array($c->status, [CampaignStatus::Queued, CampaignStatus::Sending], true)) {
                throw new CampaignStateException('Only a queued or sending campaign can be paused.');
            }

            return $this->transition($c, CampaignStatus::Paused, ['paused_at' => now(), 'pause_reason' => $reason], $reason ? ['reason' => $reason] : []);
        });
    }

    /** Resumes sending. Recipients already queued are picked up again; duplicate jobs are harmless. */
    public function resume(Campaign $campaign): Campaign
    {
        $c = DB::transaction(function () use ($campaign) {
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if ($c->status !== CampaignStatus::Paused) {
                throw new CampaignStateException('Only a paused campaign can be resumed.');
            }
            $account = $c->account;
            if (! $account || $account->connection_status !== 'connected') {
                throw new CampaignStateException('Reconnect the WhatsApp number before resuming.', 409);
            }
            if (! $c->template?->isApproved()) {
                throw new CampaignStateException('The template is no longer approved, so the campaign cannot resume.', 409);
            }
            $snapshotDone = $c->audience_snapshot_at !== null;

            $this->transition($c, $snapshotDone ? CampaignStatus::Sending : CampaignStatus::Queued, ['pause_reason' => null, 'paused_at' => null]);

            return $c;
        });

        if ($c->audience_snapshot_at === null) {
            PrepareCampaignJob::dispatch($c->id);
        } else {
            // Re-queue recipients that were waiting; then continue creating batches.
            $c->recipients()->where('status', 'queued')->select('id')->orderBy('id')->chunkById(2000, function ($rows) {
                foreach ($rows as $r) {
                    SendWhatsAppMessageJob::dispatch($r->id);
                }
            });
            CreateRecipientBatchJob::dispatch($c->id);
        }

        return $c;
    }

    /** Stops new sends. Messages already accepted by Meta keep receiving their delivery statuses. */
    public function cancel(Campaign $campaign): Campaign
    {
        return DB::transaction(function () use ($campaign) {
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if ($c->status === CampaignStatus::Cancelled) {
                return $c;
            }
            if ($c->status->isTerminal()) {
                throw new CampaignStateException('This campaign has already finished.');
            }
            $cancelled = $c->recipients()->whereIn('status', ['pending', 'queued'])->update(['status' => 'cancelled', 'updated_at' => now()]);

            $this->transition($c, CampaignStatus::Cancelled, ['cancelled_at' => now()], ['recipients_cancelled' => $cancelled]);
            GenerateCampaignReportJob::dispatch($c->id)->afterCommit();

            return $c;
        });
    }

    /** Called after sends: closes the campaign once nobody is left to send to. */
    public function finishIfDone(int $campaignId): void
    {
        DB::transaction(function () use ($campaignId) {
            $c = Campaign::whereKey($campaignId)->lockForUpdate()->first();
            if (! $c || $c->status !== CampaignStatus::Sending || $c->audience_snapshot_at === null) {
                return;
            }
            $open = $c->recipients()->whereIn('status', ['pending', 'queued', 'sending'])->exists();
            if ($open) {
                return;
            }
            $submitted = (int) $c->submitted_count;
            $sendFailed = $c->recipients()->where('status', 'failed')->whereNull('message_id')->count();
            $to = match (true) {
                $submitted === 0 && $c->recipient_count > 0 => CampaignStatus::Failed,
                $sendFailed > 0 => CampaignStatus::PartiallyCompleted,
                default => CampaignStatus::Completed,
            };
            $this->transition($c, $to, ['completed_at' => now()], ['submitted' => $submitted, 'failed_before_meta' => $sendFailed]);
            GenerateCampaignReportJob::dispatch($c->id)->afterCommit();
        });
    }

    /** Price estimate from configured rates; null rate = unknown (shown as such, never guessed). */
    public function estimate(WhatsAppTemplate $template, array $countries): array
    {
        $cfg = config('campaigns.pricing');
        $cat = strtoupper((string) $template->category);
        $default = $cfg[$cat] ?? null;
        $byCountry = $cfg['by_country'][$cat] ?? [];
        $total = 0.0;
        $priced = 0;
        $unpriced = 0;
        foreach ($countries as $country => $n) {
            $rate = $byCountry[$country] ?? $default;
            if ($rate === null || $rate === '') {
                $unpriced += $n;
            } else {
                $total += $n * (float) $rate;
                $priced += $n;
            }
        }

        return [
            'currency' => $cfg['currency'], 'category' => $cat, 'amount' => $priced ? round($total, 2) : null,
            'priced_contacts' => $priced, 'unpriced_contacts' => $unpriced,
            'note' => 'Meta charges per delivered template message by recipient country and category. Set your rates (WHATSAPP_PRICE_*) from Meta\'s rate card for an estimate.',
        ];
    }

    public function label(CampaignStatus $s): string
    {
        return strtolower(str_replace('_', ' ', $s->value));
    }

    /** Three eligible contacts rendered, and how many of the first 500 miss a value. */
    private function samples(Campaign $campaign, WhatsAppTemplate $template): array
    {
        $rows = $this->audience->eligible($this->audience->query($campaign->audience_json), $template)
            ->orderBy('contacts.id')->limit(500)
            ->get(['contacts.id', 'contacts.name', 'contacts.phone_e164', 'contacts.company', 'contacts.city', 'contacts.state', 'contacts.country', 'contacts.industry', 'contacts.product_interest', 'contacts.email']);
        $custom = $this->personalizer->customValues($rows->pluck('id')->all());
        $builder = app(TemplateMessageBuilder::class);
        $samples = [];
        $missingCount = 0;
        foreach ($rows as $row) {
            $r = $this->personalizer->valuesFor($campaign, $template, $row->getAttributes(), $custom[$row->id] ?? []);
            if ($r['missing']) {
                $missingCount++;
            }
            if (count($samples) < 3) {
                $samples[] = [
                    'contact' => ['id' => $row->id, 'name' => $row->name, 'phone' => $row->phone_e164],
                    'values' => $r['values'], 'missing' => $r['missing'],
                    'rendered' => $builder->render($template, $r['values']),
                ];
            }
        }

        return [$samples, $missingCount ? ['count' => $missingCount] : []];
    }
}
