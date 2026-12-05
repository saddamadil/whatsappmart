<?php

namespace App\Jobs;

use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\CampaignBatch;
use App\Services\Campaigns\CampaignService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Feeds the send queue one batch at a time. While the previous batch is still largely queued it
 * waits and checks again, so a paused or cancelled campaign never has its whole audience in Redis.
 * Unique until processing: duplicate dispatches (resume, reconcile) collapse into one chain, while the
 * job can still schedule its own next run.
 */
class CreateRecipientBatchJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    public function __construct(public int $campaignId)
    {
        $this->onQueue('campaign-control');
    }

    public function uniqueId(): string
    {
        return (string) $this->campaignId;
    }

    public function handle(CampaignService $campaigns): void
    {
        $campaign = Campaign::find($this->campaignId);
        if (! $campaign || $campaign->status !== CampaignStatus::Sending) {
            return; // paused: resume dispatches this job again; cancelled or finished: nothing to do
        }
        $size = max(1, (int) config('campaigns.batch_size'));

        $waiting = $campaign->recipients()->where('status', 'queued')->count();
        if ($waiting >= intdiv($size, 2) + 1) {
            if ($this->job?->getConnectionName() === 'sync') {
                return; // no delayed jobs on the sync driver (tests); the reconcile command picks it up
            }
            self::dispatch($campaign->id)->delay(now()->addSeconds(10));

            return;
        }

        $ids = $campaign->recipients()->where('status', 'pending')->whereNull('batch_id')
            ->orderBy('id')->limit($size)->pluck('id')->all();
        if (! $ids) {
            $campaigns->finishIfDone($campaign->id);

            return;
        }

        // One campaign-control worker and a unique job: no lock needed for the number; the
        // (campaign_id, batch_number) unique key still guards it. Deadlocks are retried.
        $batch = DB::transaction(function () use ($campaign, $ids) {
            $number = (int) $campaign->batches()->max('batch_number') + 1;
            $batch = CampaignBatch::create([
                'campaign_id' => $campaign->id, 'batch_number' => $number, 'recipient_count' => count($ids), 'status' => 'dispatched',
            ]);
            DB::table('campaign_recipients')->whereIn('id', $ids)->where('status', 'pending')
                ->update(['batch_id' => $batch->id, 'status' => 'queued', 'updated_at' => now()]);

            return $batch;
        }, 3);

        foreach ($ids as $id) {
            SendWhatsAppMessageJob::dispatch($id);
        }

        if ($campaign->recipients()->where('status', 'pending')->whereNull('batch_id')->exists()) {
            self::dispatch($campaign->id)->delay(now()->addSeconds(5));
        }
    }
}
