<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Suppression;
use App\Services\Audit\AuditLogger;
use App\Services\Contacts\PhoneNormalizer;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Numbers that must never receive campaign messages, whatever their consent or segment. */
class SuppressionController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly PhoneNormalizer $phones) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:40'], 'reason' => ['nullable', 'string', 'max:40'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:100']]);
        $page = Suppression::query()
            ->when($f['q'] ?? null, fn ($q, $term) => $q->where('phone_e164', 'like', '%'.preg_replace('/\D/', '', $term).'%'))
            ->when($f['reason'] ?? null, fn ($q, $r) => $q->where('reason', $r))
            ->orderByDesc('suppressed_at')
            ->paginate($f['per_page'] ?? 25);

        $contacts = Contact::whereIn('phone_e164', collect($page->items())->pluck('phone_e164'))->pluck('id', 'phone_e164');

        return ApiResponse::ok(collect($page->items())->map(fn ($s) => [
            'id' => $s->id, 'phone' => $s->phone_e164, 'reason' => $s->reason, 'source' => $s->source,
            'suppressed_at' => $s->suppressed_at?->toIso8601String(), 'contact_id' => $contacts[$s->phone_e164] ?? null,
        ]), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:40'],
            'region' => ['nullable', 'string', 'size:2'],
            'reason' => ['required', 'in:opt_out,complaint,bounced,invalid,manual'],
            'source' => ['nullable', 'string', 'max:60'],
        ]);
        $phone = $this->phones->normalize($data['phone'], $data['region'] ?? null);
        if (! $phone['ok']) {
            return ApiResponse::error(PhoneNormalizer::reasonLabel($phone['reason']).'.', 422, ['phone' => [PhoneNormalizer::reasonLabel($phone['reason']).'.']]);
        }

        $row = Suppression::firstOrCreate(['phone_e164' => $phone['e164']], [
            'reason' => $data['reason'], 'source' => $data['source'] ?? 'manual', 'suppressed_at' => now(),
        ]);
        $this->audit->log('suppression.added', $row, metadata: ['phone' => $row->phone_e164, 'reason' => $row->reason]);

        return ApiResponse::ok(['id' => $row->id, 'phone' => $row->phone_e164, 'reason' => $row->reason, 'already_listed' => ! $row->wasRecentlyCreated], status: $row->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Removing an opt-out suppression does NOT re-subscribe anyone: the contact stays opted out
     * until a new, evidenced opt-in is recorded.
     */
    public function destroy(Suppression $suppression): JsonResponse
    {
        $this->audit->log('suppression.removed', $suppression, metadata: ['phone' => $suppression->phone_e164, 'reason' => $suppression->reason]);
        $suppression->delete();

        return ApiResponse::ok(['deleted' => true]);
    }
}
