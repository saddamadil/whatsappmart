<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CampaignStatus;
use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\ContactGroup;
use App\Models\Segment;
use App\Models\Tag;
use App\Services\Audit\AuditLogger;
use App\Services\Campaigns\AudienceBuilder;
use App\Services\Segmentation\SegmentCompiler;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SegmentController extends Controller
{
    public function __construct(
        private readonly SegmentCompiler $compiler,
        private readonly AudienceBuilder $audience,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): JsonResponse
    {
        $used = $this->segmentsInUse();

        return ApiResponse::ok(Segment::orderBy('name')->get()->map(fn (Segment $s) => $this->present($s) + ['in_use' => in_array($s->id, $used, true)]));
    }

    /** Fields, operators and choices for the rule builder. */
    public function fields(): JsonResponse
    {
        $distinct = fn (string $col) => DB::table('contacts')->whereNotNull($col)->where($col, '!=', '')
            ->where('status', '!=', 'archived')->distinct()->orderBy($col)->limit(200)->pluck($col);

        return ApiResponse::ok([
            'fields' => $this->compiler->fields(),
            'groups' => ContactGroup::orderBy('name')->get(['id', 'name']),
            'tags' => Tag::orderBy('name')->get(['id', 'name']),
            'suggestions' => [
                'country' => $distinct('country'), 'state' => $distinct('state'), 'city' => $distinct('city'),
                'industry' => $distinct('industry'), 'source' => $distinct('source'), 'product_interest' => $distinct('product_interest'),
            ],
        ]);
    }

    public function show(Segment $segment): JsonResponse
    {
        return ApiResponse::ok($this->present($segment) + ['description_text' => $this->compiler->describe($segment->definition_json)]);
    }

    /** Count and sample for a rule tree (unsaved or saved). Eligibility is always applied on top. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate(['definition' => ['required', 'array'], 'segment_id' => ['nullable', 'integer']]);
        $this->assertValid($data['definition']);

        $audience = ['rules' => $data['definition']];
        $counts = $this->audience->breakdown($audience);
        $sample = $this->audience->withReason($this->audience->query($audience))
            ->selectRaw('contacts.id, contacts.name, contacts.phone_e164, contacts.company, contacts.city, contacts.country, contacts.consent_status, '.$this->audience->reasonSql().' as skip_reason')
            ->orderBy('contacts.id')->limit(20)->get()
            ->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone_e164, 'company' => $c->company, 'city' => $c->city,
                'country' => $c->country, 'consent' => $c->consent_status, 'skip_reason' => $c->skip_reason,
            ]);

        if (! empty($data['segment_id']) && ($segment = Segment::find($data['segment_id'])) && $segment->definition_json == $data['definition']) {
            $segment->forceFill(['last_count' => $counts['eligible'], 'last_counted_at' => now()])->save();
        }

        return ApiResponse::ok($counts + ['reason_labels' => AudienceBuilder::REASONS, 'sample' => $sample, 'description' => $this->compiler->describe($data['definition'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:segments,name'],
            'description' => ['nullable', 'string', 'max:1000'],
            'definition' => ['required', 'array'],
        ]);
        $this->assertValid($data['definition']);
        $counts = $this->audience->breakdown(['rules' => $data['definition']]);
        $segment = Segment::create([
            'name' => $data['name'], 'description' => $data['description'] ?? null, 'definition_json' => $data['definition'],
            'last_count' => $counts['eligible'], 'last_counted_at' => now(), 'created_by' => $request->user()?->id,
        ]);
        $this->audit->log('segment.created', $segment, metadata: ['rules' => $this->compiler->describe($data['definition'])]);

        return ApiResponse::ok($this->present($segment), status: 201);
    }

    public function update(Request $request, Segment $segment): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120', Rule::unique('segments', 'name')->ignore($segment->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'definition' => ['sometimes', 'array'],
        ]);
        $changes = array_intersect_key($data, ['name' => 1, 'description' => 1]);
        if (isset($data['definition'])) {
            $this->assertValid($data['definition']);
            $counts = $this->audience->breakdown(['rules' => $data['definition']]);
            $changes += ['definition_json' => $data['definition'], 'last_count' => $counts['eligible'], 'last_counted_at' => now()];
        }
        $segment->update($changes);
        $this->audit->log('segment.updated', $segment, metadata: ['rules' => $this->compiler->describe($segment->definition_json)]);

        return ApiResponse::ok($this->present($segment));
    }

    public function destroy(Segment $segment): JsonResponse
    {
        if (in_array($segment->id, $this->segmentsInUse(), true)) {
            return ApiResponse::error('A campaign that has not finished uses this segment. Change or cancel that campaign first.', 409);
        }
        $this->audit->log('segment.deleted', $segment, metadata: ['name' => $segment->name]);
        $segment->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    private function assertValid(array $definition): void
    {
        $errors = $this->compiler->validate($definition);
        if ($errors) {
            throw ValidationException::withMessages(['definition' => $errors]);
        }
    }

    /** Segment ids referenced by campaigns that are not finished. */
    private function segmentsInUse(): array
    {
        $open = array_map(fn ($s) => $s->value, array_filter(CampaignStatus::cases(), fn ($s) => ! $s->isTerminal()));

        return Campaign::whereIn('status', $open)->get(['audience_json'])
            ->map(fn ($c) => (int) ($c->audience_json['segment_id'] ?? 0))->filter()->unique()->values()->all();
    }

    private function present(Segment $s): array
    {
        return [
            'id' => $s->id, 'name' => $s->name, 'description' => $s->description, 'definition' => $s->definition_json,
            'last_count' => $s->last_count, 'last_counted_at' => $s->last_counted_at?->toIso8601String(),
            'summary' => $this->compiler->describe($s->definition_json ?? []),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }
}
