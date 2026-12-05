<?php

namespace Tests\Feature\WhatsApp;

use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\MockGraph;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

class ConnectionTest extends WhatsAppTestCase
{
    private function connect(array $body = []): TestResponse
    {
        return $this->postJson('/api/v1/settings/whatsapp/connect', array_merge(['waba_id' => '111111', 'phone_number_id' => '222222', 'access_token' => self::TOKEN], $body));
    }

    public function test_connects_after_validating_everything_with_meta(): void
    {
        $this->fakeGraph();

        $res = $this->connect()->assertCreated()
            ->assertJsonPath('data.display_phone', '+1 415-555-0100')
            ->assertJsonPath('data.messaging_limit', '2000')
            ->assertJsonPath('data.quality_rating', 'GREEN')
            ->assertJsonPath('data.health_status', 'available')
            ->assertJsonPath('data.throughput_cap', 80)
            ->assertJsonPath('data.throughput_mps', 20)
            ->assertJsonPath('data.token.never_expires', true)
            ->assertJsonPath('data.templates.approved', 3);

        $this->assertStringNotContainsString(self::TOKEN, $res->getContent());
        $this->assertNotSame(self::TOKEN, DB::table('whatsapp_credentials')->value('encrypted_access_token'));
        $this->assertSame(4, WhatsAppTemplate::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'whatsapp.connected']);
        $this->assertStringNotContainsString(self::TOKEN, DB::table('audit_logs')->get()->toJson());

        Http::assertSent(fn (Request $r) => $r->url() === 'https://graph.facebook.com/v27.0/111111/subscribed_apps' && $r->method() === 'POST'
            && $r->header('Authorization')[0] === 'Bearer '.self::TOKEN);
        // The token only travels in the Authorization header, except as Meta's own debug_token input.
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), self::TOKEN) && ! str_contains($r->url(), '/debug_token'));
    }

    public function test_settings_never_return_the_token(): void
    {
        $this->fakeGraph();
        $this->connect();

        $body = $this->getJsonOk('/api/v1/settings/whatsapp');
        $this->assertStringNotContainsString(self::TOKEN, $body);
        $this->assertStringContainsString('"webhook_url":"http:\/\/localhost\/webhooks\/whatsapp"', $body);
        $this->assertStringContainsString('"mode":"live"', $body);
    }

    private function getJsonOk(string $url): string
    {
        return $this->getJson($url)->assertOk()->getContent();
    }

    public function test_rejects_a_number_outside_the_waba(): void
    {
        $this->fakeGraph(['phone_in_waba' => '999']);
        $this->connect()->assertStatus(422)->assertJsonValidationErrors('phone_number_id');
        $this->assertSame(0, WhatsAppAccount::count());
    }

    public function test_rejects_tokens_without_whatsapp_permissions(): void
    {
        $this->fakeGraph(['debug' => ['is_valid' => true, 'expires_at' => 0, 'scopes' => ['business_management']]]);
        $this->connect()->assertStatus(422)->assertJsonPath('errors.access_token.0', 'The token is missing these permissions: whatsapp_business_messaging, whatsapp_business_management.');
    }

    public function test_explains_an_invalid_token(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.', 'type' => 'OAuthException', 'code' => 190]], 400)]);
        $msg = $this->connect()->assertStatus(422)->json('errors.access_token.0');
        $this->assertStringContainsString('invalid or expired', $msg);
    }

    public function test_refuses_to_connect_until_server_settings_exist(): void
    {
        config(['whatsapp.app_secret' => null]);
        $this->connect()->assertStatus(409)->assertJsonPath('message', 'Set META_APP_SECRET in the server .env file first, then restart the containers.');
    }

    public function test_detects_coexistence_and_caps_throughput_at_20(): void
    {
        $this->fakeGraph(['phone' => ['id' => '222222', 'display_phone_number' => '+1 415-555-0100', 'quality_rating' => 'GREEN', 'throughput' => ['level' => 'STANDARD'], 'is_on_biz_app' => true, 'whatsapp_business_manager_messaging_limit' => 'TIER_250']]);
        $this->connect()->assertCreated()->assertJsonPath('data.is_coexistence', true)->assertJsonPath('data.throughput_cap', 20)->assertJsonPath('data.messaging_limit', '250');

        $id = WhatsAppAccount::value('id');
        $this->patchJson("/api/v1/settings/whatsapp/$id", ['throughput_mps' => 50])->assertStatus(422)
            ->assertJsonPath('errors.throughput_mps.0', 'Meta allows at most 20 messages per second for this number.');
    }

    public function test_falls_back_when_meta_rejects_newer_phone_fields(): void
    {
        Http::fake([
            'graph.facebook.com/v27.0/debug_token*' => Http::response(['data' => ['is_valid' => true, 'expires_at' => 0, 'scopes' => ['whatsapp_business_messaging', 'whatsapp_business_management']]]),
            'graph.facebook.com/v27.0/111111/phone_numbers*' => Http::response(['data' => [['id' => '222222']]]),
            'graph.facebook.com/v27.0/111111/subscribed_apps' => Http::response(['success' => true]),
            'graph.facebook.com/v27.0/111111/message_templates*' => Http::response(['data' => []]),
            'graph.facebook.com/v27.0/111111?*' => Http::response(['id' => '111111', 'name' => 'Acme']),
            'graph.facebook.com/v27.0/222222?*' => fn (Request $r) => str_contains($r->url(), 'is_on_biz_app')
                ? Http::response(['error' => ['message' => '(#100) Tried accessing nonexisting field (is_on_biz_app)', 'code' => 100]], 400)
                : Http::response(['id' => '222222', 'display_phone_number' => '+1 415-555-0100', 'quality_rating' => 'YELLOW', 'throughput' => ['level' => 'STANDARD']]),
        ]);

        $this->connect()->assertCreated()->assertJsonPath('data.quality_rating', 'YELLOW')->assertJsonPath('data.is_coexistence', false);
    }

    public function test_template_sync_marks_removed_templates_deleted(): void
    {
        $all = MockGraph::templates();
        $this->fakeGraph(['templates_response' => Http::sequence()->push(['data' => $all])->push(['data' => array_slice($all, 0, 2)])]);
        $this->connect();

        $this->postJson('/api/v1/templates/sync')->assertOk()->assertJsonPath('data.0.synced', 2);
        $this->assertSame(2, WhatsAppTemplate::where('status', 'DELETED')->count());
        $this->getJson('/api/v1/templates')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/templates?category=MARKETING')->assertJsonCount(1, 'data')->assertJsonPath('data.0.requirements.header', 'IMAGE');

        $id = WhatsAppTemplate::where('name', 'spring_offer')->value('id');
        $this->getJson("/api/v1/templates/$id")->assertOk()->assertJsonPath('data.requirements.body_variables', ['1', '2']);
    }

    public function test_refresh_records_errors_without_throwing(): void
    {
        $account = $this->connectedAccount();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Session has expired', 'code' => 190]], 401)]);

        $this->postJson("/api/v1/settings/whatsapp/{$account->id}/refresh")->assertOk()
            ->assertJsonPath('data.connection_status', 'error');
        $this->assertStringContainsString('invalid or expired', $account->fresh()->last_error);
    }

    public function test_disconnect_deletes_the_token_but_keeps_history(): void
    {
        $account = $this->connectedAccount();
        $this->deleteJson("/api/v1/settings/whatsapp/{$account->id}")->assertOk()->assertJsonPath('data.connection_status', 'disconnected')->assertJsonPath('data.token', null);
        $this->assertDatabaseCount('whatsapp_credentials', 0);
        $this->assertDatabaseHas('whatsapp_accounts', ['id' => $account->id]);
    }
}
