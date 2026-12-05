<?php

namespace Tests\Feature\Campaigns;

use App\Jobs\PrepareCampaignJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class CampaignLifecycleTest extends CampaignTestCase
{
    public function test_wizard_review_reports_counts_and_moves_to_ready(): void
    {
        $ok = $this->contacts(3, ['name' => 'Sara Bennani']);
        $us = $this->contacts(2, ['country' => 'US'], '+1415');
        $none = $this->contacts(1, ['consent_status' => 'unknown']);
        $g = $this->group('Spring', array_merge($ok, $us, $none));

        $mapping = $this->springMapping();
        [$id, $review] = $this->readyCampaign(['group_ids' => [$g]], 'spring_offer', $mapping, ['link' => 'https://cdn.example.com/spring.jpg']);

        $this->assertSame([], $review['blocking']);
        $this->assertSame(6, $review['counts']['total']);
        $this->assertSame(3, $review['counts']['eligible']);
        $this->assertSame(2, $review['counts']['skipped']['us_marketing_pause']);
        $this->assertSame(1, $review['counts']['skipped']['no_consent']);
        $this->assertSame(3, $review['cost']['unpriced_contacts']);
        $this->assertStringContainsString('Hi Sara', $review['samples'][0]['rendered']['body']);
        $this->assertSame(2000, $review['capacity']['limit']);
        $this->assertNull($review['cost']['amount']); // no rates configured: never guessed
        $this->getJson("/api/v1/campaigns/{$id}")->assertJsonPath('data.status', 'READY_FOR_REVIEW');

        // Changing the audience after review sends it back to draft.
        $this->patchJson("/api/v1/campaigns/{$id}", ['audience' => ['group_ids' => [$g], 'rules' => null]])->assertOk();
        $this->getJson("/api/v1/campaigns/{$id}")->assertJsonPath('data.status', 'READY_FOR_REVIEW'); // nothing changed
        $this->patchJson("/api/v1/campaigns/{$id}", ['media' => ['link' => 'https://cdn.example.com/other.jpg']])->assertJsonPath('data.status', 'DRAFT');
    }

    public function test_review_blocks_on_missing_mapping_media_and_empty_audience(): void
    {
        $g = $this->group('Empty', []);
        $id = $this->postJson('/api/v1/campaigns', ['name' => 'Incomplete'])->json('data.id');
        $this->patchJson("/api/v1/campaigns/{$id}", ['audience' => ['group_ids' => [$g]], 'template_id' => $this->template('spring_offer')->id])->assertOk();
        $review = $this->postJson("/api/v1/campaigns/{$id}/preview")->assertOk()->json('data.review');

        $text = implode(' | ', $review['blocking']);
        $this->assertStringContainsString('Body {{1}} is not mapped', $text);
        $this->assertStringContainsString('image header', $text);
        $this->assertStringContainsString('No contact in this audience', $text);
        $this->getJson("/api/v1/campaigns/{$id}")->assertJsonPath('data.status', 'DRAFT');
        $this->launch($id, 1)->assertStatus(409);
    }

    public function test_review_blocks_unapproved_template_and_unknown_limit(): void
    {
        $g = $this->group('G', $this->contacts(2));
        $this->account->update(['messaging_limit' => null]);
        [$id, $review] = $this->readyCampaign(['group_ids' => [$g]], 'winter_sale');
        $text = implode(' | ', $review['blocking']);
        $this->assertStringContainsString('is REJECTED', $text);
        $this->assertStringContainsString('messaging limit is unknown', $text);
    }

    public function test_launch_needs_confirmation_matching_count_and_is_idempotent(): void
    {
        Queue::fake();
        $g = $this->group('G', $this->contacts(4));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);

        $this->postJson("/api/v1/campaigns/{$id}/launch", ['idempotency_key' => 'k-000000000000001', 'confirmed_count' => 4])
            ->assertStatus(422)->assertJsonValidationErrors('confirm');

        // The audience grew after review: the admin must confirm the new number.
        $this->group('G2', []);
        DB::table('contact_group_members')->insert(['group_id' => $g, 'contact_id' => $this->contacts(1)[0], 'created_at' => now()]);
        $this->launch($id, 4)->assertStatus(409)->assertJsonPath('review.counts.eligible', 5);
        Queue::assertNothingPushed();

        $this->launch($id, 5)->assertStatus(202)->assertJsonPath('data.status', 'QUEUED')->assertJsonPath('data.launched', true);
        $this->launch($id, 5)->assertStatus(202); // same key: same result, no second launch
        Queue::assertPushed(PrepareCampaignJob::class, 1);
        $this->launch($id, 5, 'another-key-00000001')->assertStatus(409);

        $this->patchJson("/api/v1/campaigns/{$id}", ['template_id' => $this->template('order_update')->id])->assertStatus(409);
        $this->deleteJson("/api/v1/campaigns/{$id}")->assertStatus(409);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'campaign.queued')->count());
    }

    public function test_list_tabs_duplicate_and_delete_draft(): void
    {
        $g = $this->group('G', $this->contacts(1));
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $draft = $this->postJson('/api/v1/campaigns', ['name' => 'Second'])->json('data.id');

        $this->getJson('/api/v1/campaigns?tab=drafts')->assertOk()->assertJsonPath('meta.tabs.drafts', 2)->assertJsonCount(2, 'data');
        $copy = $this->postJson("/api/v1/campaigns/{$id}/duplicate")->assertCreated()
            ->assertJsonPath('data.name', 'Copy of Test campaign')->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.audience.group_ids.0', $g)->json('data.id');
        $this->assertNotSame($id, $copy);
        $this->deleteJson("/api/v1/campaigns/{$draft}")->assertOk();
        $this->getJson('/api/v1/campaigns/options')->assertOk()->assertJsonPath('data.templates.0.name', 'hello_world');
    }
}
