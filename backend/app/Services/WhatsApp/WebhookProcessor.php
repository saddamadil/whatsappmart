<?php

namespace App\Services\WhatsApp;

use App\Jobs\RefreshWhatsAppAccountJob;
use App\Jobs\UpdateMessageStatusJob;
use App\Models\SystemLog;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;

/** Routes each change in a stored webhook event to the right handler. */
class WebhookProcessor
{
    public function __construct(private readonly StatusProcessor $statuses, private readonly InboundProcessor $inbound) {}

    /** @return array<string, int> counts of what was handled, for the event record */
    public function handle(array $payload): array
    {
        $counts = ['statuses' => 0, 'deferred' => 0, 'messages' => 0, 'other' => 0];
        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return $counts;
        }

        foreach ($payload['entry'] ?? [] as $entry) {
            $wabaId = (string) ($entry['id'] ?? '');
            foreach ($entry['changes'] ?? [] as $change) {
                $field = $change['field'] ?? '';
                $value = $change['value'] ?? [];
                match ($field) {
                    'messages' => $this->messages($value, $counts),
                    'message_template_status_update' => $this->templateStatus($value),
                    'message_template_quality_update' => $this->templateQuality($value),
                    'template_category_update' => $this->templateCategory($value),
                    'phone_number_quality_update', 'business_capability_update', 'account_update', 'phone_number_name_update' => $this->refreshAccounts($wabaId, $field, $value),
                    'account_alerts' => SystemLog::create(['level' => 'warning', 'event' => 'whatsapp.account_alert', 'context_json' => $value]),
                    default => null,
                };
                if ($field !== 'messages') {
                    $counts['other']++;
                }
            }
        }

        return $counts;
    }

    private function messages(array $value, array &$counts): void
    {
        $phoneId = (string) ($value['metadata']['phone_number_id'] ?? '');
        $account = WhatsAppAccount::where('phone_number_id', $phoneId)->first();
        if (! $account) {
            SystemLog::create(['level' => 'warning', 'event' => 'whatsapp.webhook_unknown_number', 'context_json' => ['phone_number_id' => $phoneId]]);

            return;
        }

        foreach ($value['statuses'] ?? [] as $status) {
            if ($this->statuses->apply($status)) {
                $counts['statuses']++;
            } else {
                // Status arrived before the send finished saving the message id: try again shortly.
                UpdateMessageStatusJob::dispatch($status)->delay(now()->addSeconds(15));
                $counts['deferred']++;
            }
        }
        foreach ($value['messages'] ?? [] as $message) {
            if ($this->inbound->handle($account, $message, $value['contacts'] ?? []) === 'saved') {
                $counts['messages']++;
            }
        }
        foreach ($value['errors'] ?? [] as $error) {
            SystemLog::create(['level' => 'error', 'event' => 'whatsapp.webhook_error', 'context_json' => $error]);
        }
    }

    private function templateStatus(array $v): void
    {
        $template = WhatsAppTemplate::where('meta_template_id', (string) ($v['message_template_id'] ?? ''))->first();
        if ($template && ! empty($v['event'])) {
            $template->forceFill([
                'status' => strtoupper($v['event']),
                'rejected_reason' => ($v['reason'] ?? 'NONE') === 'NONE' ? null : ($v['reason'] ?? null),
                'last_synced_at' => now(),
            ])->save();
        }
    }

    private function templateQuality(array $v): void
    {
        WhatsAppTemplate::where('meta_template_id', (string) ($v['message_template_id'] ?? ''))
            ->update(['quality_status' => $v['new_quality_score'] ?? null, 'updated_at' => now()]);
    }

    private function templateCategory(array $v): void
    {
        if (! empty($v['new_category'])) {
            WhatsAppTemplate::where('meta_template_id', (string) ($v['message_template_id'] ?? ''))
                ->update(['category' => strtoupper($v['new_category']), 'updated_at' => now()]);
        }
    }

    /** Account-level changes: re-read the authoritative values from the API instead of trusting each payload shape. */
    private function refreshAccounts(string $wabaId, string $field, array $value): void
    {
        SystemLog::create(['level' => 'info', 'event' => 'whatsapp.'.$field, 'context_json' => $value]);
        $query = WhatsAppAccount::query();
        if ($field !== 'business_capability_update' && $wabaId !== '') {
            $query->where('waba_id', $wabaId); // portfolio-wide changes refresh every account
        }
        $query->pluck('id')->each(fn ($id) => RefreshWhatsAppAccountJob::dispatch($id));
    }
}
