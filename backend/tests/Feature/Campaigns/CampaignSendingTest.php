<?php

namespace Tests\Feature\Campaigns;

use App\Enums\CampaignStatus;
use App\Jobs\CreateRecipientBatchJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Campaign;
use App\Services\Campaigns\CampaignService;
use App\Services\Campaigns\Personalizer;
use App\Services\Campaigns\SendLimiter;
use App\Services\WhatsApp\StatusProcessor;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class CampaignSendingTest extends CampaignTestCase
{
    public function test_launch_sends_personalized_messages_and_completes(): void
    {
        config(['campaigns.batch_size' => 2]); // several batches
        $sara = $this->contacts(1, ['name' => 'Sara Bennani'])[0];
        $anon = $this->contacts(1, ['name' => null])[0];
        $others = $this->contacts(3);
        $us = $this->contacts(2, ['country' => 'US'], '+1212');
        $g = $this->group('Spring', array_merge([$sara, $anon], $others, $us));

        [$id, $review] = $this->readyCampaign(['group_ids' => [$g]], 'spring_offer', $this->springMapping(), ['link' => 'https://cdn.example.com/spring.jpg']);
        $this->assertSame(5, $review['counts']['eligible']);

        $this->launch($id, 5)->assertStatus(202); // sync queue: runs the whole pipeline

        $c = Campaign::find($id);
        $this->assertSame(CampaignStatus::Completed, $c->status);
        $this->assertSame(5, $c->recipient_count);
        $this->assertSame(5, $c->submitted_count);
        $this->assertSame(2, $c->skipped_count);
        $this->assertFalse($c->is_mock);
        $this->assertCount(5, $this->sent);
        $this->assertSame(3, DB::table('campaign_batches')->where('campaign_id', $id)->count());
        $this->assertSame(2, DB::table('campaign_recipients')->where('campaign_id', $id)->where('skip_reason', 'us_marketing_pause')->count());
        $this->assertSame(5, DB::table('messages')->where('campaign_id', $id)->where('purpose', 'campaign')->where('transport', 'live')->count());

        // Personalization: first name, fallback, static code, button suffix, media header.
        $toSara = collect($this->sent)->firstWhere('to', ltrim(DB::table('contacts')->where('id', $sara)->value('phone_e164'), '+'));
        $body = collect($toSara['template']['components'])->firstWhere('type', 'body')['parameters'];
        $this->assertSame(['Sara', 'SPRING15'], array_column($body, 'text'));
        $this->assertSame('https://cdn.example.com/spring.jpg', $toSara['template']['components'][0]['parameters'][0]['image']['link']);
        $toAnon = collect($this->sent)->firstWhere('to', ltrim(DB::table('contacts')->where('id', $anon)->value('phone_e164'), '+'));
        $this->assertSame('there', collect($toAnon['template']['components'])->firstWhere('type', 'body')['parameters'][0]['text']);

        // Webhook statuses still update the campaign afterwards.
        $wamid = DB::table('messages')->where('campaign_id', $id)->value('whatsapp_message_id');
        app(StatusProcessor::class)->apply(['id' => $wamid, 'status' => 'read', 'timestamp' => now()->timestamp]);
        $this->assertSame(1, Campaign::find($id)->read_count);
        $this->getJson("/api/v1/campaigns/{$id}/report")->assertOk()
            ->assertJsonPath('data.recipients_by_status.read', 1)
            ->assertJsonPath('data.skip_reasons.us_marketing_pause', 2)
            ->assertJsonPath('data.rates.read', 20);
        $this->getJson("/api/v1/campaigns/{$id}")->assertJsonPath('data.progress', 100);
    }

    public function test_missing_values_are_skipped_and_consent_is_rechecked_at_send_time(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        [$a, $b, $c] = $this->contacts(3, ['company' => 'Acme']);
        DB::table('contacts')->where('id', $b)->update(['company' => null]);
        $g = $this->group('G', [$a, $b, $c]);
        $mapping = ['body' => ['customer_name' => ['source' => 'field', 'field' => 'company'], 'order_id' => ['source' => 'static', 'value' => 'A-1']]];
        [$id] = $this->readyCampaign(['group_ids' => [$g]], 'order_update', $mapping);
        $this->launch($id, 3)->assertStatus(202);
        $this->assertSame(3, DB::table('campaign_recipients')->where('campaign_id', $id)->where('status', 'queued')->count());

        // Contact C opts out after the snapshot, before its message goes out.
        DB::table('contacts')->where('id', $c)->update(['consent_status' => 'opted_out']);
        $this->runSendJobs($id);

        $rows = DB::table('campaign_recipients')->where('campaign_id', $id)->pluck('skip_reason', 'contact_id');
        $this->assertNull($rows[$a]);
        $this->assertSame('missing_variable', $rows[$b]);
        $this->assertSame('opted_out', $rows[$c]);
        $this->assertCount(1, $this->sent);
        $this->assertSame(CampaignStatus::Completed, Campaign::find($id)->status);
    }

    public function test_a_job_delivered_twice_sends_once(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        $g = $this->group('G', $this->contacts(1));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 1);
        $rid = DB::table('campaign_recipients')->where('campaign_id', $id)->value('id');

        (new SendWhatsAppMessageJob($rid))->handle(...$this->deps());
        (new SendWhatsAppMessageJob($rid))->handle(...$this->deps());

        $this->assertCount(1, $this->sent);
        $this->assertSame(1, DB::table('messages')->where('campaign_id', $id)->count());
        $this->assertSame(1, Campaign::find($id)->submitted_count);
    }

    public function test_pause_holds_sends_and_resume_finishes(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class, CreateRecipientBatchJob::class]);
        $g = $this->group('G', $this->contacts(3));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 3);
        (new CreateRecipientBatchJob($id))->handle(app(CampaignService::class));

        $this->postJson("/api/v1/campaigns/{$id}/pause")->assertOk()->assertJsonPath('data.status', 'PAUSED');
        $this->runSendJobs($id);
        $this->assertCount(0, $this->sent);
        $this->assertSame(3, DB::table('campaign_recipients')->where('campaign_id', $id)->where('status', 'queued')->count());

        $this->postJson("/api/v1/campaigns/{$id}/resume")->assertOk()->assertJsonPath('data.status', 'SENDING');
        Queue::assertPushed(SendWhatsAppMessageJob::class, 6); // 3 at launch + 3 re-queued by resume (claims prevent doubles)
        $this->runSendJobs($id);
        $this->runSendJobs($id);
        $this->assertCount(3, $this->sent);
        $this->getJson("/api/v1/campaigns/{$id}")->assertJsonPath('data.status', 'COMPLETED');
        $this->postJson("/api/v1/campaigns/{$id}/resume")->assertStatus(409);
    }

    public function test_cancel_stops_new_sends_but_keeps_status_updates(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class, CreateRecipientBatchJob::class]);
        $g = $this->group('G', $this->contacts(3));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 3);
        (new CreateRecipientBatchJob($id))->handle(app(CampaignService::class));
        $first = DB::table('campaign_recipients')->where('campaign_id', $id)->orderBy('id')->value('id');
        (new SendWhatsAppMessageJob($first))->handle(...$this->deps());

        $this->postJson("/api/v1/campaigns/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->runSendJobs($id);
        $this->assertCount(1, $this->sent);
        $this->assertSame(2, DB::table('campaign_recipients')->where('campaign_id', $id)->where('status', 'cancelled')->count());

        $wamid = DB::table('messages')->where('campaign_id', $id)->value('whatsapp_message_id');
        app(StatusProcessor::class)->apply(['id' => $wamid, 'status' => 'delivered', 'timestamp' => now()->timestamp]);
        $this->assertSame(1, Campaign::find($id)->delivered_count);
        $this->postJson("/api/v1/campaigns/{$id}/pause")->assertStatus(409);
    }

    public function test_transient_errors_retry_with_backoff_then_fail(): void
    {
        config(['campaigns.max_attempts' => 2]);
        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->fakeSend(fn () => Http::response(['error' => ['message' => 'Rate limit hit', 'code' => 130429]], 400));
        $g = $this->group('G', $this->contacts(1));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 1);
        $rid = DB::table('campaign_recipients')->where('campaign_id', $id)->value('id');

        (new SendWhatsAppMessageJob($rid))->handle(...$this->deps());
        Queue::assertPushedOn('message-retry', SendWhatsAppMessageJob::class, fn ($job) => $job->recipientId === $rid && $job->delay !== null);
        $this->assertSame('queued', DB::table('campaign_recipients')->where('id', $rid)->value('status'));

        (new SendWhatsAppMessageJob($rid))->handle(...$this->deps());
        $row = DB::table('campaign_recipients')->where('id', $rid)->first();
        $this->assertSame('failed', $row->status);
        $this->assertSame(2, (int) $row->attempts);
        $this->assertStringContainsString('Gave up after 2 attempts', $row->error_message);
        $this->assertSame(CampaignStatus::Failed, Campaign::find($id)->status); // nothing reached Meta
    }

    public function test_expired_token_pauses_the_campaign(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->fakeSend(fn () => Http::response(['error' => ['message' => 'Session has expired', 'code' => 190]], 401));
        $g = $this->group('G', $this->contacts(2));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 2);
        $this->runSendJobs($id);

        $c = Campaign::find($id);
        $this->assertSame(CampaignStatus::Paused, $c->status);
        $this->assertStringContainsString('access token is invalid', $c->pause_reason);
        $this->assertSame(2, DB::table('campaign_recipients')->where('campaign_id', $id)->where('status', 'queued')->count());
    }

    public function test_recipient_errors_fail_only_that_recipient(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->fakeSend(fn ($req, $n) => $n === 1 ? Http::response(['error' => ['message' => 'Recipient not on WhatsApp', 'code' => 131026]], 400) : null);
        $g = $this->group('G', $this->contacts(2));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 2);
        $this->runSendJobs($id);

        $c = Campaign::find($id);
        $this->assertSame(CampaignStatus::PartiallyCompleted, $c->status);
        $this->assertSame(1, $c->submitted_count);
        $this->assertSame(1, $c->failed_count);
        $this->getJson("/api/v1/campaigns/{$id}/report")->assertJsonPath('data.errors.0.code', '131026');
        $this->getJson("/api/v1/campaigns/{$id}/recipients?status=failed")->assertJsonPath('meta.total', 1);
    }

    public function test_rolling_24_hour_limit_holds_extra_recipients(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->account->update(['messaging_limit' => '2']);
        $g = $this->group('G', $this->contacts(3));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 3);

        $released = [];
        foreach (DB::table('campaign_recipients')->where('campaign_id', $id)->orderBy('id')->pluck('id') as $rid) {
            $job = new SendWhatsAppMessageJob($rid);
            $job->withFakeQueueInteractions();
            $job->handle(...$this->deps());
            if ($job->job->isReleased()) {
                $released[] = $rid;
            }
        }
        $this->assertCount(2, $this->sent);
        $this->assertCount(1, $released);
        $this->assertSame('queued', DB::table('campaign_recipients')->where('id', $released[0])->value('status'));
        $this->assertSame(CampaignStatus::Sending, Campaign::find($id)->status);
    }

    public function test_reconcile_closes_interrupted_sends_without_resending(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        $g = $this->group('G', $this->contacts(1));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 1);
        DB::table('campaign_recipients')->where('campaign_id', $id)->update(['status' => 'sending', 'updated_at' => now()->subHour()]);

        $this->artisan('campaigns:reconcile')->assertSuccessful();

        $this->assertSame('interrupted', DB::table('campaign_recipients')->where('campaign_id', $id)->value('error_code'));
        $this->assertCount(0, $this->sent);
        $this->assertSame(CampaignStatus::Failed, Campaign::find($id)->status);
    }

    public function test_a_message_meta_accepted_is_never_shown_as_unsent_when_saving_fails(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->fakeSend(fn () => Http::response(['messages' => [['id' => 'wamid.ALREADY']]]));
        $g = $this->group('G', $this->contacts(1));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 1);
        // Force the save to fail: another message already uses this id.
        DB::table('messages')->insert(['contact_id' => DB::table('contacts')->value('id'), 'whatsapp_message_id' => 'wamid.ALREADY', 'message_type' => 'text', 'direction' => 'outbound', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()]);
        $this->runSendJobs($id);

        $row = DB::table('campaign_recipients')->where('campaign_id', $id)->first();
        $this->assertSame('submitted', $row->status);
        $this->assertSame('save_failed', $row->error_code);
        $this->assertStringContainsString('wamid.ALREADY', $row->error_message);
        $this->assertSame(1, Campaign::find($id)->submitted_count);
        $this->assertCount(1, $this->sent); // and never re-sent
        $this->runSendJobs($id);
        $this->assertCount(1, $this->sent);
    }

    public function test_reconcile_retries_stuck_webhook_events(): void
    {
        $id = DB::table('whatsapp_webhook_events')->insertGetId([
            'event_hash' => str_repeat('a', 64), 'event_type' => 'messages', 'processing_status' => 'processing', 'attempts' => 1,
            'payload_json' => json_encode(['object' => 'whatsapp_business_account', 'entry' => []]), 'created_at' => now()->subHour(),
        ]);
        $this->artisan('campaigns:reconcile')->assertSuccessful();
        $this->assertSame('ignored', DB::table('whatsapp_webhook_events')->where('id', $id)->value('processing_status'));
    }

    public function test_snapshot_of_twenty_thousand_contacts(): void
    {
        Bus::fake([CreateRecipientBatchJob::class]);
        $rows = [];
        for ($i = 0; $i < 20000; $i++) {
            $rows[] = ['phone_e164' => '+2126'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'country' => 'MA', 'status' => 'active',
                'consent_status' => $i % 10 === 0 ? 'unknown' : 'opted_in', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 5000) as $chunk) {
            DB::table('contacts')->insert($chunk);
        }
        $id = $this->postJson('/api/v1/campaigns', ['name' => 'Big'])->json('data.id');
        $this->patchJson("/api/v1/campaigns/{$id}", ['audience' => ['rules' => ['match' => 'all', 'rules' => [['field' => 'country', 'op' => 'is', 'value' => 'MA']]]], 'template_id' => $this->template('hello_world')->id]);
        $this->postJson("/api/v1/campaigns/{$id}/preview")->assertJsonPath('data.review.counts.eligible', 18000);

        $start = microtime(true);
        $this->launch($id, 18000)->assertStatus(202);
        $seconds = microtime(true) - $start;

        $c = Campaign::find($id);
        $this->assertSame(18000, $c->recipient_count);
        $this->assertSame(2000, $c->skipped_count);
        $this->assertSame(CampaignStatus::Sending, $c->status);
        $this->assertLessThan(20, $seconds, "Snapshot took {$seconds}s");
        fwrite(STDERR, sprintf("\n  snapshot of 20,000 contacts: %.2fs\n", $seconds));
    }

    // ------------------------------------------------------------------------

    private function deps(): array
    {
        return [app(WhatsAppService::class), app(Personalizer::class), app(SendLimiter::class), app(CampaignService::class)];
    }

    private function runSendJobs(int $campaignId): void
    {
        foreach (DB::table('campaign_recipients')->where('campaign_id', $campaignId)->orderBy('id')->pluck('id') as $rid) {
            (new SendWhatsAppMessageJob($rid))->handle(...$this->deps());
        }
    }
}
