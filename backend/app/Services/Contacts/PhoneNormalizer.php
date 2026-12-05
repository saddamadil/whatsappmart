<?php

namespace App\Services\Contacts;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Turns any human-written phone number into E.164 (+14155550123) using Google's libphonenumber.
 * Numbers without a country code are read in the given region.
 */
class PhoneNormalizer
{
    private PhoneNumberUtil $util;

    public function __construct()
    {
        $this->util = PhoneNumberUtil::getInstance();
    }

    /**
     * @return array{ok: true, e164: string, country: ?string}|array{ok: false, reason: string}
     */
    public function normalize(?string $raw, ?string $region = null): array
    {
        $input = trim((string) $raw);
        if ($input === '') {
            return ['ok' => false, 'reason' => 'missing_phone'];
        }

        // Spreadsheet artefacts: "4.15555E+10", a leading apostrophe, "00" international prefix.
        $input = ltrim($input, "'");
        if (preg_match('/^\d+(\.\d+)?E\+\d+$/i', $input)) {
            return ['ok' => false, 'reason' => 'scientific_notation'];
        }
        if (str_starts_with($input, '00')) {
            $input = '+'.substr($input, 2);
        }

        $region = $region ? strtoupper($region) : config('contacts.default_region');

        try {
            $number = $this->util->parse($input, $region);
        } catch (NumberParseException) {
            return ['ok' => false, 'reason' => 'unreadable'];
        }

        if (! $this->util->isValidNumber($number)) {
            return ['ok' => false, 'reason' => 'invalid_number'];
        }

        $type = $this->util->getNumberType($number);
        if (in_array($type, [PhoneNumberType::FIXED_LINE, PhoneNumberType::TOLL_FREE, PhoneNumberType::PREMIUM_RATE, PhoneNumberType::SHARED_COST], true)) {
            // Landlines cannot have WhatsApp in practice; FIXED_LINE_OR_MOBILE (e.g. US) is accepted.
            return ['ok' => false, 'reason' => 'not_mobile'];
        }

        return [
            'ok' => true,
            'e164' => $this->util->format($number, PhoneNumberFormat::E164),
            'country' => $this->util->getRegionCodeForNumber($number),
        ];
    }

    public static function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'missing_phone' => 'No phone number',
            'scientific_notation' => 'Number was converted to scientific notation by the spreadsheet (format the column as text)',
            'unreadable' => 'Not a phone number',
            'invalid_number' => 'Not a valid number for its country',
            'not_mobile' => 'Landline or service number (no WhatsApp)',
            default => $reason,
        };
    }
}
