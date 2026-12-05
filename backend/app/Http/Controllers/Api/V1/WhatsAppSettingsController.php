<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Analytics\DashboardStats;
use App\Services\Audit\AuditLogger;
use App\Services\WhatsApp\AccountManager;
use App\Services\WhatsApp\GraphClient;
use App\Services\WhatsApp\GraphException;
use App\Services\WhatsApp\MessagingLimit;
use App\Services\WhatsApp\TestMessageService;
use App\Services\WhatsApp\WhatsAppService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WhatsAppSettingsController extends Controller
{
    public function __construct(private readonly AccountManager $accounts, private readonly AuditLogger $audit) {}

    public function show(GraphClient $graph): JsonResponse
    {
        $version = (string) config('whatsapp.graph_version');

        return ApiResponse::ok([
            'mode' => $graph->isMock() ? 'mock' : 'live',
            'graph_version' => preg_match('/^v\d+\.\d+$/', $version) ? $version : null,
            'configuration' => [
                'app_id' => (bool) config('whatsapp.app_id'),
                'app_secret' => (bool) config('whatsapp.app_secret'),
                'verify_token' => (bool) config('whatsapp.verify_token'),
                'graph_version' => (bool) preg_match('/^v\d+\.\d+$/', $version),
            ],
            'webhook_url' => rtrim((string) config('app.url'), '/').'/webhooks/whatsapp',
            // Shown to the signed-in administrator only, to paste into Meta's webhook settings.
            'verify_token' => (string) config('whatsapp.verify_token') ?: null,
            'webhook_fields' => ['messages', 'message_template_status_update', 'message_template_quality_update', 'template_category_update', 'phone_number_quality_update', 'account_alerts', 'business_capability_update'],
            'accounts' => WhatsAppAccount::with('credential')->orderBy('id')->get()->map(fn ($a) => $this->present($a)),
        ]);
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'waba_id' => ['required', 'regex:/^\d{5,25}$/'],
            'phone_number_id' => ['required', 'regex:/^\d{5,25}$/'],
            'access_token' => ['required', 'string', 'min:20', 'max:1024'],
        ], [
            'waba_id.regex' => 'The WhatsApp Business Account ID is a long number (WhatsApp > API Setup).',
            'phone_number_id.regex' => 'The phone number ID is a long number (WhatsApp > API Setup), not the phone number itself.',
        ]);

        $this->guardConfigured();
        $account = $this->accounts->connect($data['waba_id'], $data['phone_number_id'], trim($data['access_token']));

        return ApiResponse::ok($this->present($account), status: 201);
    }

    public function update(Request $request, WhatsAppAccount $account): JsonResponse
    {
        $cap = MessagingLimit::throughputCap($account->throughput_level, $account->is_coexistence);
        $data = $request->validate(['throughput_mps' => ['required', 'integer', 'min:1', 'max:'.$cap]], [
            'throughput_mps.max' => "Meta allows at most {$cap} messages per second for this number.",
        ]);
        $account->forceFill($data)->save();
        $this->audit->log('whatsapp.throughput_changed', $account, metadata: $data);

        return ApiResponse::ok($this->present($account->load('credential')));
    }

    public function replaceToken(Request $request, WhatsAppAccount $account): JsonResponse
    {
        $data = $request->validate(['access_token' => ['required', 'string', 'min:20', 'max:1024']]);
        $this->accounts->replaceToken($account->load('credential'), trim($data['access_token']));

        return ApiResponse::ok($this->present($account->fresh('credential')));
    }

    public function refresh(WhatsAppAccount $account, WhatsAppService $wa): JsonResponse
    {
        $account = $this->accounts->refresh($account->load('credential'));
        if ($account->connection_status === 'connected') {
            try {
                $wa->syncTemplates($account);
            } catch (GraphException $e) {
                $account->forceFill(['last_error' => 'Template sync: '.$e->friendly()])->save();
            }
        }

        return ApiResponse::ok($this->present($account->fresh('credential')));
    }

    /** Disconnect: deletes the stored token and stops all sending. History (messages, inbox, campaigns) is kept. */
    public function destroy(WhatsAppAccount $account): JsonResponse
    {
        $active = DB::table('campaigns')->where('whatsapp_account_id', $account->id)->whereIn('status', ['QUEUED', 'SENDING'])->exists();
        if ($active) {
            return ApiResponse::error('A campaign is sending from this number. Pause or cancel it first.', 409);
        }
        DB::transaction(function () use ($account) {
            $account->credential()->delete();
            $account->forceFill(['connection_status' => 'disconnected'])->save();
        });
        $this->audit->log('whatsapp.disconnected', $account);

        return ApiResponse::ok($this->present($account->fresh('credential')));
    }

    public function test(Request $request, TestMessageService $tests): JsonResponse
    {
        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', 'exists:whatsapp_accounts,id'],
            'template_id' => ['required', 'integer', 'exists:whatsapp_templates,id'],
            'to' => ['required', 'string', 'max:40'],
            'region' => ['nullable', 'string', 'size:2'],
            'values' => ['sometimes', 'array'],
        ]);
        $account = WhatsAppAccount::with('credential')->findOrFail($data['whatsapp_account_id']);
        if ($account->connection_status !== 'connected') {
            return ApiResponse::error('This number is not connected.', 409);
        }
        $message = $tests->send($account, $data['to'], $data['region'] ?? null, WhatsAppTemplate::findOrFail($data['template_id']), $data['values'] ?? []);

        return ApiResponse::ok([
            'message_id' => $message->id,
            'whatsapp_message_id' => $message->whatsapp_message_id,
            'transport' => $message->transport,
            'status' => $message->status,
        ], status: 201);
    }

    /** Delivery status of a test message, polled by the connection page. */
    public function testStatus(Message $message): JsonResponse
    {
        abort_unless($message->purpose === 'test', 404);

        return ApiResponse::ok([
            'status' => $message->status, 'transport' => $message->transport,
            'error_code' => $message->error_code, 'error_message' => $message->error_message,
            'sent_at' => $message->sent_at?->toIso8601String(), 'delivered_at' => $message->delivered_at?->toIso8601String(), 'read_at' => $message->read_at?->toIso8601String(),
        ]);
    }

    public function usage(DashboardStats $stats): JsonResponse
    {
        return ApiResponse::ok($stats->capacity());
    }

    private function guardConfigured(): void
    {
        $missing = array_keys(array_filter([
            'WHATSAPP_GRAPH_VERSION' => ! preg_match('/^v\d+\.\d+$/', (string) config('whatsapp.graph_version')),
            'META_APP_SECRET' => ! config('whatsapp.app_secret'),
            'WHATSAPP_VERIFY_TOKEN' => ! config('whatsapp.verify_token'),
        ]));
        if ($missing) {
            abort(ApiResponse::error('Set '.implode(', ', $missing).' in the server .env file first, then restart the containers.', 409));
        }
    }

    private function present(WhatsAppAccount $a): array
    {
        $counts = WhatsAppTemplate::where('whatsapp_account_id', $a->id)->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');
        $cap = MessagingLimit::throughputCap($a->throughput_level, $a->is_coexistence);
        $entities = collect($a->health_json['entities'] ?? [])->map(fn ($e) => [
            'entity_type' => $e['entity_type'] ?? null,
            'can_send_message' => $e['can_send_message'] ?? null,
            'errors' => collect($e['errors'] ?? [])->map(fn ($x) => trim(($x['error_description'] ?? '').' '.($x['possible_solution'] ?? '')))->filter()->values(),
        ])->filter(fn ($e) => $e['can_send_message'] && $e['can_send_message'] !== 'AVAILABLE')->values();

        return [
            'id' => $a->id,
            'waba_id' => $a->waba_id,
            'phone_number_id' => $a->phone_number_id,
            'display_phone' => $a->display_phone,
            'verified_name' => $a->verified_name,
            'business_name' => $a->business_name,
            'connection_status' => $a->connection_status,
            'number_status' => $a->number_status,
            'name_status' => $a->name_status,
            'platform_type' => $a->platform_type,
            'quality_rating' => $a->quality_rating,
            'messaging_limit' => $a->messaging_limit,
            'throughput_level' => $a->throughput_level,
            'throughput_cap' => $cap,
            'throughput_mps' => $a->throughput_mps,
            'is_coexistence' => $a->is_coexistence,
            'health_status' => $a->health_status,
            'health_issues' => $entities,
            'account_review_status' => $a->account_review_status,
            'token' => $a->credential ? [
                'expires_at' => $a->credential->token_expires_at?->toIso8601String(),
                'never_expires' => $a->credential->token_expires_at === null,
                'scopes' => $a->credential->scopes_json ?? [],
                'validated_at' => $a->credential->validated_at?->toIso8601String(),
            ] : null,
            'templates' => ['approved' => (int) ($counts['APPROVED'] ?? 0), 'pending' => (int) ($counts['PENDING'] ?? 0), 'rejected' => (int) ($counts['REJECTED'] ?? 0), 'total' => (int) $counts->sum()],
            'webhooks_subscribed_at' => $a->webhooks_subscribed_at?->toIso8601String(),
            'templates_synced_at' => $a->templates_synced_at?->toIso8601String(),
            'last_health_check_at' => $a->last_health_check_at?->toIso8601String(),
            'last_error' => $a->last_error,
        ];
    }
}
