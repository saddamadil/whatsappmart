<?php

namespace Tests\Feature\Contacts;

use App\Models\Contact;
use Illuminate\Support\Facades\DB;

class ContactApiTest extends ContactTestCase
{
    public function test_create_normalizes_phone_and_sets_country(): void
    {
        $this->postJson('/api/v1/contacts', ['phone' => '06 12 34 56 78', 'region' => 'MA', 'name' => 'Amina', 'email' => 'amina@example.com'])
            ->assertCreated()
            ->assertJsonPath('data.phone', '+212612345678')
            ->assertJsonPath('data.country', 'MA')
            ->assertJsonPath('data.consent_status', 'unknown')
            ->assertJsonPath('data.source', 'manual');

        $this->assertDatabaseHas('audit_logs', ['action' => 'contact.created']);
    }

    public function test_duplicate_phone_is_rejected_whatever_the_format(): void
    {
        $id = $this->makeContact('+1 415 555 2671');

        $this->postJson('/api/v1/contacts', ['phone' => '(415) 555-2671'])
            ->assertStatus(422)
            ->assertJsonPath('errors.phone.0', "A contact with +14155552671 already exists (#{$id}).");
    }

    public function test_invalid_phone_gets_a_readable_reason(): void
    {
        $this->postJson('/api/v1/contacts', ['phone' => '12345'])
            ->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'Not a valid number for its country.');
    }

    public function test_list_is_paginated_searchable_and_filterable(): void
    {
        foreach (range(1, 30) as $i) {
            Contact::create(['phone_e164' => '+1415555'.str_pad((string) (2600 + $i), 4, '0', STR_PAD_LEFT), 'name' => "Person $i", 'country' => $i <= 10 ? 'MA' : 'US']);
        }
        Contact::create(['phone_e164' => '+14155559999', 'name' => 'Zed Archived', 'status' => 'archived']);

        $this->getJson('/api/v1/contacts?per_page=10')
            ->assertOk()->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.total', 30)->assertJsonPath('meta.last_page', 3);

        $this->getJson('/api/v1/contacts?q=Person%2012')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/contacts?q=5552612')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Person 12');
        $this->getJson('/api/v1/contacts?country=MA')->assertJsonPath('meta.total', 10);
        $this->getJson('/api/v1/contacts?status=archived')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/contacts?status=all')->assertJsonPath('meta.total', 31);
        $this->getJson('/api/v1/contacts?sort=name&per_page=10')->assertJsonPath('data.0.name', 'Person 1');
    }

    public function test_search_treats_wildcards_literally(): void
    {
        Contact::create(['phone_e164' => '+14155552671', 'name' => 'Alice']);
        $this->getJson('/api/v1/contacts?q=%25')->assertJsonPath('meta.total', 0);
    }

    public function test_detail_update_and_archive(): void
    {
        $id = $this->makeContact('+14155552671', ['name' => 'Old']);

        $this->patchJson("/api/v1/contacts/$id", ['name' => 'New', 'city' => 'Austin'])->assertOk()->assertJsonPath('data.name', 'New');
        $this->getJson("/api/v1/contacts/$id")->assertOk()->assertJsonPath('data.city', 'Austin')->assertJsonPath('data.consents', []);

        $this->deleteJson("/api/v1/contacts/$id")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->assertDatabaseHas('contacts', ['id' => $id, 'status' => 'archived']);
    }

    public function test_permanent_delete_is_refused_when_history_exists(): void
    {
        $id = $this->makeContact('+14155552671');
        DB::table('messages')->insert(['contact_id' => $id, 'message_type' => 'text', 'direction' => 'inbound', 'status' => 'delivered', 'created_at' => now(), 'updated_at' => now()]);

        $this->deleteJson("/api/v1/contacts/$id?permanent=1")->assertStatus(409);
        $this->assertDatabaseHas('contacts', ['id' => $id]);

        $other = $this->makeContact('+14155552672');
        $this->deleteJson("/api/v1/contacts/$other?permanent=1")->assertOk();
        $this->assertDatabaseMissing('contacts', ['id' => $other]);
    }

    public function test_custom_fields_are_validated_by_type(): void
    {
        $this->postJson('/api/v1/custom-fields', ['field_key' => 'orders', 'field_label' => 'Orders', 'field_type' => 'number'])->assertCreated();
        $this->postJson('/api/v1/custom-fields', ['field_key' => 'tier', 'field_label' => 'Tier', 'field_type' => 'select', 'options' => ['Gold', 'Silver']])->assertCreated();
        $id = $this->makeContact('+14155552671');

        $this->patchJson("/api/v1/contacts/$id", ['custom_fields' => ['orders' => 'many']])->assertStatus(422);
        $this->patchJson("/api/v1/contacts/$id", ['custom_fields' => ['tier' => 'Bronze']])->assertStatus(422);
        $this->patchJson("/api/v1/contacts/$id", ['custom_fields' => ['orders' => '12', 'tier' => 'Gold']])->assertOk()
            ->assertJsonPath('data.custom_fields.orders', '12')->assertJsonPath('data.custom_fields.tier', 'Gold');
    }

    public function test_reserved_custom_field_keys_are_refused(): void
    {
        $this->postJson('/api/v1/custom-fields', ['field_key' => 'email', 'field_label' => 'Email', 'field_type' => 'text'])->assertStatus(422);
        $this->postJson('/api/v1/custom-fields', ['field_key' => 'Bad Key', 'field_label' => 'X', 'field_type' => 'text'])->assertStatus(422);
    }

    public function test_groups_and_tags_crud_and_membership(): void
    {
        $g = $this->postJson('/api/v1/groups', ['name' => 'VIP'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/groups', ['name' => 'VIP'])->assertStatus(422);
        $t = $this->postJson('/api/v1/tags', ['name' => 'Wholesale', 'color' => '#0b6e4f'])->assertCreated()->json('data.id');
        $a = $this->makeContact('+14155552671');
        $b = $this->makeContact('+14155552672');

        $this->postJson("/api/v1/groups/$g/members", ['contact_ids' => [$a, $b, $a]])->assertOk()->assertJsonPath('data.added', 2);
        $this->getJson('/api/v1/groups')->assertJsonPath('data.0.member_count', 2);
        $this->getJson("/api/v1/contacts?group_id=$g")->assertJsonPath('meta.total', 2);

        $this->patchJson("/api/v1/contacts/$a", ['tag_ids' => [$t]])->assertOk();
        $this->getJson("/api/v1/contacts?tag_id=$t")->assertJsonPath('meta.total', 1);

        $this->deleteJson("/api/v1/groups/$g/members", ['contact_ids' => [$a]])->assertJsonPath('data.removed', 1);
        $this->deleteJson("/api/v1/groups/$g")->assertOk();
        $this->assertDatabaseHas('contacts', ['id' => $b]);
    }

    public function test_bulk_actions_on_ids_and_on_all_matching(): void
    {
        $g = $this->postJson('/api/v1/groups', ['name' => 'Morocco'])->json('data.id');
        foreach (range(1, 5) as $i) {
            Contact::create(['phone_e164' => "+21261234567$i", 'country' => 'MA']);
        }
        $us = $this->makeContact('+14155552671');

        $this->postJson('/api/v1/contacts/bulk', ['action' => 'add_to_group', 'group_id' => $g, 'all_matching' => true, 'filters' => ['country' => 'MA']])
            ->assertOk()->assertJsonPath('data.affected', 5);
        $this->postJson('/api/v1/contacts/bulk', ['action' => 'archive', 'ids' => [$us]])->assertJsonPath('data.affected', 1);

        $this->assertSame(5, DB::table('contact_group_members')->where('group_id', $g)->count());
        $this->assertDatabaseHas('contacts', ['id' => $us, 'status' => 'archived']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'contacts.bulk_add_to_group']);
    }
}
