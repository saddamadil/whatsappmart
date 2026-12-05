<?php

namespace App\Services\WhatsApp;

use App\Jobs\ProcessWebhookJob;
use App\Models\WebhookEvent;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The single entry point to the WhatsApp Cloud API (spec section 9).
 * Every send validates the message against the template before calling Meta.
 */
class WhatsAppService
{
    /** Fields read from the business phone number. Newer fields fall back to the core set if Meta rejects them. */
    public const PHONE_FIELDS = 'display_phone_number,verified_name,quality_rating,status,name_status,platform_type,throughput,whatsapp_business_manager_messaging_limit,health_status,is_on_biz_app';

    public const PHONE_FIELDS_CORE = 'display_phone_number,verified_name,quality_rating,status,name_status,platform_type,throughput';

    public const TEMPLATE_FIELDS = 'id,name,language,status,category,parameter_format,components,quality_score,rejected_reason';

    public function __construct(private readonly GraphClient $graph, private readonly TemplateMessageBuilder $builder) {}

    // ---------------------------------------------------------------- sending

    /**
     * @return array{wamid: string, wa_id: ?string, transport: string}
     *
     * @throws TemplateValidationException when the values don't satisfy the template
     * @throws GraphException when Meta rejects the request
     */
    public function sendTemplateMessage(WhatsAppAccount $account, string $toE164, WhatsAppTemplate $template, array $values = []): array
    {
        $built = $this->builder->build($template, $values);
        if ($built['errors']) {
            throw new TemplateValidationException($built['errors']);
        }

        $payload = ['name' => $template->name, 'language' => ['code' => $template->language]];
        if ($built['components']) {
            $payload['components'] = $built['components'];
        }

        return $this->send($account, $toE164, ['type' => 'template', 'template' => $payload]);
    }

    /** A template with an image, video or document header (the media is given as an https link or uploaded media id). */
    public function sendMediaTemplateMessage(WhatsAppAccount $account, string $toE164, WhatsAppTemplate $template, array $media, array $values = []): array
    {
        return $this->sendTemplateMessage($account, $toE164, $template, ['header_media' => $media] + $values);
    }

    /** Free-form text: only allowed inside the 24-hour customer service window (Meta returns 131047 otherwise). */
    public function sendTextMessage(WhatsAppAccount $account, string $toE164, string $text): array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 4096) {
            throw new TemplateValidationException(['A text message must be between 1 and 4,096 characters.']);
        }

        return $this->send($account, $toE164, ['type' => 'text', 'text' => ['preview_url' => false, 'body' => $text]]);
    }

    private function send(WhatsAppAccount $account, string $toE164, array $message): array
    {
        $to = ltrim($toE164, '+');
        if (! preg_match('/^\d{7,15}$/', $to)) {
            throw new TemplateValidationException(["{$toE164} is not an international phone number."]);
        }
        $response = $this->graph->post($account->phone_number_id.'/messages', $this->token($account), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
        ] + $message);

        $wamid = $response['messages'][0]['id'] ?? null;
        if (! $wamid) {
            throw new GraphException('Meta accepted the request but returned no message id.', 502);
        }

        return ['wamid' => $wamid, 'wa_id' => $response['contacts'][0]['wa_id'] ?? null, 'transport' => $this->graph->isMock() ? 'mock' : 'live'];
    }

    // -------------------------------------------------------------- templates

    public function getTemplates(WhatsAppAccount $account): array
    {
        return $this->graph->getAll($account->waba_id.'/message_templates', $this->token($account), ['fields' => self::TEMPLATE_FIELDS, 'limit' => 100]);
    }

    /** Upserts every template from Meta; templates no longer returned are marked DELETED (kept for campaign history). */
    public function syncTemplates(WhatsAppAccount $account): array
    {
        $remote = $this->getTemplates($account);
        $now = now();
        $seen = [];

        DB::transaction(function () use ($remote, $account, $now, &$seen) {
            foreach ($remote as $t) {
                $seen[] = (string) $t['id'];
                WhatsAppTemplate::updateOrCreate(
                    ['whatsapp_account_id' => $account->id, 'meta_template_id' => (string) $t['id']],
                    [
                        'name' => $t['name'],
                        'language' => $t['language'],
                        'category' => strtoupper($t['category'] ?? 'UTILITY'),
                        'parameter_format' => isset($t['parameter_format']) ? strtoupper($t['parameter_format']) : null,
                        'status' => strtoupper($t['status'] ?? 'PENDING'),
                        'components_json' => $t['components'] ?? [],
                        'quality_status' => is_array($t['quality_score'] ?? null) ? ($t['quality_score']['score'] ?? null) : ($t['quality_score'] ?? null),
                        'rejected_reason' => ($t['rejected_reason'] ?? 'NONE') === 'NONE' ? null : $t['rejected_reason'],
                        'last_synced_at' => $now,
                    ],
                );
            }
            WhatsAppTemplate::where('whatsapp_account_id', $account->id)->whereNotIn('meta_template_id', $seen ?: ['-'])
                ->where('status', '!=', 'DELETED')->update(['status' => 'DELETED', 'last_synced_at' => $now]);
            $account->forceFill(['templates_synced_at' => $now])->save();
        });

        return ['synced' => count($remote)];
    }

    // ---------------------------------------------------------------- account

    /** Live number details: status, quality, messaging limit, throughput, health and coexistence. */
    public function getAccountStatus(WhatsAppAccount $account, ?string $token = null): array
    {
        $token ??= $this->token($account);
        try {
            $phone = $this->graph->get($account->phone_number_id, $token, ['fields' => self::PHONE_FIELDS]);
        } catch (GraphException $e) {
            if ($e->graphCode !== 100) {
                throw $e;
            }
            // A field this API version doesn't know (e.g. is_on_biz_app on a non-coexistence number): retry with the core set.
            $phone = $this->graph->get($account->phone_number_id, $token, ['fields' => self::PHONE_FIELDS_CORE]);
        }
        $waba = $this->graph->get($account->waba_id, $token, ['fields' => 'name,account_review_status']);

        $coexistence = (bool) ($phone['is_on_biz_app'] ?? false);
        $level = $phone['throughput']['level'] ?? null;
        $canSend = strtoupper((string) ($phone['health_status']['can_send_message'] ?? ''));

        return [
            'display_phone' => $phone['display_phone_number'] ?? null,
            'verified_name' => $phone['verified_name'] ?? null,
            'business_name' => $waba['name'] ?? null,
            'quality_rating' => isset($phone['quality_rating']) ? strtoupper($phone['quality_rating']) : null,
            'number_status' => $phone['status'] ?? null,
            'name_status' => $phone['name_status'] ?? null,
            'platform_type' => $phone['platform_type'] ?? null,
            'throughput_level' => $level,
            'messaging_limit' => MessagingLimit::normalize($phone['whatsapp_business_manager_messaging_limit'] ?? null),
            'is_coexistence' => $coexistence,
            'health_status' => match ($canSend) {
                'AVAILABLE' => 'available',
                'LIMITED' => 'limited',
                'BLOCKED' => 'blocked',
                default => 'unknown',
            },
            'health_json' => $phone['health_status'] ?? null,
            'account_review_status' => $waba['account_review_status'] ?? null,
            'throughput_cap' => MessagingLimit::throughputCap($level, $coexistence),
        ];
    }

    /** Subscribes this app to the WhatsApp Business Account so its webhooks reach this server. */
    public function subscribeApp(WhatsAppAccount $account, ?string $token = null): void
    {
        $this->graph->post($account->waba_id.'/subscribed_apps', $token ?? $this->token($account));
    }

    /** Confirms the phone number belongs to the WABA the admin entered. */
    public function phoneBelongsToWaba(string $wabaId, string $phoneNumberId, string $token): bool
    {
        if ($this->graph->isMock()) {
            return true; // the mock has no way to know your real IDs
        }
        $numbers = $this->graph->getAll($wabaId.'/phone_numbers', $token, ['fields' => 'id', 'limit' => 100], 5);

        return collect($numbers)->pluck('id')->map(fn ($id) => (string) $id)->contains($phoneNumberId);
    }

    /** Token expiry and permissions via /debug_token (needs META_APP_ID and META_APP_SECRET). Null when not configured. */
    public function inspectToken(string $token): ?array
    {
        $appId = config('whatsapp.app_id');
        $secret = config('whatsapp.app_secret');
        if (! $appId || ! $secret) {
            return null;
        }
        $data = $this->graph->get('debug_token', $appId.'|'.$secret, ['input_token' => $token])['data'] ?? [];

        return [
            'is_valid' => (bool) ($data['is_valid'] ?? false),
            'expires_at' => ! empty($data['expires_at']) ? (int) $data['expires_at'] : null, // 0 = never expires
            'scopes' => $data['scopes'] ?? [],
        ];
    }

    // --------------------------------------------------------------- webhooks

    /** GET verification handshake. Returns the challenge to echo, or null to refuse. */
    public function verifyWebhook(?string $mode, ?string $token, ?string $challenge): ?string
    {
        $expected = (string) config('whatsapp.verify_token');

        return $mode === 'subscribe' && $expected !== '' && is_string($token) && hash_equals($expected, $token) && $challenge !== null
            ? $challenge
            : null;
    }

    /** True when X-Hub-Signature-256 matches HMAC-SHA256 of the exact raw body with the app secret. */
    public function signatureIsValid(string $rawBody, ?string $header): bool
    {
        $secret = (string) config('whatsapp.app_secret');
        if ($secret === '' || ! $header || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $rawBody, $secret), $header);
    }

    /** Stores the event once (duplicates by body hash are ignored) and queues it. Returns false for a duplicate. */
    public function processWebhook(string $rawBody): bool
    {
        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            throw new RuntimeException('Webhook body is not JSON.');
        }
        $field = $payload['entry'][0]['changes'][0]['field'] ?? null;

        try {
            $event = WebhookEvent::create([
                'event_hash' => hash('sha256', $rawBody),
                'event_type' => is_string($field) ? mb_substr($field, 0, 40) : null,
                'payload_json' => $payload,
                'processing_status' => 'pending',
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        ProcessWebhookJob::dispatch($event->id);

        return true;
    }

    private function token(WhatsAppAccount $account): string
    {
        $token = $account->credential?->encrypted_access_token;
        if (! $token) {
            throw new RuntimeException("No access token is stored for {$account->display_phone}.");
        }

        return $token;
    }
}
