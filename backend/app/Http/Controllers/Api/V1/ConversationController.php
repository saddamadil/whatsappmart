<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\WhatsAppTemplate;
use App\Services\Inbox\InboxService;
use App\Services\WhatsApp\TemplateMessageBuilder;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Inbox (spec section 13): GET /conversations, GET /conversations/{id}, POST /conversations/{id}/reply. */
class ConversationController extends Controller
{
    public function __construct(private readonly InboxService $inbox, private readonly TemplateMessageBuilder $builder) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', 'in:open,closed,all'],
            'unread' => ['nullable', 'in:0,1'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = DB::table('conversations as v')->join('contacts as c', 'c.id', '=', 'v.contact_id')
            ->when(($f['status'] ?? 'open') !== 'all', fn ($q) => $q->where('v.status', $f['status'] ?? 'open'))
            ->when(($f['unread'] ?? null) === '1', fn ($q) => $q->where('v.unread_count', '>', 0))
            ->when($f['q'] ?? null, function ($q, $t) {
                $like = '%'.addcslashes($t, '%_\\').'%';
                $digits = preg_replace('/\D/', '', $t);
                $q->where(fn ($w) => $w->where('c.name', 'like', $like)->when(strlen($digits) >= 3, fn ($w) => $w->orWhere('c.phone_e164', 'like', '%'.$digits.'%')));
            })
            ->orderByDesc('v.last_message_at')->orderByDesc('v.id')
            ->select('v.id', 'v.status', 'v.unread_count', 'v.last_inbound_at', 'v.last_message_at', 'c.id as contact_id', 'c.name', 'c.phone_e164', 'c.consent_status')
            ->selectSub(fn ($s) => $s->from('conversation_messages as m')->whereColumn('m.conversation_id', 'v.id')->orderByDesc('m.id')->limit(1)->select('m.content'), 'last_content')
            ->selectSub(fn ($s) => $s->from('conversation_messages as m')->whereColumn('m.conversation_id', 'v.id')->orderByDesc('m.id')->limit(1)->select('m.direction'), 'last_direction')
            ->paginate(30);

        $counts = DB::table('conversations')->selectRaw("SUM(status = 'open') as open, SUM(status = 'closed') as closed, SUM(unread_count > 0) as unread")->first();

        return ApiResponse::ok(
            array_map(fn ($r) => [
                'id' => $r->id, 'status' => $r->status, 'unread_count' => (int) $r->unread_count,
                'window_open' => $this->windowOpen($r->last_inbound_at),
                'last_message_at' => $this->iso($r->last_message_at),
                'last_message' => mb_substr((string) $r->last_content, 0, 140), 'last_direction' => $r->last_direction,
                'contact' => ['id' => $r->contact_id, 'name' => $r->name, 'phone' => $r->phone_e164, 'consent' => $r->consent_status],
            ], $page->items()),
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => 30,
                'counts' => ['open' => (int) $counts->open, 'closed' => (int) $counts->closed, 'unread' => (int) $counts->unread]],
        );
    }

    /**
     * The thread: inbox messages plus the campaign and test templates this contact received from the
     * same number, newest 100 (pass before=<ISO time> for older). Opening it marks it read.
     */
    public function show(Request $request, Conversation $conversation): JsonResponse
    {
        $before = $request->validate(['before' => ['nullable', 'date']])['before'] ?? null;
        $before = $before ? Carbon::parse($before) : null;
        $conversation->load('contact');

        $inbox = DB::table('conversation_messages')->where('conversation_id', $conversation->id)
            ->when($before, fn ($q) => $q->where('sent_at', '<', $before))
            ->orderByDesc('sent_at')->limit(100)->get()
            ->map(fn ($m) => [
                'key' => 'c'.$m->id, 'kind' => 'inbox', 'direction' => $m->direction, 'type' => $m->message_type,
                'content' => $m->content, 'media' => $m->media_json ? json_decode($m->media_json, true) : null,
                'status' => $m->status, 'error' => $m->error_message, 'at' => $this->iso($m->sent_at ?? $m->created_at),
            ]);

        $campaign = DB::table('messages as m')
            ->leftJoin('campaigns as k', 'k.id', '=', 'm.campaign_id')
            ->leftJoin('campaign_recipients as r', 'r.message_id', '=', 'm.id')
            ->where('m.contact_id', $conversation->contact_id)->where('m.whatsapp_account_id', $conversation->whatsapp_account_id)
            ->where('m.direction', 'outbound')->whereIn('m.purpose', ['campaign', 'test'])
            ->when($before, fn ($q) => $q->where('m.created_at', '<', $before))
            ->orderByDesc('m.created_at')->limit(100)
            ->get(['m.id', 'm.purpose', 'm.status', 'm.template_id', 'm.error_message', 'm.created_at', 'm.transport', 'k.id as campaign_id', 'k.name as campaign_name', 'r.values_json']);
        $templates = WhatsAppTemplate::whereIn('id', $campaign->pluck('template_id')->filter()->unique())->get()->keyBy('id');
        $campaign = $campaign->map(function ($m) use ($templates) {
            $t = $templates[$m->template_id] ?? null;
            $values = $m->values_json ? json_decode($m->values_json, true) : [];

            return [
                'key' => 'm'.$m->id, 'kind' => $m->purpose, 'direction' => 'outbound', 'type' => 'template',
                'content' => $t ? ($this->builder->render($t, $values)['body'] ?? $t->name) : 'Template message',
                'media' => ['template' => $t?->name, 'campaign' => $m->campaign_name, 'campaign_id' => $m->campaign_id, 'mock' => $m->transport === 'mock'],
                'status' => $m->status, 'error' => $m->error_message, 'at' => $this->iso($m->created_at),
            ];
        });

        // Oldest first; a campaign message sent in the same second as a reply comes before it.
        $items = $inbox->concat($campaign)->sortBy(fn ($m) => $m['at'].($m['kind'] === 'inbox' ? '1' : '0'))->values();
        $items = $items->slice(max(0, $items->count() - 100))->values();

        if ($conversation->unread_count > 0) {
            $conversation->forceFill(['unread_count' => 0])->save();
        }
        $c = $conversation->contact;
        $suppressed = DB::table('suppression_list')->where('phone_e164', $c->phone_e164)->exists();

        return ApiResponse::ok([
            'id' => $conversation->id, 'status' => $conversation->status,
            'window_open' => $conversation->isServiceWindowOpen(),
            'window_closes_at' => $conversation->last_inbound_at?->copy()->addDay()->toIso8601String(),
            'last_inbound_at' => $conversation->last_inbound_at?->toIso8601String(),
            'whatsapp_account_id' => $conversation->whatsapp_account_id,
            'contact' => [
                'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone_e164, 'company' => $c->company, 'city' => $c->city,
                'country' => $c->country, 'consent' => $c->consent_status?->value ?? $c->consent_status, 'suppressed' => $suppressed,
            ],
            'messages' => $items,
            'has_older' => $items->count() >= 100,
        ]);
    }

    public function reply(Request $request, Conversation $conversation): JsonResponse
    {
        $data = $request->validate([
            'text' => ['required_without:template_id', 'nullable', 'string', 'max:4096'],
            'template_id' => ['required_without:text', 'nullable', 'integer', 'exists:whatsapp_templates,id'],
            'values' => ['nullable', 'array'],
        ]);
        $conversation->load('contact');
        $msg = ! empty($data['template_id'])
            ? $this->inbox->replyTemplate($conversation, WhatsAppTemplate::findOrFail($data['template_id']), $data['values'] ?? [], $request->user()?->id)
            : $this->inbox->replyText($conversation, (string) $data['text'], $request->user()?->id);

        return ApiResponse::ok(['id' => $msg->id, 'whatsapp_message_id' => $msg->whatsapp_message_id, 'status' => $msg->status], status: 201);
    }

    public function update(Request $request, Conversation $conversation): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:open,closed']]);
        $conversation->forceFill(['status' => $data['status']])->save();

        return ApiResponse::ok(['id' => $conversation->id, 'status' => $conversation->status]);
    }

    private function windowOpen(?string $lastInbound): bool
    {
        return $lastInbound !== null && Carbon::parse($lastInbound, 'UTC')->gt(now()->subDay());
    }

    private function iso(?string $v): ?string
    {
        return $v ? Carbon::parse($v, 'UTC')->toIso8601String() : null;
    }
}
