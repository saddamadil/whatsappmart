<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Analytics\ReportService;
use App\Services\Audit\AuditLogger;
use App\Support\ApiResponse;
use App\Support\Csv;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Reports (spec section 14): delivery, read and failure percentages, replies, opt-outs, campaign comparison, exports. */
class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    public function overview(Request $request): JsonResponse
    {
        [$from, $to, $mock] = $this->range($request);

        return ApiResponse::ok($this->reports->overview($from, $to, $mock));
    }

    /** Campaign comparison as CSV. Aggregate figures only, no personal data. */
    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        [$from, $to, $mock] = $this->range($request);
        $rows = $this->reports->campaigns($from, $to, $mock, 1000);
        $audit->log('reports.exported', 'Campaign', metadata: ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => count($rows)]);

        return Csv::download('campaign-report-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv', [
            'campaign', 'status', 'template', 'category', 'started_at', 'completed_at', 'recipients', 'left_out', 'sent', 'delivered',
            'delivered_pct', 'read', 'read_pct', 'failed', 'failed_pct', 'replies', 'reply_pct', 'opt_outs', 'opt_out_pct', 'mock_run',
        ], function ($write) use ($rows) {
            foreach ($rows as $r) {
                $write([
                    $r['name'], $r['status'], $r['template'], $r['category'], $r['started_at'], $r['completed_at'], $r['recipients'], $r['skipped'],
                    $r['submitted'], $r['delivered'], $r['delivered_rate'], $r['read'], $r['read_rate'], $r['failed'], $r['failed_rate'],
                    $r['replies'], $r['reply_rate'], $r['opt_outs'], $r['opt_out_rate'], $r['is_mock'] ? 'yes' : 'no',
                ]);
            }
        });
    }

    /** @return array{0: Carbon, 1: Carbon, 2: bool} */
    private function range(Request $request): array
    {
        $f = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'include_mock' => ['nullable', 'in:0,1'],
        ]);
        $to = isset($f['to']) ? Carbon::parse($f['to'])->endOfDay() : now()->endOfDay();
        $from = isset($f['from']) ? Carbon::parse($f['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();
        if ($from->diffInDays($to) > 366) {
            abort(response()->json(['message' => 'Choose a range of one year or less.', 'errors' => ['from' => ['Choose a range of one year or less.']]], 422));
        }

        return [$from, $to, ($f['include_mock'] ?? '0') === '1'];
    }
}
