<?php

namespace App\Jobs;

use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\CampaignSegment;
use App\Models\Segment;
use App\Services\Campaigns\AudienceBuilder;
use App\Services\Campaigns\CampaignService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Takes the audience snapshot at launch: every matching contact becomes a campaign_recipients row,
 * either "pending" or "skipped" with the reason, with consent and suppression checked again now.
 * Runs in id-range chunks with INSERT IGNORE, so it can stop for a pause and resume safely.
 */
class PrepareCampaignJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public int $campaignId)
    {
        $this->onQueue('campaign-control');
    }

    public function uniqueId(): string
    {
        return (string) $this->campaignId;
    }

    public function handle(AudienceBuilder $audience, CampaignService $campaigns): void
    {
        $campaign = Campaign::with('template')->find($this->campaignId);
        if (! $campaign || $campaign->status !== CampaignStatus::Queued || $campaign->audience_snapshot_at) {
            return;
        }

        // Freeze the rules used, so later edits to the segment don't change this campaign's record.
        if (! $campaign->segments()->exists()) {
            $segment = ! empty($campaign->audience_json['segment_id']) ? Segment::find($campaign->audience_json['segment_id']) : null;
            CampaignSegment::create([
                'campaign_id' => $campaign->id, 'segment_id' => $segment?->id,
                'segment_definition_json' => ['audience' => $campaign->audience_json, 'segment' => $segment?->definition_json],
            ]);
        }

        $template = $campaign->template;
        $reason = $audience->reasonSql($template);
        $base = $audience->query($campaign->audience_json);
        $min = (clone $base)->min('contacts.id');
        $max = (clone $base)->max('contacts.id');
        $chunk = max(500, (int) config('campaigns.snapshot_chunk'));

        for ($from = (int) $min; $min !== null && $from <= (int) $max; $from += $chunk) {
            $status = Campaign::whereKey($campaign->id)->toBase()->value('status');
            if ($status !== CampaignStatus::Queued->value) {
                return; // paused or cancelled mid-snapshot; resume dispatches this job again
            }
            $select = $audience->withReason((clone $base), $template)
                ->whereBetween('contacts.id', [$from, $from + $chunk - 1])
                ->toBase()
                ->selectRaw('? as campaign_id, contacts.id as contact_id, contacts.phone_e164', [$campaign->id])
                ->selectRaw("IF({$reason} IS NULL, 'pending', 'skipped') as status")
                ->selectRaw("{$reason} as skip_reason")
                ->selectRaw('UTC_TIMESTAMP() as created_at, UTC_TIMESTAMP() as updated_at');

            DB::table('campaign_recipients')->insertOrIgnoreUsing(
                ['campaign_id', 'contact_id', 'phone_e164', 'status', 'skip_reason', 'created_at', 'updated_at'],
                $select,
            );
        }

        DB::transaction(function () use ($campaign, $campaigns) {
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->first();
            if ($c->status !== CampaignStatus::Queued) {
                return;
            }
            $counts = $c->recipients()->selectRaw("SUM(status = 'pending') as pending, SUM(status = 'skipped') as skipped")->first();
            $campaigns->transition($c, CampaignStatus::Sending, [
                'recipient_count' => (int) $counts->pending,
                'skipped_count' => (int) $counts->skipped,
                'audience_snapshot_at' => now(),
                'started_at' => $c->started_at ?? now(),
            ], ['recipients' => (int) $counts->pending, 'skipped' => (int) $counts->skipped]);
        });

        CreateRecipientBatchJob::dispatch($campaign->id);
    }

    public function failed(?Throwable $e): void
    {
        Log::error('campaign.prepare_failed', ['campaign_id' => $this->campaignId, 'error' => $e?->getMessage()]);
        $c = Campaign::find($this->campaignId);
        if ($c && $c->status === CampaignStatus::Queued) {
            app(CampaignService::class)->transition($c, CampaignStatus::Failed, ['pause_reason' => 'Preparing the audience failed: '.mb_substr((string) $e?->getMessage(), 0, 400)]);
        }
    }
}
