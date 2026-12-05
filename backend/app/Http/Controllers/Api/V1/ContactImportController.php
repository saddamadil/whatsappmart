<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ImportContactsJob;
use App\Models\ContactImport;
use App\Services\Audit\AuditLogger;
use App\Services\Contacts\ContactImportService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ContactImportController extends Controller
{
    public function __construct(private readonly ContactImportService $imports, private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        return ApiResponse::ok(ContactImport::latest()->limit(50)->get()->map(fn ($i) => $this->present($i)));
    }

    /** Step 1: upload. Returns the header row, 20 sample rows and a suggested column mapping. */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:'.config('contacts.import_max_upload_kb'), 'mimes:csv,txt,xlsx', 'extensions:csv,txt,xlsx'],
        ], ['file.mimes' => 'Upload a .csv or .xlsx file.', 'file.extensions' => 'Upload a .csv or .xlsx file.', 'file.max' => 'The file is larger than 50 MB.', 'file.uploaded' => 'The upload did not complete. Files must be 50 MB or smaller.']);

        $import = $this->imports->upload($request->file('file'));

        return ApiResponse::ok($this->present($import) + ['preview' => $this->imports->preview($import)], status: 201);
    }

    public function show(ContactImport $import): JsonResponse
    {
        $data = $this->present($import);
        if (in_array($import->status, ['uploaded', 'mapped'], true)) {
            $data['preview'] = $this->imports->preview($import);
        }

        return ApiResponse::ok($data);
    }

    /** Step 2: confirm the mapping and options; the import then runs in the background. */
    public function start(Request $request, ContactImport $import): JsonResponse
    {
        $data = $request->validate([
            'mapping' => ['required', 'array'],
            'mapping.*' => ['required', 'string'],
            'default_country' => ['nullable', 'string', 'size:2'],
            'duplicate_policy' => ['required', 'in:skip,update_empty,update_all'],
            'group_id' => ['nullable', 'integer', 'exists:contact_groups,id'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer', 'exists:tags,id'],
            'source' => ['nullable', 'string', 'max:60'],
        ]);

        $import = $this->imports->start($import, $data['mapping'], $data);

        return ApiResponse::ok($this->present($import));
    }

    public function status(ContactImport $import): JsonResponse
    {
        return ApiResponse::ok($this->present($import));
    }

    /** Re-queues a failed or stalled import; it continues after the last committed row. */
    public function resume(ContactImport $import): JsonResponse
    {
        $stalled = $import->status === 'processing' && $import->updated_at->lt(now()->subMinutes(15));
        if ($import->status !== 'failed' && ! $stalled) {
            return ApiResponse::error('Only a failed or stalled import can be resumed.', 409);
        }
        $import->update(['status' => 'queued', 'error_message' => null]);
        $this->audit->log('import.resumed', $import, metadata: ['from_row' => $import->checkpoint_row]);
        ImportContactsJob::dispatch($import->id);

        return ApiResponse::ok($this->present($import->fresh()));
    }

    public function cancel(ContactImport $import): JsonResponse
    {
        if (! in_array($import->status, ['uploaded', 'mapped', 'queued', 'processing', 'failed'], true)) {
            return ApiResponse::error('This import has already finished.', 409);
        }
        $import->update(['status' => 'cancelled']);
        $this->audit->log('import.cancelled', $import);

        return ApiResponse::ok($this->present($import));
    }

    public function report(ContactImport $import): StreamedResponse|JsonResponse
    {
        if (! $import->error_report_path || ! Storage::disk('local')->exists($import->error_report_path)) {
            return ApiResponse::error('This import has no rows to report.', 404);
        }

        return Storage::disk('local')->download($import->error_report_path, 'import-'.$import->id.'-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function present(ContactImport $i): array
    {
        return [
            'id' => $i->id,
            'file_name' => $i->original_filename,
            'file_type' => $i->file_type,
            'status' => $i->status,
            'total_rows' => $i->total_rows,
            'processed_rows' => $i->processed_rows,
            'created_count' => $i->created_count,
            'updated_count' => $i->updated_count,
            'duplicate_count' => $i->duplicate_count,
            'invalid_count' => $i->invalid_count,
            'has_report' => (bool) $i->error_report_path,
            'options' => $i->options_json,
            'error_message' => $i->error_message,
            'created_at' => $i->created_at?->toIso8601String(),
            'started_at' => $i->started_at?->toIso8601String(),
            'completed_at' => $i->completed_at?->toIso8601String(),
        ];
    }
}
