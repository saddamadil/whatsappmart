<?php

namespace Tests\Feature\WhatsApp;

use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCredential;
use App\Services\WhatsApp\MockGraph;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class WhatsAppTestCase extends TestCase
{
    use RefreshDatabase;

    protected const TOKEN = 'EAAG-test-system-user-token-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.http_fake' => false]); // tests use Http::fake responses, never the network
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(), 'web');
        $this->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/whatsapp']);
    }

    /** Graph responses for a healthy number. Override pieces per test. */
    protected function fakeGraph(array $overrides = []): void
    {
        $phone = $overrides['phone'] ?? [
            'id' => '222222', 'display_phone_number' => '+1 415-555-0100', 'verified_name' => 'Acme', 'quality_rating' => 'GREEN',
            'status' => 'CONNECTED', 'name_status' => 'APPROVED', 'platform_type' => 'CLOUD_API', 'throughput' => ['level' => 'STANDARD'],
            'whatsapp_business_manager_messaging_limit' => 'TIER_2K', 'health_status' => ['can_send_message' => 'AVAILABLE', 'entities' => []],
        ];
        Http::fake(array_merge([
            'graph.facebook.com/v27.0/debug_token*' => Http::response(['data' => $overrides['debug'] ?? ['is_valid' => true, 'expires_at' => 0, 'scopes' => ['whatsapp_business_messaging', 'whatsapp_business_management', 'business_management']]]),
            'graph.facebook.com/v27.0/111111/phone_numbers*' => Http::response(['data' => [['id' => $overrides['phone_in_waba'] ?? '222222']]]),
            'graph.facebook.com/v27.0/111111/subscribed_apps' => Http::response(['success' => true]),
            'graph.facebook.com/v27.0/111111/message_templates*' => $overrides['templates_response'] ?? Http::response(['data' => $overrides['templates'] ?? MockGraph::templates()]),
            'graph.facebook.com/v27.0/111111?*' => Http::response(['id' => '111111', 'name' => 'Acme WABA', 'account_review_status' => 'APPROVED']),
            'graph.facebook.com/v27.0/222222?*' => Http::response($phone),
            'graph.facebook.com/v27.0/222222/messages' => $overrides['send_response'] ?? Http::response($overrides['send'] ?? ['messaging_product' => 'whatsapp', 'contacts' => [['input' => '212612345678', 'wa_id' => '212612345678']], 'messages' => [['id' => 'wamid.TEST1']]]),
        ], $overrides['extra'] ?? []));
    }

    protected function connectedAccount(array $attrs = []): WhatsAppAccount
    {
        $a = WhatsAppAccount::create(array_merge([
            'waba_id' => '111111', 'phone_number_id' => '222222', 'display_phone' => '+1 415-555-0100',
            'connection_status' => 'connected', 'messaging_limit' => '2000', 'throughput_level' => 'STANDARD', 'throughput_mps' => 20,
        ], $attrs));
        WhatsAppCredential::create(['whatsapp_account_id' => $a->id, 'encrypted_access_token' => self::TOKEN]);

        return $a->load('credential');
    }
}
