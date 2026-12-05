<?php

namespace Tests\Feature\Campaigns;

use App\Models\CustomField;
use App\Services\Campaigns\AudienceBuilder;
use App\Services\Segmentation\SegmentCompiler;
use Illuminate\Support\Facades\DB;

class SegmentTest extends CampaignTestCase
{
    private function ids(array $rules, string $match = 'all'): array
    {
        $q = app(AudienceBuilder::class)->query(['rules' => ['match' => $match, 'rules' => $rules]]);

        return $q->orderBy('contacts.id')->pluck('contacts.id')->all();
    }

    public function test_text_group_tag_date_and_nested_rules(): void
    {
        [$a] = $this->contacts(1, ['country' => 'US', 'city' => 'Austin', 'industry' => 'Retail', 'last_interaction_at' => now()->subDays(3)]);
        [$b] = $this->contacts(1, ['country' => 'CA', 'city' => 'Toronto', 'industry' => 'Food', 'last_interaction_at' => now()->subDays(60)]);
        [$c] = $this->contacts(1, ['country' => 'MA', 'city' => null, 'industry' => 'Retail Chain']);
        $g = $this->group('VIP', [$a, $c]);
        $t1 = DB::table('tags')->insertGetId(['name' => 'hot', 'created_at' => now(), 'updated_at' => now()]);
        $t2 = DB::table('tags')->insertGetId(['name' => 'b2b', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('contact_tag_map')->insert([['contact_id' => $a, 'tag_id' => $t1], ['contact_id' => $a, 'tag_id' => $t2], ['contact_id' => $b, 'tag_id' => $t1]]);

        $this->assertSame([$a, $b], $this->ids([['field' => 'country', 'op' => 'in', 'value' => ['us', 'CA']]]));
        $this->assertSame([$c], $this->ids([['field' => 'city', 'op' => 'is_empty']]));
        $this->assertSame([$a, $c], $this->ids([['field' => 'industry', 'op' => 'starts_with', 'value' => 'Retail']]));
        $this->assertSame([$b, $c], $this->ids([['field' => 'industry', 'op' => 'is_not', 'value' => 'Retail']]));
        $this->assertSame([$a, $c], $this->ids([['field' => 'group', 'op' => 'in', 'value' => [$g]]]));
        $this->assertSame([$b], $this->ids([['field' => 'group', 'op' => 'not_in', 'value' => [$g]]]));
        $this->assertSame([$a], $this->ids([['field' => 'tag', 'op' => 'has_all', 'value' => [$t1, $t2]]]));
        $this->assertSame([$a, $b], $this->ids([['field' => 'tag', 'op' => 'in', 'value' => [$t1]]]));
        $this->assertSame([$a], $this->ids([['field' => 'last_interaction_at', 'op' => 'within_days', 'value' => 30]]));
        $this->assertSame([$b, $c], $this->ids([['field' => 'last_interaction_at', 'op' => 'not_within_days', 'value' => 30]]));

        // country = MA OR (in VIP AND city contains "aus")
        $this->assertSame([$a, $c], $this->ids([
            ['field' => 'country', 'op' => 'is', 'value' => 'MA'],
            ['match' => 'all', 'rules' => [['field' => 'group', 'op' => 'in', 'value' => [$g]], ['field' => 'city', 'op' => 'contains', 'value' => 'aus']]],
        ], 'any'));
    }

    public function test_custom_field_rules(): void
    {
        $spend = CustomField::create(['field_key' => 'spend', 'field_label' => 'Spend', 'field_type' => 'number']);
        $vip = CustomField::create(['field_key' => 'vip', 'field_label' => 'VIP', 'field_type' => 'boolean']);
        $plan = CustomField::create(['field_key' => 'plan', 'field_label' => 'Plan', 'field_type' => 'select', 'options_json' => ['gold', 'silver']]);
        [$a, $b, $c] = $this->contacts(3);
        DB::table('contact_custom_values')->insert([
            ['contact_id' => $a, 'custom_field_id' => $spend->id, 'value' => '1500.50'],
            ['contact_id' => $b, 'custom_field_id' => $spend->id, 'value' => '99'],
            ['contact_id' => $c, 'custom_field_id' => $spend->id, 'value' => 'n/a'],
            ['contact_id' => $a, 'custom_field_id' => $vip->id, 'value' => 'yes'],
            ['contact_id' => $b, 'custom_field_id' => $plan->id, 'value' => 'gold'],
        ]);

        $this->assertSame([$a], $this->ids([['field' => 'custom:spend', 'op' => 'gt', 'value' => 1000]]));
        $this->assertSame([$b], $this->ids([['field' => 'custom:spend', 'op' => 'lte', 'value' => 99]]));
        $this->assertSame([$a], $this->ids([['field' => 'custom:vip', 'op' => 'is_true']]));
        $this->assertSame([$b, $c], $this->ids([['field' => 'custom:vip', 'op' => 'is_false']]));
        $this->assertSame([$b], $this->ids([['field' => 'custom:plan', 'op' => 'in', 'value' => ['gold']]]));
        $this->assertSame([$a, $c], $this->ids([['field' => 'custom:plan', 'op' => 'is_empty']]));
    }

    public function test_validation_explains_problems(): void
    {
        $errors = app(SegmentCompiler::class)->validate(['match' => 'all', 'rules' => [
            ['field' => 'planet', 'op' => 'is', 'value' => 'Mars'],
            ['field' => 'country', 'op' => 'gt', 'value' => 'US'],
            ['field' => 'city', 'op' => 'is', 'value' => ''],
            ['field' => 'last_interaction_at', 'op' => 'within_days', 'value' => 0],
            ['match' => 'any', 'rules' => []],
        ]]);
        $this->assertCount(5, $errors);
        $this->assertStringContainsString('unknown field', $errors[0]);

        $this->postJson('/api/v1/segments', ['name' => 'Bad', 'definition' => ['match' => 'all', 'rules' => []]])
            ->assertStatus(422)->assertJsonPath('errors.definition.0', 'The segment needs at least one rule.');
    }

    public function test_rules_cannot_bypass_consent_or_suppression(): void
    {
        $this->contacts(2); // eligible
        $this->contacts(1, ['consent_status' => 'unknown']);
        $this->contacts(1, ['consent_status' => 'opted_out']);
        $this->contacts(1, ['status' => 'invalid']);
        $this->contacts(1, ['status' => 'archived']); // never counted at all
        [$s] = $this->contacts(1);
        DB::table('suppression_list')->insert(['phone_e164' => DB::table('contacts')->where('id', $s)->value('phone_e164'), 'reason' => 'manual', 'created_at' => now(), 'updated_at' => now()]);

        // A rule asking for opted-out contacts still yields nobody eligible.
        $res = $this->postJson('/api/v1/segments/preview', ['definition' => ['match' => 'all', 'rules' => [['field' => 'consent', 'op' => 'is', 'value' => 'opted_out']]]])->assertOk();
        $res->assertJsonPath('data.eligible', 0)->assertJsonPath('data.skipped.opted_out', 1);

        $res = $this->postJson('/api/v1/segments/preview', ['definition' => ['match' => 'all', 'rules' => [['field' => 'country', 'op' => 'is', 'value' => 'MA']]]])->assertOk();
        $res->assertJsonPath('data.total', 6)->assertJsonPath('data.eligible', 2)
            ->assertJsonPath('data.skipped.no_consent', 1)->assertJsonPath('data.skipped.opted_out', 1)
            ->assertJsonPath('data.skipped.invalid', 1)->assertJsonPath('data.skipped.suppressed', 1);
        $this->assertCount(6, $res->json('data.sample'));
    }

    public function test_crud_and_delete_blocked_while_a_campaign_uses_it(): void
    {
        $this->contacts(3, ['city' => 'Rabat']);
        $def = ['match' => 'all', 'rules' => [['field' => 'city', 'op' => 'is', 'value' => 'Rabat']]];
        $id = $this->postJson('/api/v1/segments', ['name' => 'Rabat', 'definition' => $def])->assertCreated()
            ->assertJsonPath('data.last_count', 3)->assertJsonPath('data.summary', 'City is Rabat')->json('data.id');
        $this->postJson('/api/v1/segments', ['name' => 'Rabat', 'definition' => $def])->assertStatus(422);
        $this->patchJson("/api/v1/segments/{$id}", ['definition' => ['match' => 'all', 'rules' => [['field' => 'city', 'op' => 'is', 'value' => 'Fes']]]])
            ->assertOk()->assertJsonPath('data.last_count', 0);
        $this->getJson('/api/v1/segments')->assertOk()->assertJsonPath('data.0.in_use', false);
        $this->getJson('/api/v1/segments/fields')->assertOk()->assertJsonPath('data.suggestions.city.0', 'Rabat');

        $campaign = $this->postJson('/api/v1/campaigns', ['name' => 'Uses segment'])->json('data.id');
        $this->patchJson("/api/v1/campaigns/{$campaign}", ['audience' => ['segment_id' => $id]])->assertOk();
        $this->deleteJson("/api/v1/segments/{$id}")->assertStatus(409);

        $this->postJson("/api/v1/campaigns/{$campaign}/cancel")->assertOk();
        $this->deleteJson("/api/v1/segments/{$id}")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'segment.deleted']);
    }
}
