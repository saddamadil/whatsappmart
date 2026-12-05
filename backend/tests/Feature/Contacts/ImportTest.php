<?php

namespace Tests\Feature\Contacts;

use App\Jobs\ImportContactsJob;
use App\Models\Contact;
use App\Models\ContactImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

class ImportTest extends ContactTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function upload(string $csv, string $name = 'contacts.csv'): array
    {
        return $this->post('/api/v1/contacts/import', ['file' => UploadedFile::fake()->createWithContent($name, $csv)], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
    }

    private function runImport(int $importId): ContactImport
    {
        // Runs the job body directly (Queue::fake captures the job's own re-queueing).
        app()->call([new ImportContactsJob($importId), 'handle']);

        return ContactImport::findOrFail($importId);
    }

    private function sampleCsv(): string
    {
        return implode("\n", [
            'Full Name,WhatsApp Number,Email,City,Tags,Orders',
            'Amina,0612345678,amina@example.com,Casablanca,"vip, wholesale",3',
            'Youssef,+212 6 98 76 54 32,not-an-email,Rabat,,x',
            'Bad Row,12345,,,,',
            'Amina again,06-12-34-56-78,,Fes,,',
            ',,,,,',
            'Existing,+14155552671,new@example.com,Austin,,',
            'Landline,0522123456,,,,',
        ]);
    }

    public function test_upload_returns_headers_sample_and_suggested_mapping(): void
    {
        $data = $this->upload($this->sampleCsv());

        $this->assertSame('uploaded', $data['status']);
        $this->assertSame(['Full Name', 'WhatsApp Number', 'Email', 'City', 'Tags', 'Orders'], $data['preview']['headers']);
        $this->assertSame(['name', 'phone_e164', 'email', 'city', 'tags', 'ignore'], $data['preview']['suggested_mapping']);
        $this->assertCount(6, $data['preview']['sample'], 'blank lines are skipped');
    }

    public function test_rejects_non_spreadsheet_files(): void
    {
        $this->post('/api/v1/contacts/import', ['file' => UploadedFile::fake()->create('photo.png', 10, 'image/png')], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_full_import_counts_report_and_rules(): void
    {
        $this->postJson('/api/v1/custom-fields', ['field_key' => 'orders', 'field_label' => 'Orders', 'field_type' => 'number']);
        $groupId = $this->postJson('/api/v1/groups', ['name' => 'Spring list'])->json('data.id');
        // An existing contact who opted out: the import must not touch consent or suppression.
        $existingId = $this->makeContact('+14155552671', ['name' => 'Keep Me']);
        $this->postJson("/api/v1/contacts/$existingId/consents", ['status' => 'opted_out', 'source' => 'manual']);

        Queue::fake();
        $import = $this->upload($this->sampleCsv());
        $this->postJson("/api/v1/contacts/import/{$import['id']}/start", [
            'mapping' => ['name', 'phone_e164', 'email', 'city', 'tags', 'custom:orders'],
            'default_country' => 'MA', 'duplicate_policy' => 'update_empty', 'group_id' => $groupId,
        ])->assertOk()->assertJsonPath('data.status', 'queued');
        Queue::assertPushedOn('imports', ImportContactsJob::class);

        $done = $this->runImport($import['id']);

        $this->assertSame('completed', $done->status);
        $this->assertSame(6, $done->total_rows, 'blank lines are not counted');
        $this->assertSame(2, $done->created_count);   // Amina, Youssef
        $this->assertSame(2, $done->duplicate_count); // Amina again (in file), Existing (already in CRM)
        $this->assertSame(1, $done->updated_count);   // Existing: email + city were empty
        $this->assertSame(2, $done->invalid_count);   // 12345, landline

        $amina = Contact::where('phone_e164', '+212612345678')->firstOrFail();
        $this->assertSame('Casablanca', $amina->city, 'first occurrence wins inside a file');
        $this->assertSame('MA', $amina->country);
        $this->assertSame($done->id, $amina->import_id);
        $this->assertEqualsCanonicalizing(['vip', 'wholesale'], $amina->tags()->pluck('name')->all());
        $this->assertSame('3', DB::table('contact_custom_values')->where('contact_id', $amina->id)->value('value'));
        $this->assertNull(Contact::where('phone_e164', '+212698765432')->value('email'), 'invalid email left empty');

        $existing = Contact::findOrFail($existingId);
        $this->assertSame('Keep Me', $existing->name, 'update_empty never overwrites');
        $this->assertSame('new@example.com', $existing->email);
        $this->assertSame('opted_out', $existing->consent_status->value);
        $this->assertDatabaseHas('suppression_list', ['phone_e164' => '+14155552671']);

        // Imports never create consent.
        $this->assertSame(0, DB::table('contact_consents')->where('consent_status', 'opted_in')->count());
        $this->assertSame(0, Contact::where('consent_status', 'opted_in')->count());

        $this->assertSame(3, DB::table('contact_group_members')->where('group_id', $groupId)->count());

        $report = $this->get("/api/v1/contacts/import/{$import['id']}/report")->assertOk()->streamedContent();
        $this->assertStringContainsString('4,12345,invalid,"Not a valid number for its country"', $report);
        $this->assertStringContainsString('5,06-12-34-56-78,duplicate_in_file,"Same number as line 2"', $report);
        $this->assertStringContainsString('Landline or service number', $report);
        $this->assertStringContainsString('warning,"Email ""not-an-email"" is not valid', $report);
        $this->assertStringContainsString('duplicate_updated', $report);
    }

    public function test_skip_policy_leaves_existing_contacts_unchanged(): void
    {
        $id = $this->makeContact('+14155552671', ['name' => 'Original']);
        Queue::fake();
        $import = $this->upload("phone,name,email\n+14155552671,Changed,x@example.com\n");
        $this->postJson("/api/v1/contacts/import/{$import['id']}/start", ['mapping' => ['phone_e164', 'name', 'email'], 'duplicate_policy' => 'skip']);
        $done = $this->runImport($import['id']);

        $this->assertSame(1, $done->duplicate_count);
        $this->assertSame(0, $done->updated_count);
        $this->assertDatabaseHas('contacts', ['id' => $id, 'name' => 'Original', 'email' => null]);
    }

    public function test_update_all_overwrites_fields_but_not_phone_status_or_consent(): void
    {
        $id = $this->makeContact('+14155552671', ['name' => 'Original', 'city' => 'Austin']);
        Contact::whereKey($id)->update(['status' => 'archived']);
        Queue::fake();
        $import = $this->upload("phone,name,city\n+14155552671,Changed,\n");
        $this->postJson("/api/v1/contacts/import/{$import['id']}/start", ['mapping' => ['phone_e164', 'name', 'city'], 'duplicate_policy' => 'update_all']);
        $this->runImport($import['id']);

        $this->assertDatabaseHas('contacts', ['id' => $id, 'name' => 'Changed', 'city' => 'Austin', 'status' => 'archived']);
    }

    public function test_mapping_requires_exactly_one_phone_column(): void
    {
        $import = $this->upload("a,b\n1,2\n");
        $this->postJson("/api/v1/contacts/import/{$import['id']}/start", ['mapping' => ['name', 'email'], 'duplicate_policy' => 'skip'])->assertStatus(422);
        $this->postJson("/api/v1/contacts/import/{$import['id']}/start", ['mapping' => ['phone_e164', 'phone_e164'], 'duplicate_policy' => 'skip'])->assertStatus(422);
        $this->postJson("/api/v1/contacts/import/{$import['id']}/start", ['mapping' => ['phone_e164', 'consent_status'], 'duplicate_policy' => 'skip'])
            ->assertStatus(422)->assertJsonPath('message', '"consent_status" is not a field you can import into.');
    }

    public function test_import_resumes_from_checkpoint_without_duplicates(): void
    {
        config(['contacts.import_chunk_size' => 2, 'contacts.import_rows_per_job' => 2]);
        $lines = ['phone'];
        foreach (range(10, 16) as $i) {
            $lines[] = "+141555526$i";
        }
        Queue::fake();
        $import = $this->upload(implode("\n", $lines));
        $this->postJson("/api/v1/contacts/import/{$import['id']}/start", ['mapping' => ['phone_e164'], 'duplicate_policy' => 'skip']);

        // First run stops after its budget and re-queues itself.
        $after1 = $this->runImport($import['id']);
        $this->assertSame('processing', $after1->status);
        $this->assertSame(2, $after1->checkpoint_row);
        $this->assertSame(2, Contact::count());

        // Simulate a crash: the import is marked failed, then resumed by the admin.
        ContactImport::whereKey($import['id'])->update(['status' => 'failed', 'error_message' => 'worker killed']);
        $this->postJson("/api/v1/contacts/import/{$import['id']}/resume")->assertOk()->assertJsonPath('data.status', 'queued');

        while (($i = $this->runImport($import['id']))->status !== 'completed') {
            $this->assertSame('processing', $i->status);
        }

        $final = ContactImport::find($import['id']);
        $this->assertSame(7, $final->created_count);
        $this->assertSame(7, $final->processed_rows);
        $this->assertSame(0, $final->duplicate_count);
        $this->assertSame(7, Contact::count());
    }

    public function test_cancelled_import_stops(): void
    {
        Queue::fake();
        $import = $this->upload("phone\n+14155552610\n");
        $this->postJson("/api/v1/contacts/import/{$import['id']}/start", ['mapping' => ['phone_e164'], 'duplicate_policy' => 'skip']);
        $this->postJson("/api/v1/contacts/import/{$import['id']}/cancel")->assertOk();

        $this->assertSame('cancelled', $this->runImport($import['id'])->status);
        $this->assertSame(0, Contact::count());
    }

    public function test_xlsx_import_keeps_numeric_phone_digits(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Name', 'Mobile', 'Country']));
        $writer->addRow(Row::fromValues(['Sara', 919876543210, 'in']));   // typed as a number in Excel
        $writer->addRow(Row::fromValues(['Omar', '+212612345678', 'MA']));
        $writer->close();

        Queue::fake();
        $import = $this->post('/api/v1/contacts/import', ['file' => new UploadedFile($path, 'list.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
        $this->assertSame(['name', 'phone_e164', 'country'], $import['preview']['suggested_mapping']);
        $this->postJson("/api/v1/contacts/import/{$import['id']}/start", ['mapping' => $import['preview']['suggested_mapping'], 'default_country' => 'IN', 'duplicate_policy' => 'skip']);
        $done = $this->runImport($import['id']);

        $this->assertSame(2, $done->created_count);
        $this->assertDatabaseHas('contacts', ['phone_e164' => '+919876543210', 'country' => 'IN', 'name' => 'Sara']);
        $this->assertDatabaseHas('contacts', ['phone_e164' => '+212612345678', 'country' => 'MA']);
    }
}
