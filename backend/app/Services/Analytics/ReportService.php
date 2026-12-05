<?php

namespace App\Services\Analytics;

use App\Models\Campaign;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Report figures, always computed from stored messages, recipients and consent records.
 * Mock-mode messages and mock campaigns are left out unless $includeMock is set.
 *
 * Rates use messages Meta accepted (submitted) as the base: delivered %, read %, failed %.
 */
class ReportService
{
    public function overview(Carbon $from, Carbon $to, bool $includeMock = false): array
    {
        $msgs = DB::table('messages')->where('direction', 'outbound')->where('purpose', 'campaign')
            ->whereBetween('created_at', [$from, $to])
            ->when(! $includeMock, fn ($q) => $q->where('transport', 'live'));

        $t = (clone $msgs)->selectRaw("COUNT(*) as submitted, SUM(delivered_at IS NOT NULL) as delivered, SUM(read_at IS NOT NULL) as read_count, SUM(status = 'failed') as failed")->first();
        $submitted = (int) $t->submitted;

        $replies = DB::table('messages')->where('direction', 'inbound')->whereBetween('created_at', [$from, $to])
            ->when(! $includeMock, fn ($q) => $q->where('transport', 'live'))->count();
        $optOuts = DB::table('contact_consents')->where('consent_status', 'opted_out')->whereBetween('captured_at', [$from, $to])->count();
        $notSent = DB::table('campaign_recipients as r')->join('campaigns as c', 'c.id', '=', 'r.campaign_id')
            ->where('r.status', 'failed')->whereNull('r.message_id')->whereBetween('r.updated_at', [$from, $to])
            ->when(! $includeMock, fn ($q) => $q->where('c.is_mock', false))->count();

        $daily = (clone $msgs)->selectRaw("DATE(created_at) as day, COUNT(*) as sent, SUM(delivered_at IS NOT NULL) as delivered, SUM(read_at IS NOT NULL) as read_count, SUM(status = 'failed') as failed")
            ->groupBy('day')->orderBy('day')->get()->keyBy('day');
        $repliesDaily = DB::table('messages')->where('direction', 'inbound')->whereBetween('created_at', [$from, $to])
            ->when(! $includeMock, fn ($q) => $q->where('transport', 'live'))
            ->selectRaw('DATE(created_at) as day, COUNT(*) as n')->groupBy('day')->pluck('n', 'day');
        $series = [];
        for ($d = $from->copy()->startOfDay(); $d->lte($to); $d->addDay()) {
            $k = $d->toDateString();
            $row = $daily[$k] ?? null;
            $series[] = [
                'day' => $k, 'sent' => (int) ($row->sent ?? 0), 'delivered' => (int) ($row->delivered ?? 0),
                'read' => (int) ($row->read_count ?? 0), 'failed' => (int) ($row->failed ?? 0), 'replies' => (int) ($repliesDaily[$k] ?? 0),
            ];
        }

        $failures = (clone $msgs)->where('status', 'failed')
            ->selectRaw('COALESCE(error_code, ?) as code, MAX(error_message) as message, COUNT(*) as n', ['unknown'])
            ->groupBy('code')->orderByDesc('n')->limit(10)->get()
            ->map(fn ($r) => ['code' => $r->code, 'message' => $r->message, 'count' => (int) $r->n]);

        return [
            'range' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'totals' => [
                'submitted' => $submitted, 'delivered' => (int) $t->delivered, 'read' => (int) $t->read_count, 'failed' => (int) $t->failed,
                'not_sent' => $notSent, 'replies' => $replies, 'opt_outs' => $optOuts,
            ],
            'rates' => [
                'delivered' => $this->pct((int) $t->delivered, $submitted),
                'read' => $this->pct((int) $t->read_count, $submitted),
                'failed' => $this->pct((int) $t->failed, $submitted),
            ],
            'daily' => $series,
            'failures' => $failures,
            'campaigns' => $this->campaigns($from, $to, $includeMock),
            'mock_campaigns' => Campaign::where('is_mock', true)->whereNotNull('started_at')->whereBetween('started_at', [$from, $to])->count(),
        ];
    }

    /** One row per launched campaign in the range, for comparison. */
    public function campaigns(?Carbon $from, ?Carbon $to, bool $includeMock = false, int $limit = 100): array
    {
        return Campaign::with('template:id,name,category')
            ->whereNotNull('started_at')
            ->when($from && $to, fn ($q) => $q->whereBetween('started_at', [$from, $to]))
            ->when(! $includeMock, fn ($q) => $q->where('is_mock', false))
            ->orderByDesc('started_at')->limit($limit)->get()
            ->map(fn (Campaign $c) => $this->campaignRow($c))->all();
    }

    public function campaignRow(Campaign $c): array
    {
        $submitted = (int) $c->submitted_count;

        return [
            'id' => $c->id, 'name' => $c->name, 'status' => $c->status->value, 'is_mock' => (bool) $c->is_mock,
            'template' => $c->template?->name, 'category' => $c->template?->category,
            'started_at' => $c->started_at?->toIso8601String(), 'completed_at' => $c->completed_at?->toIso8601String(),
            'recipients' => (int) $c->recipient_count, 'skipped' => (int) $c->skipped_count, 'submitted' => $submitted,
            'delivered' => (int) $c->delivered_count, 'read' => (int) $c->read_count, 'failed' => (int) $c->failed_count,
            'replies' => (int) $c->reply_count, 'opt_outs' => (int) $c->opt_out_count,
            'delivered_rate' => $this->pct((int) $c->delivered_count, $submitted),
            'read_rate' => $this->pct((int) $c->read_count, $submitted),
            // Failures happen before Meta accepts (not sent) or after (failed delivery): share of all recipients.
            'failed_rate' => $this->pct((int) $c->failed_count, (int) $c->recipient_count),
            'reply_rate' => $this->pct((int) $c->reply_count, $submitted),
            'opt_out_rate' => $this->pct((int) $c->opt_out_count, $submitted),
        ];
    }

    /**
     * Recomputes a finished campaign's figures from its messages and recipients (the source of truth),
     * so drift in the live counters can never reach a report. Stored in campaigns.report_json.
     */
    public function finalize(Campaign $c): array
    {
        $m = DB::table('messages')->where('campaign_id', $c->id)
            ->selectRaw("COUNT(*) as submitted, SUM(delivered_at IS NOT NULL) as delivered, SUM(read_at IS NOT NULL) as read_count, SUM(status = 'failed') as failed")->first();
        $r = DB::table('campaign_recipients')->where('campaign_id', $c->id)
            ->selectRaw("SUM(status = 'skipped') as skipped, SUM(status = 'failed' AND message_id IS NULL) as not_sent, SUM(replied_at IS NOT NULL) as replied, SUM(status = 'cancelled') as cancelled, SUM(error_code = 'save_failed') as unsaved, COUNT(*) as total")->first();

        $report = [
            'snapshot' => (int) $r->total, 'skipped' => (int) $r->skipped, 'cancelled' => (int) $r->cancelled,
            // Accepted by Meta: saved messages, plus any whose save failed after Meta accepted them.
            'submitted' => (int) $m->submitted + (int) $r->unsaved, 'delivered' => (int) $m->delivered, 'read' => (int) $m->read_count,
            'failed_after_submit' => (int) $m->failed, 'not_sent' => (int) $r->not_sent, 'replied' => (int) $r->replied,
            'opt_outs' => (int) $c->opt_out_count,
        ];
        $c->forceFill([
            'report_json' => $report, 'report_generated_at' => now(),
            // Counters follow the recomputed truth.
            'submitted_count' => $report['submitted'], 'delivered_count' => $report['delivered'], 'read_count' => $report['read'],
            'failed_count' => $report['failed_after_submit'] + $report['not_sent'],
        ])->save();

        return $report;
    }

    private function pct(int $n, int $of): ?float
    {
        return $of > 0 ? round($n * 100 / $of, 1) : null;
    }
}
