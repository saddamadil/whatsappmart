<?php

namespace App\Jobs;

use App\Models\ContactImport;
use App\Models\CustomField;
use App\Models\Tag;
use App\Services\Audit\AuditLogger;
use App\Services\Contacts\ContactImportService;
use App\Services\Contacts\CustomFieldValue;
use App\Services\Contacts\PhoneNormalizer;
use App\Services\Contacts\SpreadsheetReader;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Imports one file in chunks. Each chunk commits together with its checkpoint, so a crash or
 * restart resumes after the last committed row without duplicating anything. After
 * contacts.import_rows_per_job rows the job re-queues itself to stay under the worker timeout.
 *
 * Rules: an import never creates consent, never changes consent or suppression, and never
 * changes an existing contact's phone, status or consent.
 */
class ImportContactsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 900;

    public array $backoff = [10, 60];

    private const REPORT_HEADER = ['line_in_file', 'phone_as_written', 'outcome', 'detail'];

    /** @var array<string, int> */
    private array $tagIds = [];

    public function __construct(public int $importId)
    {
        $this->onQueue('imports');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('import:'.$this->importId))->releaseAfter(30)->expireAfter(1000)];
    }

    public function handle(SpreadsheetReader $reader, PhoneNormalizer $phones, ContactImportService $imports, AuditLogger $audit): void
    {
        $import = ContactImport::find($this->importId);
        if (! $import || ! in_array($import->status, ['queued', 'processing'], true)) {
            return; // cancelled, completed or deleted
        }

        $path = $imports->absolutePath($import);
        if ($import->total_rows === 0) {
            $import->update(['total_rows' => $reader->count($path, $import->file_type), 'started_at' => $import->started_at ?? now()]);
        }
        $import->update(['status' => 'processing', 'error_message' => null]);

        $chunkSize = max(1, (int) config('contacts.import_chunk_size'));
        $budget = max($chunkSize, (int) config('contacts.import_rows_per_job'));
        $customFields = CustomField::all()->keyBy('field_key');
        $chunk = [];
        $done = 0;

        foreach ($reader->rows($path, $import->file_type, $import->checkpoint_row) as $row) {
            $chunk[] = $row;
            if (count($chunk) >= $chunkSize) {
                if (! $this->processChunk($import, $chunk, $phones, $customFields)) {
                    return;
                }
                $done += count($chunk);
                $chunk = [];
                if ($done >= $budget) {
                    self::dispatch($import->id); // continue in a fresh job

                    return;
                }
            }
        }
        if ($chunk && ! $this->processChunk($import, $chunk, $phones, $customFields)) {
            return;
        }

        $import->update(['status' => 'completed', 'completed_at' => now()]);
        $audit->log('import.completed', $import, metadata: $import->only(['total_rows', 'created_count', 'updated_count', 'duplicate_count', 'invalid_count']));
    }

    public function failed(?Throwable $e): void
    {
        ContactImport::whereKey($this->importId)->update([
            'status' => 'failed',
            'error_message' => mb_substr($e?->getMessage() ?? 'Unknown error', 0, 1000),
        ]);
    }

    /** @param  list<array{0:int,1:list<string>}>  $rows */
    private function processChunk(ContactImport $import, array $rows, PhoneNormalizer $phones, $customFields): bool
    {
        if (ContactImport::whereKey($import->id)->value('status') === 'cancelled') {
            return false;
        }

        $mapping = $import->mapping_json;
        $opt = $import->options_json;
        $policy = $opt['duplicate_policy'] ?? 'skip';
        $report = [];
        $parsed = [];   // phone => ['line' => int, 'fields' => [], 'custom' => [], 'tags' => []]
        $invalid = 0;
        $inChunkDupes = 0;

        foreach ($rows as [$n, $cells]) {
            $values = [];
            foreach ($mapping as $col => $target) {
                $values[$target] = trim((string) ($cells[$col] ?? ''));
            }
            $rawPhone = $values['phone_e164'] ?? '';
            $phone = $phones->normalize($rawPhone, $opt['default_country'] ?? null);
            if (! $phone['ok']) {
                $invalid++;
                $report[] = [$n + 1, $rawPhone, 'invalid', PhoneNormalizer::reasonLabel($phone['reason'])];

                continue;
            }
            $e164 = $phone['e164'];
            if (isset($parsed[$e164])) {
                $inChunkDupes++;
                $report[] = [$n + 1, $rawPhone, 'duplicate_in_file', 'Same number as line '.$parsed[$e164]['line']];

                continue;
            }
            $parsed[$e164] = ['line' => $n + 1, 'raw' => $rawPhone] + $this->fields($values, $phone['country'], $customFields, $report, $n + 1);
        }

        DB::transaction(function () use ($import, $parsed, $policy, $opt, $invalid, $inChunkDupes, $rows, &$report) {
            $phonesInChunk = array_keys($parsed);
            $existing = DB::table('contacts')->whereIn('phone_e164', $phonesInChunk)->get()->keyBy('phone_e164');
            $now = now();

            // New contacts: one multi-row insert. insertOrIgnore tolerates a concurrent insert of the same number.
            $new = array_diff($phonesInChunk, $existing->keys()->all());
            $insert = [];
            foreach ($new as $e164) {
                $insert[] = ['phone_e164' => $e164, 'source' => $parsed[$e164]['fields']['source'] ?? $opt['source'] ?? 'import',
                    'status' => 'active', 'consent_status' => 'unknown', 'import_id' => $import->id, 'created_at' => $now, 'updated_at' => $now]
                    + array_merge(array_fill_keys(['name', 'email', 'company', 'industry', 'product_interest', 'city', 'state', 'country'], null), array_diff_key($parsed[$e164]['fields'], ['source' => 1]));
            }
            foreach (array_chunk($insert, 500) as $batch) {
                DB::table('contacts')->insertOrIgnore($batch);
            }
            $ids = DB::table('contacts')->whereIn('phone_e164', $phonesInChunk)->pluck('id', 'phone_e164');
            $created = DB::table('contacts')->whereIn('phone_e164', $new)->where('import_id', $import->id)->where('created_at', $now)->count();

            // Existing contacts: apply the duplicate policy. Phone, status and consent are never touched.
            $updated = 0;
            $dupes = $inChunkDupes;
            foreach ($existing as $e164 => $contact) {
                $dupes++;
                $line = $parsed[$e164]['line'];
                $origin = (int) $contact->import_id === $import->id ? 'duplicate_in_file' : 'already_exists';
                $changes = [];
                if ($policy !== 'skip') {
                    foreach ($parsed[$e164]['fields'] as $field => $value) {
                        if ($value === null || $value === '') {
                            continue;
                        }
                        if ($policy === 'update_all' || $contact->{$field} === null || $contact->{$field} === '') {
                            $changes[$field] = $value;
                        }
                    }
                }
                if ($changes) {
                    DB::table('contacts')->where('id', $contact->id)->update($changes + ['updated_at' => $now]);
                    $updated++;
                }
                $report[] = [$line, $parsed[$e164]['raw'], $changes ? 'duplicate_updated' : 'duplicate_skipped',
                    ($origin === 'duplicate_in_file' ? 'Number appears earlier in this file' : 'Contact already exists (#'.$contact->id.')')
                    .($changes ? '; filled: '.implode(', ', array_keys($changes)) : '')];
            }

            $this->relations($parsed, $ids->all(), $existing->keys()->all(), $policy, $opt, $now);

            ContactImport::whereKey($import->id)->update([
                'processed_rows' => DB::raw('processed_rows + '.count($rows)),
                'checkpoint_row' => end($rows)[0],
                'created_count' => DB::raw('created_count + '.$created),
                'updated_count' => DB::raw('updated_count + '.$updated),
                'duplicate_count' => DB::raw('duplicate_count + '.$dupes),
                'invalid_count' => DB::raw('invalid_count + '.$invalid),
            ]);
        });

        $this->appendReport($import, $report);

        return true;
    }

    private function fields(array $values, ?string $phoneCountry, $customFields, array &$report, int $line): array
    {
        $fields = [];
        foreach (['name' => 255, 'company' => 255, 'industry' => 120, 'product_interest' => 190, 'city' => 120, 'state' => 120, 'source' => 60] as $f => $max) {
            if (isset($values[$f]) && $values[$f] !== '') {
                $fields[$f] = mb_substr($values[$f], 0, $max);
            }
        }
        if (! empty($values['email'])) {
            if (filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
                $fields['email'] = mb_strtolower(mb_substr($values['email'], 0, 255));
            } else {
                $report[] = [$line, $values['phone_e164'] ?? '', 'warning', 'Email "'.mb_substr($values['email'], 0, 80).'" is not valid and was left empty'];
            }
        }
        $country = strtoupper($values['country'] ?? '');
        $fields['country'] = preg_match('/^[A-Z]{2}$/', $country) ? $country : $phoneCountry;

        $custom = [];
        foreach ($values as $target => $value) {
            if (str_starts_with($target, 'custom:') && $value !== '' && ($field = $customFields[substr($target, 7)] ?? null)) {
                $clean = CustomFieldValue::clean($field, $value, throw: false);
                if ($clean === null) {
                    $report[] = [$line, $values['phone_e164'] ?? '', 'warning', "\"$value\" is not a valid {$field->field_type} for {$field->field_label} and was skipped"];
                } else {
                    $custom[$field->id] = $clean;
                }
            }
        }
        $tags = ! empty($values['tags']) ? array_filter(array_map('trim', preg_split('/[,;|]/', $values['tags']))) : [];

        return ['fields' => $fields, 'custom' => $custom, 'tags' => array_slice(array_unique($tags), 0, 20)];
    }

    private function relations(array $parsed, array $ids, array $existingPhones, string $policy, array $opt, $now): void
    {
        $existing = array_flip($existingPhones);
        $members = [];
        $tagRows = [];
        $customRows = [];
        foreach ($parsed as $e164 => $row) {
            $id = $ids[$e164] ?? null;
            if (! $id) {
                continue;
            }
            if (! empty($opt['group_id'])) {
                $members[] = ['group_id' => $opt['group_id'], 'contact_id' => $id, 'created_at' => $now];
            }
            foreach (array_merge($opt['tag_ids'] ?? [], array_map(fn ($name) => $this->tagId($name), $row['tags'])) as $tagId) {
                $tagRows[] = ['contact_id' => $id, 'tag_id' => $tagId];
            }
            $isExisting = isset($existing[$e164]);
            if ($isExisting && $policy === 'skip') {
                continue;
            }
            foreach ($row['custom'] as $fieldId => $value) {
                $customRows[] = ['contact_id' => $id, 'custom_field_id' => $fieldId, 'value' => $value, 'created_at' => $now, 'updated_at' => $now, '_overwrite' => ! $isExisting || $policy === 'update_all'];
            }
        }
        foreach (array_chunk($members, 1000) as $b) {
            DB::table('contact_group_members')->insertOrIgnore($b);
        }
        foreach (array_chunk($tagRows, 1000) as $b) {
            DB::table('contact_tag_map')->insertOrIgnore($b);
        }
        $overwrite = array_map(fn ($r) => array_diff_key($r, ['_overwrite' => 1]), array_filter($customRows, fn ($r) => $r['_overwrite']));
        $fillEmpty = array_map(fn ($r) => array_diff_key($r, ['_overwrite' => 1]), array_filter($customRows, fn ($r) => ! $r['_overwrite']));
        foreach (array_chunk($overwrite, 500) as $b) {
            DB::table('contact_custom_values')->upsert($b, ['contact_id', 'custom_field_id'], ['value', 'updated_at']);
        }
        foreach (array_chunk($fillEmpty, 500) as $b) {
            DB::table('contact_custom_values')->insertOrIgnore($b); // only where no value exists yet
        }
    }

    private function tagId(string $name): int
    {
        $name = mb_substr($name, 0, 80);

        return $this->tagIds[mb_strtolower($name)] ??= Tag::firstOrCreate(['name' => $name])->id;
    }

    private function appendReport(ContactImport $import, array $rows): void
    {
        if (! $rows) {
            return;
        }
        $path = $import->error_report_path ?? 'imports/'.$import->id.'-report.csv';
        $disk = Storage::disk('local');
        $abs = $disk->path($path);
        $isNew = ! file_exists($abs);
        $fh = fopen($abs, 'a');
        if ($isNew) {
            fwrite($fh, "\xEF\xBB\xBF");
            fputcsv($fh, self::REPORT_HEADER, escape: '');
        }
        foreach ($rows as $r) {
            fputcsv($fh, array_map(fn ($v) => preg_match('/^[=\-@\t\r]/', (string) $v) ? "'".$v : (string) $v, $r), escape: '');
        }
        fclose($fh);
        if (! $import->error_report_path) {
            ContactImport::whereKey($import->id)->update(['error_report_path' => $path]);
            $import->error_report_path = $path;
        }
    }
}
