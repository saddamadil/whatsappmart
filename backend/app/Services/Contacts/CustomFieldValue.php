<?php

namespace App\Services\Contacts;

use App\Models\CustomField;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Validates and normalizes a custom field value by its type; returns null for empty. */
final class CustomFieldValue
{
    public static function clean(CustomField $field, mixed $value, bool $throw = true): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        $value = is_string($value) ? trim($value) : $value;

        $result = match ($field->field_type) {
            'number' => is_numeric($value) ? (string) (0 + $value) : false,
            'boolean' => match (strtolower((string) $value)) {
                '1', 'true', 'yes', 'y' => '1',
                '0', 'false', 'no', 'n' => '0',
                default => false,
            },
            'date' => self::date((string) $value),
            'select' => in_array((string) $value, $field->options_json ?? [], true) ? (string) $value : false,
            default => mb_substr((string) $value, 0, 2000),
        };

        if ($result === false) {
            if (! $throw) {
                return null;
            }
            throw ValidationException::withMessages(["custom_fields.{$field->field_key}" => "\"{$value}\" is not a valid {$field->field_type} for {$field->field_label}."]);
        }

        return $result;
    }

    private static function date(string $value): string|false
    {
        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return false;
        }
    }
}
