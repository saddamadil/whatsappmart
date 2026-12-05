<?php

namespace Tests\Unit;

use App\Services\WhatsApp\MessagingLimit;
use PHPUnit\Framework\TestCase;

class MessagingLimitTest extends TestCase
{
    public function test_normalizes_tier_strings_and_webhook_values(): void
    {
        $this->assertSame('250', MessagingLimit::normalize('TIER_250'));
        $this->assertSame('2000', MessagingLimit::normalize('TIER_2K'));
        $this->assertSame('10000', MessagingLimit::normalize('tier_10k'));
        $this->assertSame('100000', MessagingLimit::normalize('TIER_100K'));
        $this->assertSame('UNLIMITED', MessagingLimit::normalize('TIER_UNLIMITED'));
        $this->assertSame('10000', MessagingLimit::normalize('10000'));
        $this->assertSame('UNLIMITED', MessagingLimit::normalize('UNLIMITED'));
        $this->assertNull(MessagingLimit::normalize('something new'));
        $this->assertNull(MessagingLimit::normalize(null));
    }

    public function test_throughput_caps(): void
    {
        $this->assertSame(80, MessagingLimit::throughputCap('STANDARD', false));
        $this->assertSame(1000, MessagingLimit::throughputCap('HIGH', false));
        $this->assertSame(20, MessagingLimit::throughputCap('HIGH', true), 'coexistence numbers are fixed at 20 mps');
        $this->assertSame(80, MessagingLimit::throughputCap(null, false));
    }
}
