<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

/** Writes who-did-what records. Secrets are stripped from metadata before storage. */
class AuditLogger
{
    private const SECRET_KEYS = ['password', 'password_confirmation', 'access_token', 'token', 'app_secret', 'secret', 'api_key'];

    public function log(string $action, Model|string|null $entity = null, ?int $entityId = null, array $metadata = []): AuditLog
    {
        if ($entity instanceof Model) {
            $entityId = $entity->getKey();
            $entity = class_basename($entity);
        }

        $request = app()->bound('request') ? request() : null;

        return AuditLog::create([
            'user_id' => auth()->id(),
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
            'metadata' => self::scrub($metadata) ?: null,
            'ip_address' => $request?->ip(),
        ]);
    }

    public static function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::scrub($value);
            } elseif (in_array(strtolower((string) $key), self::SECRET_KEYS, true)) {
                $data[$key] = '[redacted]';
            }
        }

        return $data;
    }
}
