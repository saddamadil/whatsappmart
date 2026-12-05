<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCredential;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Connects a number with a system-user token, and keeps its live status (limit, quality, health) current. */
class AccountManager
{
    private const REQUIRED_SCOPES = ['whatsapp_business_messaging', 'whatsapp_business_management'];

    public function __construct(private readonly WhatsAppService $wa, private readonly AuditLogger $audit) {}

    /**
     * Validates everything with Meta before saving: the token works, the number belongs to the WABA,
     * and the app can subscribe to the WABA's webhooks. Nothing is stored if any step fails.
     */
    public function connect(string $wabaId, string $phoneNumberId, string $token): WhatsAppAccount
    {
        $tokenInfo = $this->checkToken($token);

        try {
            if (! $this->wa->phoneBelongsToWaba($wabaId, $phoneNumberId, $token)) {
                throw ValidationException::withMessages(['phone_number_id' => 'This phone number ID is not in that WhatsApp Business Account. Copy both IDs from WhatsApp > API Setup.']);
            }
            $probe = new WhatsAppAccount(['waba_id' => $wabaId, 'phone_number_id' => $phoneNumberId]);
            $status = $this->wa->getAccountStatus($probe, $token);
            $this->wa->subscribeApp($probe, $token);
        } catch (GraphException $e) {
            throw ValidationException::withMessages(['access_token' => $e->friendly()]);
        }

        $account = DB::transaction(function () use ($wabaId, $phoneNumberId, $token, $status, $tokenInfo) {
            $account = WhatsAppAccount::firstOrNew(['phone_number_id' => $phoneNumberId]);
            $account->fill(['waba_id' => $wabaId]);
            $this->applyStatus($account, $status);
            $account->forceFill([
                'connection_status' => 'connected',
                'webhooks_subscribed_at' => now(),
                'throughput_mps' => min($account->throughput_mps ?: (int) config('whatsapp.default_throughput_mps'), $status['throughput_cap']),
            ])->save();

            WhatsAppCredential::updateOrCreate(['whatsapp_account_id' => $account->id], [
                'encrypted_access_token' => $token,
                'token_expires_at' => $tokenInfo['expires_at'] ? Carbon::createFromTimestamp($tokenInfo['expires_at']) : null,
                'scopes_json' => $tokenInfo['scopes'],
                'validated_at' => now(),
            ]);

            return $account;
        });

        $this->audit->log('whatsapp.connected', $account, metadata: ['waba_id' => $wabaId, 'phone' => $account->display_phone]);

        try {
            $this->wa->syncTemplates($account->load('credential'));
        } catch (GraphException $e) {
            $account->forceFill(['last_error' => 'Template sync: '.$e->friendly()])->save();
        }

        return $account->fresh('credential');
    }

    public function replaceToken(WhatsAppAccount $account, string $token): void
    {
        $tokenInfo = $this->checkToken($token);
        try {
            $this->wa->getAccountStatus($account, $token);
        } catch (GraphException $e) {
            throw ValidationException::withMessages(['access_token' => $e->friendly()]);
        }
        $account->credential()->updateOrCreate([], [
            'encrypted_access_token' => $token,
            'token_expires_at' => $tokenInfo['expires_at'] ? Carbon::createFromTimestamp($tokenInfo['expires_at']) : null,
            'scopes_json' => $tokenInfo['scopes'],
            'validated_at' => now(),
        ]);
        $this->audit->log('whatsapp.token_replaced', $account);
        $this->refresh($account->fresh('credential'));
    }

    /** Re-reads limit, quality, throughput and health from Meta. Errors are stored, not thrown. */
    public function refresh(WhatsAppAccount $account): WhatsAppAccount
    {
        try {
            $status = $this->wa->getAccountStatus($account);
            $this->applyStatus($account, $status);
            $account->forceFill([
                'connection_status' => 'connected',
                'last_error' => null,
                'throughput_mps' => min($account->throughput_mps, $status['throughput_cap']),
            ])->save();
        } catch (GraphException $e) {
            $account->forceFill([
                'connection_status' => $e->isAuthError() ? 'error' : $account->connection_status,
                'last_error' => $e->friendly(),
                'last_health_check_at' => now(),
            ])->save();
        }

        return $account;
    }

    private function applyStatus(WhatsAppAccount $account, array $s): void
    {
        $account->forceFill([
            'display_phone' => $s['display_phone'],
            'verified_name' => $s['verified_name'],
            'business_name' => $s['business_name'],
            'quality_rating' => $s['quality_rating'],
            'number_status' => $s['number_status'],
            'name_status' => $s['name_status'],
            'platform_type' => $s['platform_type'],
            'throughput_level' => $s['throughput_level'],
            'messaging_limit' => $s['messaging_limit'] ?? $account->messaging_limit,
            'is_coexistence' => $s['is_coexistence'],
            'health_status' => $s['health_status'],
            'health_json' => $s['health_json'],
            'account_review_status' => $s['account_review_status'],
            'last_health_check_at' => now(),
        ]);
    }

    /** @return array{expires_at: ?int, scopes: array} */
    private function checkToken(string $token): array
    {
        try {
            $info = $this->wa->inspectToken($token);
        } catch (GraphException $e) {
            throw ValidationException::withMessages(['access_token' => $e->friendly()]);
        }
        if ($info === null) {
            return ['expires_at' => null, 'scopes' => []]; // app id/secret not configured: the live calls below still validate the token
        }
        if (! $info['is_valid']) {
            throw ValidationException::withMessages(['access_token' => 'Meta says this token is not valid. Generate a new system user token.']);
        }
        $missing = array_diff(self::REQUIRED_SCOPES, $info['scopes']);
        if ($missing) {
            throw ValidationException::withMessages(['access_token' => 'The token is missing these permissions: '.implode(', ', $missing).'.']);
        }

        return ['expires_at' => $info['expires_at'], 'scopes' => $info['scopes']];
    }
}
