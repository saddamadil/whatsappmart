<?php

namespace Tests\Feature\Contacts;

use Illuminate\Support\Facades\DB;

class ConsentAndSuppressionTest extends ContactTestCase
{
    public function test_opt_in_requires_wording_and_evidence(): void
    {
        $id = $this->makeContact('+14155552671');

        $this->postJson("/api/v1/contacts/$id/consents", ['status' => 'opted_in', 'source' => 'web_form'])
            ->assertStatus(422)->assertJsonValidationErrors(['text', 'evidence']);

        $this->postJson("/api/v1/contacts/$id/consents", [
            'status' => 'opted_in', 'source' => 'web_form', 'text' => 'Yes, send me offers on WhatsApp', 'evidence' => 'form-123',
        ])->assertCreated();

        $this->assertDatabaseHas('contacts', ['id' => $id, 'consent_status' => 'opted_in']);
    }

    public function test_opt_out_suppresses_and_keeps_history(): void
    {
        $id = $this->makeContact('+14155552671');
        $this->postJson("/api/v1/contacts/$id/consents", ['status' => 'opted_in', 'source' => 'web_form', 'text' => 'Yes', 'evidence' => 'f1'])->assertCreated();
        $this->postJson("/api/v1/contacts/$id/consents", ['status' => 'opted_out', 'source' => 'whatsapp_keyword'])->assertCreated();

        $this->assertDatabaseHas('contacts', ['id' => $id, 'consent_status' => 'opted_out']);
        $this->assertDatabaseHas('suppression_list', ['phone_e164' => '+14155552671', 'reason' => 'opt_out']);
        $rows = DB::table('contact_consents')->where('contact_id', $id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertNotNull($rows[0]->revoked_at, 'The earlier opt-in is closed, not deleted');
        $this->assertNull($rows[1]->revoked_at);

        $this->getJson("/api/v1/contacts/$id")->assertJsonPath('data.suppressed', true)->assertJsonCount(2, 'data.consents');
        $this->getJson('/api/v1/contacts?suppressed=1')->assertJsonPath('meta.total', 1);
    }

    public function test_new_evidenced_opt_in_lifts_an_opt_out_suppression(): void
    {
        $id = $this->makeContact('+14155552671');
        $this->postJson("/api/v1/contacts/$id/consents", ['status' => 'opted_out', 'source' => 'manual']);
        $this->postJson("/api/v1/contacts/$id/consents", ['status' => 'opted_in', 'source' => 'web_form', 'text' => 'Yes again', 'evidence' => 'f2'])->assertCreated();

        $this->assertDatabaseMissing('suppression_list', ['phone_e164' => '+14155552671']);
    }

    public function test_opt_in_is_refused_for_numbers_suppressed_for_other_reasons(): void
    {
        $id = $this->makeContact('+14155552671');
        $this->postJson('/api/v1/suppressions', ['phone' => '+1 415 555 2671', 'reason' => 'complaint'])->assertCreated();

        $this->postJson("/api/v1/contacts/$id/consents", ['status' => 'opted_in', 'source' => 'web_form', 'text' => 'Yes', 'evidence' => 'f'])
            ->assertStatus(409);
        $this->assertDatabaseHas('contacts', ['id' => $id, 'consent_status' => 'unknown']);
    }

    public function test_suppression_list_add_duplicate_and_remove(): void
    {
        $this->postJson('/api/v1/suppressions', ['phone' => '0612345678', 'region' => 'MA', 'reason' => 'manual'])->assertCreated()->assertJsonPath('data.phone', '+212612345678');
        $again = $this->postJson('/api/v1/suppressions', ['phone' => '+212612345678', 'reason' => 'manual'])->assertOk()->assertJsonPath('data.already_listed', true);
        $this->postJson('/api/v1/suppressions', ['phone' => 'nope', 'reason' => 'manual'])->assertStatus(422);

        $this->getJson('/api/v1/suppressions')->assertJsonPath('meta.total', 1);
        $this->deleteJson('/api/v1/suppressions/'.$again->json('data.id'))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'suppression.removed']);
    }

    public function test_removing_an_opt_out_suppression_does_not_resubscribe(): void
    {
        $id = $this->makeContact('+14155552671');
        $this->postJson("/api/v1/contacts/$id/consents", ['status' => 'opted_out', 'source' => 'manual']);
        $sid = DB::table('suppression_list')->value('id');

        $this->deleteJson("/api/v1/suppressions/$sid")->assertOk();
        $this->assertDatabaseHas('contacts', ['id' => $id, 'consent_status' => 'opted_out']);
    }
}
