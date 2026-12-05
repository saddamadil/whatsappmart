<?php

namespace Tests\Feature\System;

use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCredential;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_reports_database_and_redis(): void
    {
        $this->getJson('/api/v1/health')->assertOk()->assertJson(['status' => 'ok', 'checks' => ['database' => true, 'redis' => true]]);
    }

    public function test_api_responses_carry_security_headers(): void
    {
        $this->getJson('/api/v1/health')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_access_token_is_encrypted_at_rest_and_never_serialized(): void
    {
        $account = WhatsAppAccount::create(['waba_id' => '111', 'phone_number_id' => '222']);
        $credential = WhatsAppCredential::create(['whatsapp_account_id' => $account->id, 'encrypted_access_token' => 'EAAG-plain-token']);

        $raw = DB::table('whatsapp_credentials')->value('encrypted_access_token');
        $this->assertNotSame('EAAG-plain-token', $raw);
        $this->assertStringNotContainsString('EAAG-plain-token', $raw);
        $this->assertSame('EAAG-plain-token', $credential->fresh()->encrypted_access_token);
        $this->assertStringNotContainsString('EAAG', $credential->fresh()->toJson());
    }

    public function test_phone_numbers_are_unique(): void
    {
        Contact::create(['phone_e164' => '+14155550123']);

        $this->expectException(QueryException::class);
        Contact::create(['phone_e164' => '+14155550123']);
    }

    public function test_group_membership_is_unique(): void
    {
        $contact = Contact::create(['phone_e164' => '+14155550124']);
        $groupId = DB::table('contact_groups')->insertGetId(['name' => 'VIP', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('contact_group_members')->insert(['group_id' => $groupId, 'contact_id' => $contact->id]);

        $this->expectException(QueryException::class);
        DB::table('contact_group_members')->insert(['group_id' => $groupId, 'contact_id' => $contact->id]);
    }

    public function test_campaign_recipients_are_unique_per_campaign_and_contact(): void
    {
        $contact = Contact::create(['phone_e164' => '+14155550125']);
        $campaignId = DB::table('campaigns')->insertGetId(['name' => 'Test', 'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now()]);
        $row = ['campaign_id' => $campaignId, 'contact_id' => $contact->id, 'phone_e164' => $contact->phone_e164, 'created_at' => now(), 'updated_at' => now()];
        DB::table('campaign_recipients')->insert($row);

        $this->expectException(QueryException::class);
        DB::table('campaign_recipients')->insert($row);
    }

    public function test_webhook_events_are_deduplicated_by_hash(): void
    {
        $row = ['event_hash' => hash('sha256', '{"a":1}'), 'payload_json' => '{"a":1}'];
        DB::table('whatsapp_webhook_events')->insert($row);

        $this->expectException(QueryException::class);
        DB::table('whatsapp_webhook_events')->insert($row);
    }

    public function test_contacts_with_campaign_history_cannot_be_hard_deleted(): void
    {
        $contact = Contact::create(['phone_e164' => '+14155550126']);
        $campaignId = DB::table('campaigns')->insertGetId(['name' => 'T', 'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('campaign_recipients')->insert(['campaign_id' => $campaignId, 'contact_id' => $contact->id, 'phone_e164' => $contact->phone_e164, 'created_at' => now(), 'updated_at' => now()]);

        $this->expectException(QueryException::class);
        $contact->delete();
    }

    public function test_dashboard_stats_are_computed_from_real_records(): void
    {
        $this->actingAs(User::factory()->create(), 'web');

        $a = Contact::create(['phone_e164' => '+212600000001']);
        $a->forceFill(['consent_status' => 'opted_in'])->save();
        $b = Contact::create(['phone_e164' => '+212600000002']);
        $b->forceFill(['consent_status' => 'opted_in'])->save();
        Contact::create(['phone_e164' => '+212600000003']); // no consent
        Contact::create(['phone_e164' => '+212600000004', 'status' => 'archived']);
        DB::table('suppression_list')->insert(['phone_e164' => '+212600000002', 'reason' => 'opt_out', 'suppressed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->getJson('/api/v1/dashboard/stats?days=30')
            ->assertOk()
            ->assertJsonPath('data.total_contacts', 3)
            ->assertJsonPath('data.valid_opted_in_contacts', 1)
            ->assertJsonPath('data.opt_outs', 1)
            ->assertJsonPath('data.messages_submitted', 0)
            ->assertJsonPath('data.messaging_capacity', []);
    }

    public function test_dashboard_rejects_unsupported_ranges(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $this->getJson('/api/v1/dashboard/stats?days=13')->assertStatus(422);
    }
}
