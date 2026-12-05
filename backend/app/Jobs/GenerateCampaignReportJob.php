<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Services\Analytics\ReportService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Recomputes a campaign's final figures from its messages and recipients (analytics queue).
 * Runs when a campaign finishes, and again daily for three days, because delivery and read
 * receipts keep arriving after sending ends.
 */
class GenerateCampaignReportJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(public int $campaignId)
    {
        $this->onQueue('analytics');
    }

    public function uniqueId(): string
    {
        return (string) $this->campaignId;
    }

    public function handle(ReportService $reports): void
    {
        $campaign = Campaign::find($this->campaignId);
        // Only finished campaigns: while sending, the live counters are still moving.
        if ($campaign && $campaign->status->isTerminal()) {
            $reports->finalize($campaign);
        }
    }
}
