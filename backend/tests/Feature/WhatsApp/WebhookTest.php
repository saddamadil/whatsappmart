<?php

namespace Tests\Feature\WhatsApp;

use App\Jobs\ProcessWebhookJob;
use App\Jobs\RefreshWhatsAppAccountJob;
use App\Jobs\UpdateMessageStatusJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\StatusProcessor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

class WebhookTest extends WhatsAppTestCase
{
    /** Real-looking epoch base for status timestamps. */
    private const T0 = 1_700_000_000;

    private WhatsAppAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->account = $this->connectedAccount();
    }

    private function hook(array $payload, ?string $signature = null): TestResponse
    {
        $raw = json_encode($payload);
        $sig = $signature ?? 'sha256='.hash_hmac('sha256', $raw, 'test-app-secret');

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig], $raw);
    }

    private function envelope(array $value, string $field = 'messages'): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '111111', 'changes' => [['field' => $field, 'value' => $value]]]]];
    }

    private function statuses(array ...$statuses): array
    {
        return $this->envelope(['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '222222', 'display_phone_number' => '14155550100'], 'statuses' => $statuses]);
    }

    private function st(string $id, string $status, int $ts, array $extra = []): array
    {
        return ['id' => $id, 'status' => $status, 'timestamp' => (string) (self::T0 + $ts), 'recipient_id' => '212612345678'] + $extra;
    }

    private function inbound(array $message, string $name = 'Amina'): array
    {
        return $this->envelope(['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '222222'],
            'contacts' => [['profile' => ['name' => $name], 'wa_id' => $message['from']]], 'messages' => [$message]]);
    }

    private function outbound(string $wamid, ?int $campaignId = null): Message
    {
        $contact = Contact::firstOrCreate(['phone_e164' => '+212612345678']);

        return Message::create(['contact_id' => $contact->id, 'whatsapp_account_id' => $this->account->id, 'campaign_id' => $campaignId,
            'whatsapp_message_id' => $wamid, 'message_type' => 'template', 'direction' => 'outbound', 'status' => 'accepted']);
    }

    // ---------------------------------------------------------------- handshake & security

    public function test_verification_handshake(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=test-verify-token&hub.challenge=8675309')
            ->assertOk()->assertSee('8675309', false);
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')->assertForbidden();
    }

    public function test_rejects_bad_or_missing_signatures_and_stores_nothing(): void
    {
        $this->hook($this->statuses(), 'sha256='.str_repeat('0', 64))->assertStatus(401);
        $this->hook($this->statuses(), '')->assertStatus(401);
        $this->assertSame(0, WebhookEvent::count());
        $this->assertDatabaseHas('system_logs', ['event' => 'whatsapp.webhook_bad_signature']);
    }

    public function test_signature_is_checked_against_the_exact_raw_body(): void
    {
        $raw = json_encode($this->statuses());
        $sig = 'sha256='.hash_hmac('sha256', $raw, 'test-app-secret');
        // Same JSON, different whitespace: the signature no longer matches.
        $this->call('POST', '/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig], $raw.' ')->assertStatus(401);
    }

    public function test_duplicate_deliveries_are_stored_once(): void
    {
        $payload = $this->statuses($this->st('wamid.X', 'sent', 1000));
        $this->hook($payload)->assertOk()->assertSee('EVENT_RECEIVED');
        $this->hook($payload)->assertOk();
        $this->assertSame(1, WebhookEvent::count());
    }

    public function test_events_are_processed_on_the_webhooks_queue(): void
    {
        Queue::fake();
        $this->hook($this->statuses($this->st('wamid.X', 'sent', 1000)))->assertOk();
        Queue::assertPushedOn('webhooks', ProcessWebhookJob::class);
        $this->assertSame('pending', WebhookEvent::value('processing_status'));
    }

    // ---------------------------------------------------------------- statuses

    public function test_statuses_out_of_order_never_move_backwards(): void
    {
        $m = $this->outbound('wamid.A');
        $this->hook($this->statuses($this->st('wamid.A', 'read', 1300)));
        $this->hook($this->statuses($this->st('wamid.A', 'delivered', 1200)));
        $this->hook($this->statuses($this->st('wamid.A', 'sent', 1100, ['pricing' => ['billable' => true, 'category' => 'marketing', 'pricing_model' => 'PMP']])));
        $this->hook($this->statuses($this->st('wamid.A', 'failed', 1400, ['errors' => [['code' => 131049, 'title' => 'x']]])));

        $m->refresh();
        $this->assertSame('read', $m->status);
        $this->assertNotNull($m->sent_at);
        $this->assertSame(self::T0 + 1200, $m->delivered_at->timestamp, 'the earliest reported delivery time is kept');
        $this->assertSame(self::T0 + 1300, $m->read_at->timestamp);
        $this->assertNull($m->failed_at);
        $this->assertSame('marketing', $m->pricing_category);
        $this->assertSame(4, DB::table('message_events')->where('message_id', $m->id)->count());
    }

    public function test_read_without_delivered_still_counts_as_delivered(): void
    {
        $m = $this->outbound('wamid.B');
        $this->hook($this->statuses($this->st('wamid.B', 'read', 1500)));
        $this->assertSame(self::T0 + 1500, $m->fresh()->delivered_at->timestamp);
    }

    public function test_failure_before_delivery_records_the_reason(): void
    {
        $m = $this->outbound('wamid.C');
        $this->hook($this->statuses($this->st('wamid.C', 'failed', 1000, ['errors' => [['code' => 131026, 'title' => 'Message undeliverable', 'error_data' => ['details' => 'Receiver is incapable of receiving this message']]]])));

        $m->refresh();
        $this->assertSame('failed', $m->status);
        $this->assertSame('131026', $m->error_code);
        $this->assertSame('Message undeliverable. Receiver is incapable of receiving this message', $m->error_message);
    }

    public function test_campaign_counters_and_recipient_follow_transitions_exactly_once(): void
    {
        $campaignId = DB::table('campaigns')->insertGetId(['name' => 'Spring', 'status' => 'SENDING', 'created_at' => now(), 'updated_at' => now()]);
        $m = $this->outbound('wamid.D', $campaignId);
        DB::table('campaign_recipients')->insert(['campaign_id' => $campaignId, 'contact_id' => $m->contact_id, 'phone_e164' => '+212612345678', 'status' => 'submitted', 'message_id' => $m->id, 'created_at' => now(), 'updated_at' => now()]);

        $p = $this->statuses($this->st('wamid.D', 'delivered', 1000));
        $this->hook($p);
        $this->hook($this->statuses($this->st('wamid.D', 'delivered', 1000), $this->st('wamid.D', 'read', 1100)));
        $this->hook($this->statuses($this->st('wamid.D', 'read', 1100)));

        $c = DB::table('campaigns')->find($campaignId);
        $this->assertSame(1, $c->delivered_count);
        $this->assertSame(1, $c->read_count);
        $this->assertSame('read', DB::table('campaign_recipients')->value('status'));
    }

    public function test_status_for_a_message_not_saved_yet_is_retried(): void
    {
        Queue::fake([UpdateMessageStatusJob::class]);
        $this->hook($this->statuses($this->st('wamid.LATE', 'sent', 1000)));
        Queue::assertPushed(UpdateMessageStatusJob::class, fn ($job) => $job->status['id'] === 'wamid.LATE');

        $this->outbound('wamid.LATE');
        (new UpdateMessageStatusJob($this->st('wamid.LATE', 'sent', 1000)))->handle(app(StatusProcessor::class));
        $this->assertSame('sent', Message::where('whatsapp_message_id', 'wamid.LATE')->value('status'));
    }

    // ---------------------------------------------------------------- inbound

    public function test_inbound_message_creates_contact_conversation_and_opens_the_service_window(): void
    {
        $this->hook($this->inbound(['from' => '212698765432', 'id' => 'wamid.IN1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hi, price?']]));

        $contact = Contact::where('phone_e164', '+212698765432')->firstOrFail();
        $this->assertSame('Amina', $contact->name);
        $this->assertSame('MA', $contact->country);
        $this->assertSame('whatsapp_inbound', $contact->source);
        $this->assertSame('unknown', $contact->consent_status->value, 'writing to the business is not marketing consent');
        $conv = DB::table('conversations')->where('contact_id', $contact->id)->first();
        $this->assertSame(1, $conv->unread_count);
        $this->assertTrue(Conversation::find($conv->id)->isServiceWindowOpen());
        $this->assertDatabaseHas('conversation_messages', ['whatsapp_message_id' => 'wamid.IN1', 'content' => 'Hi, price?', 'direction' => 'inbound']);

        $this->hook($this->inbound(['from' => '212698765432', 'id' => 'wamid.IN1', 'timestamp' => '1', 'type' => 'text', 'text' => ['body' => 'Hi, price?']]), null);
        $this->assertSame(1, DB::table('conversation_messages')->count(), 'redelivered message is ignored');
    }

    public function test_media_and_interactive_messages_are_stored(): void
    {
        $this->hook($this->inbound(['from' => '212698765432', 'id' => 'wamid.IMG', 'timestamp' => '1700000000', 'type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'this one']]));
        $this->hook($this->inbound(['from' => '212698765432', 'id' => 'wamid.BTN', 'timestamp' => '1700000001', 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'yes', 'title' => 'Yes please']]]));

        $this->assertSame(['id' => 'MEDIA1', 'mime_type' => 'image/jpeg'], json_decode(DB::table('conversation_messages')->where('whatsapp_message_id', 'wamid.IMG')->value('media_json'), true));
        $this->assertSame('Yes please', DB::table('conversation_messages')->where('whatsapp_message_id', 'wamid.BTN')->value('content'));
    }

    public function test_stop_keyword_opts_out_and_suppresses(): void
    {
        $contact = Contact::create(['phone_e164' => '+212698765432']);
        $contact->forceFill(['consent_status' => 'opted_in'])->save();

        $this->hook($this->inbound(['from' => '212698765432', 'id' => 'wamid.STOP', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => ' stop! ']]));

        $this->assertSame('opted_out', $contact->fresh()->consent_status->value);
        $this->assertDatabaseHas('suppression_list', ['phone_e164' => '+212698765432', 'reason' => 'opt_out', 'source' => 'whatsapp_keyword']);
        $this->assertDatabaseHas('contact_consents', ['contact_id' => $contact->id, 'consent_status' => 'opted_out', 'evidence_reference' => 'wamid.STOP']);
    }

    public function test_stop_promotions_button_opts_out_and_counts_against_the_campaign(): void
    {
        $campaignId = DB::table('campaigns')->insertGetId(['name' => 'Spring', 'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now()]);
        $m = $this->outbound('wamid.CAMP', $campaignId);
        DB::table('campaign_recipients')->insert(['campaign_id' => $campaignId, 'contact_id' => $m->contact_id, 'phone_e164' => '+212612345678', 'status' => 'read', 'message_id' => $m->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->hook($this->inbound(['from' => '212612345678', 'id' => 'wamid.BTN2', 'timestamp' => (string) now()->timestamp, 'type' => 'button', 'button' => ['text' => 'Stop promotions', 'payload' => 'Stop promotions']]));

        $c = DB::table('campaigns')->find($campaignId);
        $this->assertSame(1, $c->opt_out_count);
        $this->assertSame(0, $c->reply_count, 'an opt-out is counted as an opt-out, not as a reply');
        $this->assertNull(DB::table('campaign_recipients')->value('replied_at'));
        $this->assertDatabaseHas('suppression_list', ['phone_e164' => '+212612345678']);
    }

    public function test_ordinary_words_containing_stop_do_not_opt_out(): void
    {
        $this->hook($this->inbound(['from' => '212698765432', 'id' => 'wamid.N', 'timestamp' => '1', 'type' => 'text', 'text' => ['body' => 'Which bus stop is near your shop?']]));
        $this->assertDatabaseCount('suppression_list', 0);
    }

    // ---------------------------------------------------------------- account & template events

    public function test_template_status_webhook_updates_the_template(): void
    {
        $t = WhatsAppTemplate::create(['whatsapp_account_id' => $this->account->id, 'meta_template_id' => '555', 'name' => 'promo', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'PENDING', 'components_json' => []]);
        $this->hook($this->envelope(['event' => 'REJECTED', 'message_template_id' => 555, 'message_template_name' => 'promo', 'message_template_language' => 'en', 'reason' => 'INVALID_FORMAT'], 'message_template_status_update'));

        $this->assertSame('REJECTED', $t->fresh()->status);
        $this->assertSame('INVALID_FORMAT', $t->fresh()->rejected_reason);
    }

    public function test_quality_and_limit_changes_trigger_a_live_refresh(): void
    {
        Queue::fake([RefreshWhatsAppAccountJob::class]);
        $this->hook($this->envelope(['display_phone_number' => '14155550100', 'event' => 'DOWNGRADE'], 'phone_number_quality_update'));
        Queue::assertPushed(RefreshWhatsAppAccountJob::class, fn ($j) => $j->accountId === $this->account->id);
    }

    public function test_events_for_unknown_numbers_are_logged_not_processed(): void
    {
        $payload = $this->envelope(['metadata' => ['phone_number_id' => '999'], 'statuses' => [$this->st('wamid.Z', 'sent', 1)]]);
        $this->hook($payload)->assertOk();
        $this->assertDatabaseHas('system_logs', ['event' => 'whatsapp.webhook_unknown_number']);
    }

    public function test_burst_of_500_webhooks_is_stored_and_processed(): void
    {
        foreach (range(1, 500) as $i) {
            $this->outbound("wamid.BURST$i");
        }
        $start = microtime(true);
        foreach (range(1, 500) as $i) {
            $this->hook($this->statuses($this->st("wamid.BURST$i", 'delivered', 2000 + $i)))->assertOk();
        }
        $seconds = microtime(true) - $start;

        $this->assertSame(500, WebhookEvent::where('processing_status', 'processed')->count());
        $this->assertSame(500, Message::where('status', 'delivered')->count());
        fwrite(STDERR, sprintf("\n  [burst] 500 signed webhooks stored+processed in %.2fs (sync queue)\n", $seconds));
    }
}
