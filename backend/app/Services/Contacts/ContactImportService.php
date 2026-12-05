<?php

namespace App\Services\Contacts;

use App\Jobs\ImportContactsJob;
use App\Models\ContactImport;
use App\Models\CustomField;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ContactImportService
{
    /** Header words that suggest each field, checked in order. */
    private const GUESSES = [
        'phone_e164' => ['whatsapp', 'mobile', 'phone', 'cell', 'msisdn', 'number', 'tel', 'contact no'],
        'email' => ['email', 'e-mail', 'mail'],
        'name' => ['full name', 'name', 'customer', 'contact'],
        'company' => ['company', 'business', 'organization', 'organisation', 'firm'],
        'industry' => ['industry', 'sector', 'vertical'],
        'product_interest' => ['product', 'interest', 'service'],
        'city' => ['city', 'town'],
        'state' => ['state', 'province', 'region'],
        'country' => ['country'],
        'source' => ['source', 'channel', 'origin'],
        'tags' => ['tags', 'tag', 'labels'],
    ];

    public function __construct(private readonly SpreadsheetReader $reader, private readonly AuditLogger $audit) {}

    public function upload(UploadedFile $file): ContactImport
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $type = $ext === 'xlsx' ? 'xlsx' : 'csv';
        $path = $file->storeAs('imports', Str::uuid().'.'.$type, 'local');

        $import = ContactImport::create([
            'user_id' => auth()->id(),
            'original_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
            'stored_path' => $path,
            'file_type' => $type,
            'status' => 'uploaded',
        ]);

        try {
            if ($this->reader->headers($this->absolutePath($import), $type) === []) {
                throw ValidationException::withMessages(['file' => 'The file is empty.']);
            }
        } catch (ValidationException $e) {
            $this->discard($import);
            throw $e;
        } catch (\Throwable) {
            $this->discard($import);
            throw ValidationException::withMessages(['file' => 'The file could not be read. Save it as .xlsx or UTF-8 .csv and try again.']);
        }

        $this->audit->log('import.uploaded', $import, metadata: ['file' => $import->original_filename]);

        return $import;
    }

    /** Header row, the first 20 data rows and a suggested mapping, for the mapping screen. */
    public function preview(ContactImport $import): array
    {
        $path = $this->absolutePath($import);
        $headers = $this->reader->headers($path, $import->file_type);
        $sample = [];
        foreach ($this->reader->rows($path, $import->file_type) as [$n, $cells]) {
            $sample[] = array_pad($cells, count($headers), '');
            if (count($sample) >= 20) {
                break;
            }
        }

        return ['headers' => $headers, 'sample' => $sample, 'suggested_mapping' => $this->suggest($headers)];
    }

    /**
     * @param  array<int|string, string>  $mapping  column index => target (field name, "custom:<key>" or "ignore")
     */
    public function start(ContactImport $import, array $mapping, array $options): ContactImport
    {
        if (! in_array($import->status, ['uploaded', 'mapped'], true)) {
            throw ValidationException::withMessages(['import' => 'This import has already been started.']);
        }

        $customKeys = CustomField::pluck('field_key')->map(fn ($k) => "custom:$k")->all();
        $allowed = array_merge(config('contacts.importable_fields'), $customKeys, ['ignore']);
        $clean = [];
        foreach ($mapping as $col => $target) {
            if (! in_array($target, $allowed, true)) {
                throw ValidationException::withMessages(["mapping.$col" => "\"$target\" is not a field you can import into."]);
            }
            if ($target !== 'ignore') {
                $clean[(int) $col] = $target;
            }
        }
        $counts = array_count_values($clean);
        if (($counts['phone_e164'] ?? 0) !== 1) {
            throw ValidationException::withMessages(['mapping' => 'Choose exactly one column as the phone number.']);
        }
        foreach ($counts as $target => $n) {
            if ($n > 1) {
                throw ValidationException::withMessages(['mapping' => "Two columns are mapped to \"$target\". Map each field once."]);
            }
        }

        $import->update([
            'mapping_json' => $clean,
            'options_json' => [
                'default_country' => strtoupper($options['default_country'] ?? config('contacts.default_region')),
                'duplicate_policy' => $options['duplicate_policy'] ?? 'skip',
                'group_id' => $options['group_id'] ?? null,
                'tag_ids' => array_values($options['tag_ids'] ?? []),
                'source' => $options['source'] ?? 'import',
            ],
            'status' => 'queued',
        ]);

        $this->audit->log('import.started', $import, metadata: ['options' => $import->options_json]);
        ImportContactsJob::dispatch($import->id);

        return $import->fresh();
    }

    public function absolutePath(ContactImport $import): string
    {
        return Storage::disk('local')->path($import->stored_path);
    }

    private function discard(ContactImport $import): void
    {
        Storage::disk('local')->delete($import->stored_path);
        $import->delete();
    }

    /** @return array<int, string> */
    private function suggest(array $headers): array
    {
        $custom = CustomField::all(['field_key', 'field_label']);
        $used = [];
        $mapping = [];
        foreach ($headers as $i => $header) {
            $h = mb_strtolower(trim($header));
            $target = 'ignore';
            foreach ($custom as $f) {
                if ($h === mb_strtolower($f->field_key) || $h === mb_strtolower($f->field_label)) {
                    $target = "custom:{$f->field_key}";
                }
            }
            if ($target === 'ignore') {
                foreach (self::GUESSES as $field => $words) {
                    if (isset($used[$field])) {
                        continue;
                    }
                    foreach ($words as $w) {
                        if ($h === $w || str_contains($h, $w)) {
                            $target = $field;
                            break 2;
                        }
                    }
                }
            }
            if ($target !== 'ignore') {
                $used[$target] = true;
            }
            $mapping[$i] = $target;
        }

        return $mapping;
    }
}
