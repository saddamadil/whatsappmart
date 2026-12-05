<?php

namespace Tests\Feature\Reporting;

use App\Models\Conversation;
use App\Services\WhatsApp\InboundProcessor;
use App\Services\WhatsApp\StatusProcessor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Campaigns\CampaignTestCase;

class InboxTest extends CampaignTestCase
{
    private function inbound(string $from, string $text, ?int $at = null, string $id = ''): Conversation
    {
        app(InboundProcessor::class)->handle($this->account, [
            'from' => $from, 'id' => $id ?: 'wamid.IN'.uniqid(), 'timestamp' => (string) ($at ?? now()->timestamp),
            'type' => 'text', 'text' => ['body' => $text],
        ], [['wa_id' => $from, 'profile' => ['name' => 'Sara']]]);

        return Conversation::latest('id')->firstOrFail();
    }

    public function test_list_thread_and_read_state(): void
    {
        // A campaign message first, then the customer's reply.
        $g = $this->group('G', $this->contacts(1, ['name' => 'Sara Bennani'], '+21266'));
        [$id] = $this->readyCampaign(['group_ids' => [$g]], 'spring_offer', $this->springMapping(), ['link' => 'https://cdn.example.com/s.jpg']);
        $this->launch($id, 1)->assertStatus(202);
        $phone = ltrim(DB::table('contacts')->where('id', DB::table('contact_group_members')->where('group_id', $g)->value('contact_id'))->value('phone_e164'), '+');

        $conv = $this->inbound($phone, 'Is the offer valid in Rabat?');
        $this->getJson('/api/v1/conversations')->assertOk()
            ->assertJsonPath('data.0.id', $conv->id)->assertJsonPath('data.0.unread_count', 1)
            ->assertJsonPath('data.0.window_open', true)->assertJsonPath('data.0.last_message', 'Is the offer valid in Rabat?')
            ->assertJsonPath('meta.counts.unread', 1);

        $thread = $this->getJson("/api/v1/conversations/{$conv->id}")->assertOk()->json('data');
        $this->assertCount(2, $thread['messages']);
        $this->assertSame('campaign', $thread['messages'][0]['kind']);
        $this->assertStringContainsString('Hi Sara, our spring collection', $thread['messages'][0]['content']);
        $this->assertSame('Test campaign', $thread['messages'][0]['media']['campaign']);
        $this->assertSame('inbound', $thread['messages'][1]['direction']);
        $this->assertTrue($thread['window_open']);
        $this->assertSame(0, $conv->fresh()->unread_count);

        $this->patchJson("/api/v1/conversations/{$conv->id}", ['status' => 'closed'])->assertOk();
        $this->getJson('/api/v1/conversations')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/conversations?status=closed')->assertJsonCount(1, 'data');
        $this->inbound($phone, 'Hello again');
        $this->assertSame('open', $conv->fresh()->status); // a new message reopens it
    }

    public function test_text_reply_inside_window_and_ticks_follow_webhooks(): void
    {
        $conv = $this->inbound('212612345678', 'Do you deliver?');
        $this->postJson("/api/v1/conversations/{$conv->id}/reply", ['text' => "Yes,\nwe deliver across Morocco."])->assertCreated();

        $sent = end($this->sent);
        $this->assertSame('text', $sent['type']);
        $this->assertSame("Yes,\nwe deliver across Morocco.", $sent['text']['body']);
        $row = DB::table('conversation_messages')->where('direction', 'outbound')->first();
        $this->assertSame('accepted', $row->status);
        $this->assertNotNull($row->sent_by);
        $this->assertSame(1, DB::table('messages')->where('purpose', 'inbox')->where('direction', 'outbound')->count());

        app(StatusProcessor::class)->apply(['id' => $row->whatsapp_message_id, 'status' => 'read', 'timestamp' => now()->timestamp]);
        $this->assertSame('read', DB::table('conversation_messages')->where('id', $row->id)->value('status'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'inbox.replied']);
    }

    public function test_window_rules_and_opt_outs(): void
    {
        $conv = $this->inbound('212612345679', 'Hi', now()->subHours(30)->timestamp);
        $this->postJson("/api/v1/conversations/{$conv->id}/reply", ['text' => 'Hello'])
            ->assertStatus(422)->assertJsonPath('errors.text.0', 'More than 24 hours have passed since this customer last wrote. Send an approved template instead.');
        $this->assertCount(0, $this->sent);

        // Outside the window a template works.
        $tpl = $this->template('order_update');
        $this->postJson("/api/v1/conversations/{$conv->id}/reply", ['template_id' => $tpl->id, 'values' => ['body' => ['customer_name' => 'Sara', 'order_id' => 'A-1']]])
            ->assertCreated();
        $this->assertSame('template', end($this->sent)['type']);
        $this->assertStringContainsString('Sara', DB::table('conversation_messages')->where('message_type', 'template')->value('content'));

        // Missing template values are caught before Meta.
        $before = count($this->sent);
        $this->postJson("/api/v1/conversations/{$conv->id}/reply", ['template_id' => $tpl->id, 'values' => []])->assertStatus(422)->assertJsonValidationErrors('values');
        $this->assertCount($before, $this->sent);

        // STOP: templates refused, but a text inside the fresh window is still allowed.
        $this->inbound('212612345679', 'STOP');
        $this->postJson("/api/v1/conversations/{$conv->id}/reply", ['template_id' => $tpl->id, 'values' => ['body' => ['customer_name' => 'S', 'order_id' => '1']]])
            ->assertStatus(422)->assertJsonValidationErrors('template_id');
        $this->postJson("/api/v1/conversations/{$conv->id}/reply", ['text' => 'You are unsubscribed.'])->assertCreated();
    }

    public function test_meta_errors_are_explained(): void
    {
        $conv = $this->inbound('212612345670', 'Hi');
        $this->fakeSend(fn () => Http::response(['error' => ['message' => 'Re-engagement message', 'code' => 131047]], 400));
        $this->postJson("/api/v1/conversations/{$conv->id}/reply", ['text' => 'Hello'])
            ->assertStatus(422)->assertJsonPath('errors.text.0', fn ($m) => str_contains($m, 'only a template can be sent'));
        $this->assertSame(0, DB::table('conversation_messages')->where('direction', 'outbound')->count());
    }
}
