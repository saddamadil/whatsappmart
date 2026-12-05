<?php

namespace App\Services\WhatsApp;

/**
 * Normalizes Meta's messaging-limit values. The phone number field
 * whatsapp_business_manager_messaging_limit returns tier strings such as "TIER_250"; webhooks report
 * the portfolio limit as 2000 / 10000 / 100000 / UNLIMITED. Both map to the same stored value.
 */
final class MessagingLimit
{
    /** Returns "250", "2000", "10000", "100000", "UNLIMITED" or null when unreadable. */
    public static function normalize(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $v = strtoupper(trim((string) $value));
        $v = preg_replace('/^TIER_/', '', $v);
        if (str_contains($v, 'UNLIMITED')) {
            return 'UNLIMITED';
        }
        if (preg_match('/^(\d+(?:\.\d+)?)(K)?$/', $v, $m)) {
            return (string) (int) round((float) $m[1] * (isset($m[2]) ? 1000 : 1));
        }

        return null;
    }

    /** Messages per second Meta allows for this number. */
    public static function throughputCap(?string $level, bool $coexistence): int
    {
        if ($coexistence) {
            return 20; // fixed for numbers shared with the WhatsApp Business app
        }

        return strtoupper((string) $level) === 'HIGH' ? 1000 : 80;
    }
}
