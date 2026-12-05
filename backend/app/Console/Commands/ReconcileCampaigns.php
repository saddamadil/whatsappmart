<?php

namespace App\Console\Commands;

use App\Enums\CampaignStatus;
use App\Jobs\CreateRecipientBatchJob;
use App\Jobs\PrepareCampaignJob;
use App\Jobs\ProcessWebhookJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Campaign;
use App\Services\Campaigns\CampaignService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Safety net, run every five minutes by the scheduler:
 * - recipients stuck in "sending" (worker killed) are marked failed, never re-sent;
 * - queued recipients idle for 30 minutes (jobs lost, e.g. Redis restarted) are queued again;
 *   the claim in SendWhatsAppMessageJob makes any duplicate job harmless;
 * - sending campaigns with nobody left are closed, and stalled ones get their batch job back;
 * - webhook events left pending or processing for 10 minutes (worker killed, queue lost) are
 *   processed again; processing is idempotent, so a repeat changes nothing.
 */
class ReconcileCampaigns extends Command
{
    protected $signature = 'campaigns:reconcile';

    protected $description = 'Recover campaigns from interrupted workers or lost queue jobs';

    public function handle(CampaignService $campaigns): int
    {
        $staleMinutes = max(1, (int) config('campaigns.stale_sending_minutes'));
        $stale = DB::table('campaign_recipients')->where('status', 'sending')->where('updated_at', '<', now()->subMinutes($staleMinutes))->get(['id', 'campaign_id', 'batch_id']);
        foreach ($stale as $r) {
            $n = DB::table('campaign_recipients')->where('id', $r->id)->where('status', 'sending')->update([
                'status' => 'failed', 'error_code' => 'interrupted', 'updated_at' => now(),
                'error_message' => 'The worker stopped while sending. Not retried, because Meta may already have accepted it.',
            ]);
            if ($n) {
                DB::table('campaigns')->where('id', $r->campaign_id)->increment('failed_count');
            }
        }

        $requeued = 0;
        foreach (Campaign::where('status', CampaignStatus::Sending)->get() as $c) {
            DB::table('campaign_recipients')->where('campaign_id', $c->id)->where('status', 'queued')
                ->where('updated_at', '<', now()->subMinutes(30))->orderBy('id')->select('id')
                ->chunkById(2000, function ($rows) use (&$requeued) {
                    foreach ($rows as $row) {
                        DB::table('campaign_recipients')->where('id', $row->id)->update(['updated_at' => now()]);
                        SendWhatsAppMessageJob::dispatch($row->id);
                        $requeued++;
                    }
                });
            if ($c->recipients()->where('status', 'pending')->whereNull('batch_id')->exists()) {
                CreateRecipientBatchJob::dispatch($c->id);
            }
            $campaigns->finishIfDone($c->id);
        }

        // Queued campaigns whose snapshot never started (job lost before it ran).
        Campaign::where('status', CampaignStatus::Queued)->whereNull('audience_snapshot_at')
            ->where('updated_at', '<', now()->subMinutes(15))->pluck('id')
            ->each(fn ($id) => PrepareCampaignJob::dispatch($id));

        // "processing" for 10 minutes means the worker died mid-event. "pending" events are normally
        // just waiting their turn, so they are retried only when the webhooks queue is empty (their
        // jobs were lost, e.g. Redis restarted); otherwise a backlog would be queued twice.
        $webhooks = 0;
        $queueEmpty = (int) Redis::connection()->llen('queues:webhooks') === 0;
        DB::table('whatsapp_webhook_events')
            ->where(fn ($q) => $q->where('processing_status', 'processing')
                ->when($queueEmpty, fn ($q) => $q->orWhere('processing_status', 'pending')))
            ->where('created_at', '<', now()->subMinutes(10))->where('attempts', '<', 5)
            ->orderBy('id')->limit(5000)->pluck('id')
            ->each(function ($id) use (&$webhooks) {
                ProcessWebhookJob::dispatch($id);
                $webhooks++;
            });

        $this->info("Stale sends closed: {$stale->count()}. Recipients re-queued: {$requeued}. Webhook events retried: {$webhooks}.");

        return self::SUCCESS;
    }
}
