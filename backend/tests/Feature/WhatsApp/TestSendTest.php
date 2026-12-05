<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Message;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class TestSendTest extends WhatsAppTestCase
{
    private function syncedTemplate(string $name): WhatsAppTemplate
    {
        $account = $this->connectedAccount();
        app(WhatsAppService::class)->syncTemplates($account);

        return WhatsAppTemplate::where('name', $name)->firstOrFail();
    }

    public function test_sends_a_valid_template_and_records_it(): void
    {
        $this->fakeGraph();
        $t = $this->syncedTemplate('order_update');

        $this->postJson('/api/v1/settings/whatsapp/test', [
            'whatsapp_account_id' => $t->whatsapp_account_id, 'template_id' => $t->id, 'to' => '0612345678', 'region' => 'MA',
            'values' => ['body' => ['customer_name' => 'Sara', 'order_id' => 'A-1']],
        ])->assertCreated()->assertJsonPath('data.whatsapp_message_id', 'wamid.TEST1')->assertJsonPath('data.transport', 'live');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://graph.facebook.com/v27.0/222222/messages'
            && $r['to'] === '212612345678' && $r['type'] === 'template'
            && $r['template']['name'] === 'order_update' && $r['template']['language']['code'] === 'en'
            && $r['template']['components'][0]['parameters'][1] === ['type' => 'text', 'text' => 'A-1', 'parameter_name' => 'order_id']);

        $this->assertDatabaseHas('messages', ['whatsapp_message_id' => 'wamid.TEST1', 'purpose' => 'test', 'status' => 'accepted', 'template_id' => $t->id]);
    }

    public function test_missing_variables_are_caught_before_calling_meta(): void
    {
        $this->fakeGraph();
        $t = $this->syncedTemplate('spring_offer');

        $this->postJson('/api/v1/settings/whatsapp/test', ['whatsapp_account_id' => $t->whatsapp_account_id, 'template_id' => $t->id, 'to' => '+212612345678'])
            ->assertStatus(422)->assertJsonValidationErrors('values');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/messages'));
    }

    public function test_meta_errors_are_explained(): void
    {
        $this->fakeGraph(['send_response' => Http::response(['error' => ['message' => '(#131026) Message undeliverable', 'code' => 131026]], 400)]);
        $t = $this->syncedTemplate('hello_world');

        $msg = $this->postJson('/api/v1/settings/whatsapp/test', ['whatsapp_account_id' => $t->whatsapp_account_id, 'template_id' => $t->id, 'to' => '+212612345678'])
            ->assertStatus(422)->json('errors.to.0');
        $this->assertStringContainsString('cannot receive this message', $msg);
        $this->assertSame(0, Message::count());
    }

    public function test_mock_mode_never_calls_meta_and_is_left_out_of_reports(): void
    {
        config(['whatsapp.http_fake' => true]);
        $this->postJson('/api/v1/settings/whatsapp/connect', ['waba_id' => '111111', 'phone_number_id' => '222222', 'access_token' => self::TOKEN])->assertCreated();
        $t = WhatsAppTemplate::where('name', 'hello_world')->firstOrFail();

        $this->postJson('/api/v1/settings/whatsapp/test', ['whatsapp_account_id' => $t->whatsapp_account_id, 'template_id' => $t->id, 'to' => '+212612345678'])
            ->assertCreated()->assertJsonPath('data.transport', 'mock');

        Http::assertNothingSent();
        $this->getJson('/api/v1/dashboard/stats')->assertJsonPath('data.messages_submitted', 0)->assertJsonPath('data.messaging_capacity.0.used_24h', 0);
        $this->getJson('/api/v1/settings/whatsapp')->assertJsonPath('data.mode', 'mock');
    }
}
