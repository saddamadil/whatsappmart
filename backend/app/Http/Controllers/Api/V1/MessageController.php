<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\WhatsAppTemplate;
use App\Services\Audit\AuditLogger;
use App\Services\WhatsApp\TemplateMessageBuilder;
use App\Support\ApiResponse;
use App\Support\Csv;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Message history (spec section 13): every outbound and inbound message with its delivery events. */
class MessageController extends Controller
{
    private const COUNT_CAP = 10000;

    public function index(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        // Counting a million rows for a page footer was the slow part. Count on messages alone,
        // and stop at 10,000 ("10,000+"): nobody pages past that; filters narrow it instead.
        $total = DB::query()->fromSub($this->query($f, joins: false)->select('m.id')->limit(self::COUNT_CAP + 1), 'x')->count();
        $capped = $total > self::COUNT_CAP;
        // Page of messages first (primary key order, 50 rows), then names for just those rows.
        // Joining campaigns in the same query made MySQL scan and sort all messages (3 s at 1M).
        $page = $this->query($f, joins: false)
            ->select('m.id', 'm.direction', 'm.message_type', 'm.purpose', 'm.transport', 'm.status', 'm.error_code', 'm.error_message',
                'm.created_at', 'm.sent_at', 'm.delivered_at', 'm.read_at', 'm.failed_at', 'm.campaign_id', 'm.contact_id', 'm.template_id')
            ->orderByDesc('m.id')
            ->paginate(50, total: $total);
        $rows = collect($page->items());
        $contacts = DB::table('contacts')->whereIn('id', $rows->pluck('contact_id')->unique())->get(['id', 'name', 'phone_e164'])->keyBy('id');
        $campaigns = DB::table('campaigns')->whereIn('id', $rows->pluck('campaign_id')->filter()->unique())->pluck('name', 'id');
        $templates = DB::table('whatsapp_templates')->whereIn('id', $rows->pluck('template_id')->filter()->unique())->pluck('name', 'id');
        $rows->each(function ($m) use ($contacts, $campaigns, $templates) {
            $c = $contacts[$m->contact_id] ?? null;
            $m->contact_name = $c?->name;
            $m->phone_e164 = $c?->phone_e164;
            $m->campaign_name = $campaigns[$m->campaign_id] ?? null;
            $m->template_name = $templates[$m->template_id] ?? null;
        });

        return ApiResponse::ok(array_map(fn ($m) => $this->row($m), $page->items()), [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => min($total, self::COUNT_CAP), 'per_page' => 50,
            'total_capped' => $capped,
        ]);
    }

    public function show(Message $message, TemplateMessageBuilder $builder): JsonResponse
    {
        $row = $this->query([])->where('m.id', $message->id)
            ->select('m.*', 'k.name as campaign_name', 'c.id as contact_id', 'c.name as contact_name', 'c.phone_e164', 't.name as template_name')
            ->first();

        $content = DB::table('conversation_messages')->where('whatsapp_message_id', $message->whatsapp_message_id)->value('content');
        if ($content === null && $message->template_id && ($t = WhatsAppTemplate::find($message->template_id))) {
            $values = json_decode((string) DB::table('campaign_recipients')->where('message_id', $message->id)->value('values_json'), true) ?: [];
            $content = $builder->render($t, $values)['body'] ?? null;
        }
        $events = DB::table('message_events')->where('message_id', $message->id)->orderBy('event_timestamp')->get()
            ->map(fn ($e) => [
                'type' => $e->event_type, 'at' => Carbon::parse($e->event_timestamp, 'UTC')->toIso8601String(),
                'pricing' => json_decode((string) $e->payload_json, true)['pricing'] ?? null,
            ]);

        return ApiResponse::ok($this->row($row) + [
            'whatsapp_message_id' => $message->whatsapp_message_id, 'content' => $content,
            'pricing_category' => $message->pricing_category, 'billable' => $message->billable, 'events' => $events,
        ]);
    }

    /** Message history as CSV. Contains phone numbers: password re-confirmation required, and audited. */
    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $f = $this->filters($request);
        $q = $this->query($f, joins: false)->select('m.id', 'm.created_at', 'm.direction', 'm.purpose', 'm.transport', 'm.message_type', 'm.status',
            'm.error_code', 'm.error_message', 'm.delivered_at', 'm.read_at', 'm.campaign_id', 'm.contact_id', 'm.template_id');
        $audit->log('messages.exported', 'Message', metadata: ['filters' => $f, 'count' => (clone $q)->count()]);

        return Csv::download('messages-'.now()->format('Ymd-His').'.csv', [
            'time_utc', 'direction', 'purpose', 'phone', 'name', 'campaign', 'template', 'type', 'status', 'delivered_utc', 'read_utc', 'error_code', 'error', 'mock',
        ], function ($write) use ($q) {
            $campaigns = DB::table('campaigns')->pluck('name', 'id');
            $templates = DB::table('whatsapp_templates')->pluck('name', 'id');
            // Keyset pagination on the primary key: constant cost per chunk, even at millions of rows.
            $q->chunkById(2000, function ($rows) use ($write, $campaigns, $templates) {
                $contacts = DB::table('contacts')->whereIn('id', $rows->pluck('contact_id')->unique())->get(['id', 'name', 'phone_e164'])->keyBy('id');
                foreach ($rows as $m) {
                    $c = $contacts[$m->contact_id] ?? null;
                    $write([$m->created_at, $m->direction, $m->purpose, $c?->phone_e164, $c?->name, $campaigns[$m->campaign_id] ?? null, $templates[$m->template_id] ?? null,
                        $m->message_type, $m->status, $m->delivered_at, $m->read_at, $m->error_code, $m->error_message, $m->transport === 'mock' ? 'yes' : 'no']);
                }
            }, 'm.id', 'id');
        });
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'direction' => ['nullable', 'in:inbound,outbound'],
            'purpose' => ['nullable', 'in:campaign,test,inbox'],
            'status' => ['nullable', 'in:accepted,sent,delivered,read,failed,received'],
            'campaign_id' => ['nullable', 'integer'],
            'contact_id' => ['nullable', 'integer'],
            'transport' => ['nullable', 'in:live,mock'],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
    }

    private function query(array $f, bool $joins = true): Builder
    {
        return DB::table('messages as m')
            ->when($joins, fn ($q) => $q->join('contacts as c', 'c.id', '=', 'm.contact_id')
                ->leftJoin('campaigns as k', 'k.id', '=', 'm.campaign_id')
                ->leftJoin('whatsapp_templates as t', 't.id', '=', 'm.template_id'))
            ->when($f['direction'] ?? null, fn ($q, $v) => $q->where('m.direction', $v))
            ->when($f['purpose'] ?? null, fn ($q, $v) => $q->where('m.purpose', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('m.status', $v))
            ->when($f['campaign_id'] ?? null, fn ($q, $v) => $q->where('m.campaign_id', $v))
            ->when($f['contact_id'] ?? null, fn ($q, $v) => $q->where('m.contact_id', $v))
            ->when($f['transport'] ?? null, fn ($q, $v) => $q->where('m.transport', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('m.created_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('m.created_at', '<=', Carbon::parse($v)->endOfDay()))
            ->when($f['q'] ?? null, function ($q, $t) {
                // Find matching contacts first (small table), then their messages by index.
                $like = '%'.addcslashes($t, '%_\\').'%';
                $digits = preg_replace('/\D/', '', $t);
                $ids = DB::table('contacts')->where(fn ($w) => $w->where('name', 'like', $like)
                    ->when(strlen($digits) >= 4, fn ($w) => $w->orWhere('phone_e164', 'like', '%'.$digits.'%')))
                    ->limit(1000)->pluck('id')->all();
                $q->where(fn ($w) => $w->whereIn('m.contact_id', $ids ?: [0])->orWhere('m.whatsapp_message_id', $t));
            });
    }

    private function row(object $m): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v, 'UTC')->toIso8601String() : null;

        return [
            'id' => $m->id, 'direction' => $m->direction, 'type' => $m->message_type, 'purpose' => $m->purpose, 'transport' => $m->transport,
            'status' => $m->status, 'error_code' => $m->error_code, 'error_message' => $m->error_message,
            'created_at' => $iso($m->created_at), 'sent_at' => $iso($m->sent_at), 'delivered_at' => $iso($m->delivered_at),
            'read_at' => $iso($m->read_at), 'failed_at' => $iso($m->failed_at),
            'campaign' => $m->campaign_id ? ['id' => $m->campaign_id, 'name' => $m->campaign_name] : null,
            'contact' => ['id' => $m->contact_id, 'name' => $m->contact_name, 'phone' => $m->phone_e164],
            'template' => $m->template_name,
        ];
    }
}
