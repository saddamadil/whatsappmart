<?php

namespace Tests\Unit;

use App\Services\Contacts\PhoneNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhoneNormalizerTest extends TestCase
{
    public static function numbers(): array
    {
        return [
            'Morocco local mobile' => ['0612345678', 'MA', '+212612345678', 'MA'],
            'Morocco with spaces and +' => ['+212 6 12 34 56 78', 'US', '+212612345678', 'MA'],
            '00 international prefix' => ['00212612345678', 'US', '+212612345678', 'MA'],
            'US national format' => ['(415) 555-2671', 'US', '+14155552671', 'US'],
            'India mobile' => ['98765 43210', 'IN', '+919876543210', 'IN'],
            'UK mobile' => ['+44 7400 123456', null, '+447400123456', 'GB'],
            'Spreadsheet apostrophe' => ["'+14155552671", 'US', '+14155552671', 'US'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_normalizes_to_e164(string $raw, ?string $region, string $e164, string $country): void
    {
        $result = (new PhoneNormalizer)->normalize($raw, $region);

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame($e164, $result['e164']);
        $this->assertSame($country, $result['country']);
    }

    public static function invalid(): array
    {
        return [
            'empty' => ['', 'missing_phone'],
            'text' => ['call me', 'unreadable'],
            'too short' => ['12345', 'invalid_number'],
            'Excel scientific notation' => ['2.12612E+11', 'scientific_notation'],
            'Moroccan landline' => ['0522123456', 'not_mobile'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_rejects_invalid_numbers(string $raw, string $reason): void
    {
        $result = (new PhoneNormalizer)->normalize($raw, 'MA');

        $this->assertFalse($result['ok']);
        $this->assertSame($reason, $result['reason']);
    }
}
