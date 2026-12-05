<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ContactStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Contacts\ContactRequest;
use App\Http\Resources\ContactResource;
use App\Models\Contact;
use App\Models\Suppression;
use App\Services\Audit\AuditLogger;
use App\Services\Contacts\ContactQuery;
use App\Services\Contacts\ContactService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContactController extends Controller
{
    public function __construct(private readonly ContactService $contacts, private readonly AuditLogger $audit) {}

    /** Server-side search, filtering, sorting and pagination: the browser never receives the full list. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(ContactQuery::rules() + [
            'sort' => ['nullable', 'in:created_at,-created_at,name,-name,last_interaction_at,-last_interaction_at'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $sort = $filters['sort'] ?? '-created_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';

        $page = ContactQuery::build($filters)
            ->select('contacts.*')
            ->selectRaw('EXISTS(SELECT 1 FROM suppression_list s WHERE s.phone_e164 = contacts.phone_e164) AS is_suppressed')
            ->with(['tags:id,name,color'])
            ->orderBy('contacts.'.ltrim($sort, '-'), $direction)
            ->orderBy('contacts.id', $direction)
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::ok(ContactResource::collection($page->items()), [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    /** Values for filter dropdowns (countries and sources in use), with counts. */
    public function facets(): JsonResponse
    {
        $facet = fn (string $col) => DB::table('contacts')->where('status', '!=', 'archived')->whereNotNull($col)
            ->select($col.' as value', DB::raw('COUNT(*) as count'))->groupBy($col)->orderByDesc('count')->limit(100)->get();

        return ApiResponse::ok(['countries' => $facet('country'), 'sources' => $facet('source')]);
    }

    public function store(ContactRequest $request): JsonResponse
    {
        $contact = $this->contacts->create($request->validated());

        return ApiResponse::ok($this->detail($contact), status: 201);
    }

    public function show(Contact $contact): JsonResponse
    {
        return ApiResponse::ok($this->detail($contact));
    }

    public function update(ContactRequest $request, Contact $contact): JsonResponse
    {
        $contact = $this->contacts->update($contact, $request->validated());

        return ApiResponse::ok($this->detail($contact));
    }

    /**
     * Archives by default. ?permanent=1 deletes for good, and only when the contact has no
     * campaign or message history (that history is protected by foreign keys).
     */
    public function destroy(Request $request, Contact $contact): JsonResponse
    {
        if ($request->boolean('permanent')) {
            $hasHistory = DB::table('campaign_recipients')->where('contact_id', $contact->id)->exists()
                || DB::table('messages')->where('contact_id', $contact->id)->exists();
            if ($hasHistory) {
                return ApiResponse::error('This contact has campaign or message history, so it can only be archived.', 409);
            }
            $this->audit->log('contact.deleted', $contact, metadata: ['phone' => $contact->phone_e164]);
            $contact->delete();

            return ApiResponse::ok(['deleted' => true]);
        }

        $contact->forceFill(['status' => ContactStatus::Archived])->save();
        $this->audit->log('contact.archived', $contact);

        return ApiResponse::ok($this->detail($contact));
    }

    private function detail(Contact $contact): array
    {
        $contact->load(['groups:id,name', 'tags:id,name,color', 'customValues.field', 'consents']);
        $suppression = Suppression::where('phone_e164', $contact->phone_e164)->first();
        $contact->setAttribute('is_suppressed', (bool) $suppression);

        return (new ContactResource($contact))->resolve() + [
            'custom_fields' => $contact->customValues->mapWithKeys(fn ($v) => [$v->field->field_key => $v->value]),
            'suppression' => $suppression ? ['reason' => $suppression->reason, 'source' => $suppression->source, 'suppressed_at' => $suppression->suppressed_at?->toIso8601String()] : null,
            'consents' => $contact->consents->map(fn ($c) => [
                'id' => $c->id,
                'status' => $c->consent_status->value,
                'source' => $c->consent_source,
                'text' => $c->consent_text,
                'evidence' => $c->evidence_reference,
                'captured_at' => $c->captured_at?->toIso8601String(),
                'revoked_at' => $c->revoked_at?->toIso8601String(),
            ])->values(),
            'import_id' => $contact->import_id,
        ];
    }
}
