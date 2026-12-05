<?php

namespace Tests\Feature\Contacts;

use App\Models\Contact;

class ExportTest extends ContactTestCase
{
    public function test_export_requires_recent_password_confirmation(): void
    {
        $this->get('/api/v1/contacts/export', ['Accept' => 'application/json'])->assertStatus(423);

        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'wrong'])->assertStatus(422);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'Correct-Horse-9!'])->assertOk();

        $this->get('/api/v1/contacts/export')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_export_streams_filtered_rows_and_neutralizes_formulas(): void
    {
        Contact::create(['phone_e164' => '+14155552671', 'name' => '=HYPERLINK("http://evil")', 'country' => 'US']);
        Contact::create(['phone_e164' => '+212612345678', 'name' => 'Amina', 'country' => 'MA']);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'Correct-Horse-9!']);

        $csv = $this->get('/api/v1/contacts/export?country=US')->assertOk()->streamedContent();

        $this->assertStringContainsString("+14155552671,\"'=HYPERLINK(\"\"http://evil\"\")\"", $csv);
        $this->assertStringNotContainsString('Amina', $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'contacts.exported']);
    }
}
