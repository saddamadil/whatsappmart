<?php

namespace Tests\Unit;

use Laravel\Horizon\ProvisioningPlan;
use Tests\TestCase;

/** Guards the worker split: webhook processing must never share a pool with campaign sending. */
class HorizonPoolsTest extends TestCase
{
    public function test_campaign_and_webhook_pools_are_separate(): void
    {
        $plan = ProvisioningPlan::get('test')->plan;

        $this->assertSame(['campaign-control', 'whatsapp-send', 'imports', 'analytics'], array_keys($plan['campaign']));
        $this->assertSame(['webhooks'], array_keys($plan['webhooks']));
        $this->assertSame([], config('horizon.defaults'));
    }

    public function test_every_spec_queue_has_a_worker(): void
    {
        $queues = collect(ProvisioningPlan::get('test')->plan['local'])->pluck('queue')->flatten()->all();

        foreach (['campaign-control', 'whatsapp-send', 'webhooks', 'message-retry', 'analytics', 'imports'] as $queue) {
            $this->assertContains($queue, $queues, "No worker listens on {$queue}");
        }
    }
}
