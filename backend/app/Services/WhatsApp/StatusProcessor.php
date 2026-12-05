<?php

namespace App\Services\WhatsApp;

use App\Models\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Applies a delivery status from a webhook. Safe for repeats and for out-of-order delivery:
 * a status never moves a message backwards (read > delivered > sent > accepted), "failed" only
 * applies before delivery, every event is logged once, and campaign counters change only on
 * a real transition.
 */
class StatusProcessor
{
    private const RANK = ['pending' => 0, 'accepted' => 1, 'sent' => 2, 'delivered' => 3, 'read' => 4];

    /** @return bool false when the message is not known yet (the caller retries later) */
    public function apply(array $s): bool
    {
        $wamid = (string) ($s['id'] ?? '');
        $new = strtolower((string) ($s['status'] ?? ''));
        if ($wamid === '' || ! in_array($new, ['sent', 'delivered', 'read', 'failed'], true)) {
            return true; // nothing to apply (e.g. "deleted" or "warning")
        }
        $at = isset($s['timestamp']) ? Carbon::createFromTimestamp((int) $s['timestamp']) : now();

        $counters = null;
        $found = DB::transaction(function () use ($wamid, $new, $at, $s, &$counters) {
            $message = Message::where('whatsapp_message_id', $wamid)->lockForUpdate()->first();
            if (! $message) {
                return false;
            }

            DB::table('message_events')->insertOrIgnore([
                'message_id' => $message->id, 'event_type' => $new, 'event_timestamp' => $at,
                'payload_json' => json_encode($s), 'created_at' => now(),
            ]);

            $old = $message->status;
            $changes = [];
            foreach (['sent' => 'sent_at', 'delivered' => 'delivered_at', 'read' => 'read_at'] as $st => $col) {
                // Keep the earliest time reported for each state (events can arrive out of order).
                if ($new === $st && ($message->{$col} === null || $at->lt($message->{$col}))) {
                    $changes[$col] = $at;
                }
            }
            if ($new === 'read' && $message->delivered_at === null) {
                $changes['delivered_at'] = $at; // read implies delivered; Meta may skip the delivered event
            }
            if (isset($s['pricing'])) {
                $changes['pricing_category'] = $s['pricing']['category'] ?? null;
                if (array_key_exists('billable', $s['pricing'])) {
                    $changes['billable'] = (bool) $s['pricing']['billable'];
                }
            }

            $transition = null;
            if ($new === 'failed') {
                if ($old !== 'failed' && (self::RANK[$old] ?? 0) < self::RANK['delivered']) {
                    $transition = 'failed';
                    $changes['failed_at'] = $at;
                    $err = $s['errors'][0] ?? [];
                    $changes['error_code'] = isset($err['code']) ? (string) $err['code'] : null;
                    $changes['error_message'] = mb_substr(trim(($err['title'] ?? '').'. '.($err['error_data']['details'] ?? $err['message'] ?? ''), '. '), 0, 1000) ?: null;
                }
            } elseif ($old !== 'failed' && self::RANK[$new] > (self::RANK[$old] ?? 0)) {
                $transition = $new;
            }
            if ($transition) {
                $changes['status'] = $transition;
            }
            if ($changes) {
                $message->forceFill($changes)->save();
            }

            if ($transition && $message->purpose === 'inbox') {
                // Inbox replies show their ticks in the conversation thread.
                DB::table('conversation_messages')->where('whatsapp_message_id', $wamid)->update([
                    'status' => $transition, 'error_message' => $changes['error_message'] ?? null,
                ]);
            }

            if ($transition && $message->campaign_id) {
                DB::table('campaign_recipients')->where('message_id', $message->id)->update([
                    'status' => $transition === 'sent' ? 'submitted' : $transition,
                    'error_code' => $changes['error_code'] ?? DB::raw('error_code'),
                    'error_message' => $changes['error_message'] ?? DB::raw('error_message'),
                    'updated_at' => now(),
                ]);
                $counters = [$message->campaign_id, $old, $transition];
            }

            return true;
        }, 3);

        // Campaign counters after commit, never inside the transaction: see SendWhatsAppMessageJob::bump().
        if ($counters) {
            $this->campaignCounters(...$counters);
        }

        return $found;
    }

    private function campaignCounters(int $campaignId, string $old, string $new): void
    {
        $inc = [];
        $wasDelivered = in_array($old, ['delivered', 'read'], true);
        if ($new === 'failed') {
            $inc['failed_count'] = 1;
        }
        if (in_array($new, ['delivered', 'read'], true) && ! $wasDelivered) {
            $inc['delivered_count'] = 1;
        }
        if ($new === 'read') {
            $inc['read_count'] = 1;
        }
        if ($inc) {
            DB::table('campaigns')->where('id', $campaignId)->update(
                array_map(fn ($col) => DB::raw("$col + 1"), array_combine(array_keys($inc), array_keys($inc))) + ['updated_at' => now()],
            );
        }
    }
}
