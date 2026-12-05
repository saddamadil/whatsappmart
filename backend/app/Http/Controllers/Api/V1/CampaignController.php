<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CampaignStatus;
use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\ContactGroup;
use App\Models\Segment;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Audit\AuditLogger;
use App\Services\Campaigns\AudienceBuilder;
use App\Services\Campaigns\CampaignService;
use App\Services\Campaigns\CampaignStateException;
use App\Services\Campaigns\Personalizer;
use App\Services\Campaigns\SendLimiter;
use App\Services\WhatsApp\TemplateMessageBuilder;
use App\Support\ApiResponse;
use App\Support\Csv;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CampaignController extends Controller
{
    /** List tabs and the statuses each one shows. */
    private const TABS = [
        'drafts' => ['DRAFT', 'VALIDATING', 'READY_FOR_REVIEW'],
        'active' => ['APPROVED', 'QUEUED', 'SENDING'],
        'paused' => ['PAUSED'],
        'completed' => ['COMPLETED', 'PARTIALLY_COMPLETED'],
        'failed' => ['FAILED'],
        'cancelled' => ['CANCELLED'],
    ];

    public function __construct(
        private readonly CampaignService $campaigns,
        private readonly AudienceBuilder $audience,
        private readonly Personalizer $personalizer,
        private readonly TemplateMessageBuilder $builder,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'tab' => ['nullable', 'in:all,'.implode(',', array_keys(self::TABS))],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $page = Campaign::with(['template:id,name,language,category', 'account:id,display_phone'])
            ->when(($f['tab'] ?? 'all') !== 'all', fn ($q) => $q->whereIn('status', self::TABS[$f['tab']]))
            ->when($f['q'] ?? null, fn ($q, $t) => $q->where('name', 'like', '%'.addcslashes($t, '%_\\').'%'))
            ->orderByRaw("FIELD(status, 'SENDING', 'QUEUED', 'APPROVED', 'PAUSED') DESC")
            ->orderByDesc('updated_at')
            ->paginate($f['per_page'] ?? 20);

        $byStatus = Campaign::query()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $tabs = ['all' => (int) $byStatus->sum()];
        foreach (self::TABS as $tab => $statuses) {
            $tabs[$tab] = (int) collect($statuses)->sum(fn ($s) => $byStatus[$s] ?? 0);
        }

        return ApiResponse::ok(
            collect($page->items())->map(fn (Campaign $c) => $this->summary($c)),
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage(), 'tabs' => $tabs],
        );
    }

    /** Everything the wizard needs to offer: numbers, approved templates, segments, groups, fields. */
    public function options(): JsonResponse
    {
        $accounts = WhatsAppAccount::where('connection_status', 'connected')->orderBy('id')->get();

        return ApiResponse::ok([
            'accounts' => $accounts->map(fn ($a) => ['id' => $a->id, 'display_phone' => $a->display_phone, 'verified_name' => $a->verified_name]),
            'templates' => WhatsAppTemplate::whereIn('whatsapp_account_id', $accounts->pluck('id'))->where('status', 'APPROVED')
                ->orderBy('name')->get()->map(fn ($t) => $this->templateInfo($t)),
            'segments' => Segment::orderBy('name')->get(['id', 'name', 'last_count']),
            'groups' => ContactGroup::withCount(['contacts as member_count' => fn ($q) => $q->where('contacts.status', '!=', 'archived')])->orderBy('name')->get(['id', 'name']),
            'sources' => $this->personalizer->sources(),
            'exclude_us_marketing' => (bool) config('whatsapp.exclude_us_marketing'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $account = WhatsAppAccount::where('connection_status', 'connected')->orderBy('id')->first();
        $campaign = Campaign::create($data + [
            'status' => CampaignStatus::Draft, 'whatsapp_account_id' => $account?->id, 'created_by' => $request->user()?->id,
        ]);
        $this->audit->log('campaign.created', $campaign);

        return ApiResponse::ok($this->detail($campaign->fresh()), status: 201);
    }

    public function show(Campaign $campaign): JsonResponse
    {
        return ApiResponse::ok($this->detail($campaign));
    }

    /** Saves wizard steps. Changing audience, template or values sends a reviewed campaign back to draft. */
    public function update(Request $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:1000'],
            'whatsapp_account_id' => ['sometimes', 'nullable', 'integer', 'exists:whatsapp_accounts,id'],
            'audience' => ['sometimes', 'nullable', 'array'],
            'audience.segment_id' => ['nullable', 'integer'],
            'audience.group_ids' => ['nullable', 'array', 'max:50'],
            'audience.group_ids.*' => ['integer'],
            'audience.rules' => ['nullable', 'array'],
            'template_id' => ['sometimes', 'nullable', 'integer', 'exists:whatsapp_templates,id'],
            'variable_mapping' => ['sometimes', 'nullable', 'array'],
            'media' => ['sometimes', 'nullable', 'array'],
            'media.link' => ['nullable', 'string', 'max:2000'],
            'media.id' => ['nullable', 'string', 'max:100'],
        ]);
        $meaningful = array_intersect_key($data, array_flip(['whatsapp_account_id', 'audience', 'template_id', 'variable_mapping', 'media']));
        if ($meaningful && ! $campaign->status->isEditable()) {
            return ApiResponse::error('Only a draft can be changed. Duplicate this campaign to send it again with changes.', 409);
        }

        $changes = array_intersect_key($data, ['name' => 1, 'description' => 1, 'whatsapp_account_id' => 1, 'template_id' => 1]);
        if (array_key_exists('audience', $data)) {
            $a = $data['audience'] ?? [];
            $changes['audience_json'] = [
                'segment_id' => $a['segment_id'] ?? null,
                'group_ids' => array_values(array_unique(array_map('intval', $a['group_ids'] ?? []))),
                'rules' => ! empty($a['rules']['rules']) ? $a['rules'] : null,
            ];
        }
        if (array_key_exists('variable_mapping', $data)) {
            $changes['variable_mapping_json'] = $data['variable_mapping'];
        }
        if (array_key_exists('media', $data)) {
            $changes['media_json'] = array_filter($data['media'] ?? [], fn ($v) => $v !== null && $v !== '') ?: null;
        }
        if (isset($changes['template_id']) && $changes['template_id'] !== $campaign->template_id) {
            $template = WhatsAppTemplate::find($changes['template_id']);
            if ($template && $template->whatsapp_account_id) {
                $changes['whatsapp_account_id'] = $template->whatsapp_account_id;
            }
            if (! array_key_exists('variable_mapping_json', $changes)) {
                $changes['variable_mapping_json'] = null; // a different template has different variables
            }
        }

        $before = $this->fingerprint($campaign);
        $campaign->fill($changes);
        if ($meaningful && $campaign->status === CampaignStatus::ReadyForReview && $this->fingerprint($campaign) !== $before) {
            $this->campaigns->transition($campaign, CampaignStatus::Draft, ['validated_at' => null]);
        }
        $campaign->save();

        return ApiResponse::ok($this->detail($campaign->fresh()));
    }

    public function destroy(Campaign $campaign): JsonResponse
    {
        if ($campaign->launch_idempotency_key !== null || ! in_array($campaign->status, [CampaignStatus::Draft, CampaignStatus::ReadyForReview, CampaignStatus::Cancelled], true)) {
            return ApiResponse::error('Only campaigns that were never launched can be deleted. Launched campaigns are kept for reporting.', 409);
        }
        $this->audit->log('campaign.deleted', $campaign, metadata: ['name' => $campaign->name]);
        $campaign->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    /** Copy of the setup as a new draft, for sending again. */
    public function duplicate(Request $request, Campaign $campaign): JsonResponse
    {
        $copy = Campaign::create([
            'name' => mb_substr('Copy of '.$campaign->name, 0, 190), 'description' => $campaign->description,
            'template_id' => $campaign->template_id, 'whatsapp_account_id' => $campaign->whatsapp_account_id,
            'audience_json' => $campaign->audience_json, 'variable_mapping_json' => $campaign->variable_mapping_json,
            'media_json' => $campaign->media_json, 'status' => CampaignStatus::Draft, 'created_by' => $request->user()?->id,
        ]);
        $this->audit->log('campaign.duplicated', $copy, metadata: ['from' => $campaign->id]);

        return ApiResponse::ok($this->detail($copy->fresh()), status: 201);
    }

    /** Step 1: audience counts and a sample, without changing the campaign. */
    public function audiencePreview(Request $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validate(['audience' => ['required', 'array']]);
        $a = $data['audience'];
        $audience = ['segment_id' => $a['segment_id'] ?? null, 'group_ids' => $a['group_ids'] ?? [], 'rules' => $a['rules'] ?? null];
        $errors = $this->audience->validate($audience);
        if ($errors) {
            throw ValidationException::withMessages(['audience' => $errors]);
        }
        $template = $campaign->template;
        $counts = $this->audience->breakdown($audience, $template);
        $sample = $this->audience->withReason($this->audience->query($audience), $template)
            ->selectRaw('contacts.id, contacts.name, contacts.phone_e164, contacts.company, contacts.country, '.$this->audience->reasonSql($template).' as skip_reason')
            ->orderBy('contacts.id')->limit(10)->get()
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone_e164, 'company' => $c->company, 'country' => $c->country, 'skip_reason' => $c->skip_reason]);

        return ApiResponse::ok($counts + ['reason_labels' => AudienceBuilder::REASONS, 'sample' => $sample]);
    }

    /** Step 4: run every check. A campaign without blocking problems becomes ready for review. */
    public function preview(Campaign $campaign): JsonResponse
    {
        return $this->guard(fn () => ApiResponse::ok(['review' => $this->campaigns->validate($campaign)] + ['campaign' => $this->detail($campaign->fresh())]));
    }

    public function launch(Request $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'confirm' => ['required', 'accepted'],
            'confirmed_count' => ['required', 'integer', 'min:1'],
        ], ['confirm.accepted' => 'Tick the confirmation box to launch.']);

        return $this->guard(function () use ($data, $campaign, $request) {
            $c = $this->campaigns->launch($campaign, $data['idempotency_key'], (int) $data['confirmed_count'], $request->user()?->id);

            return ApiResponse::ok($this->detail($c->fresh()), status: 202);
        });
    }

    public function pause(Campaign $campaign): JsonResponse
    {
        return $this->guard(fn () => ApiResponse::ok($this->detail($this->campaigns->pause($campaign)->fresh())));
    }

    public function resume(Campaign $campaign): JsonResponse
    {
        return $this->guard(fn () => ApiResponse::ok($this->detail($this->campaigns->resume($campaign)->fresh())));
    }

    public function cancel(Campaign $campaign): JsonResponse
    {
        return $this->guard(fn () => ApiResponse::ok($this->detail($this->campaigns->cancel($campaign)->fresh())));
    }

    /** Progress and outcome: recipients by status, skip reasons, top errors, delivery rates. */
    public function report(Campaign $campaign): JsonResponse
    {
        $byStatus = $campaign->recipients()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $skips = $campaign->recipients()->where('status', 'skipped')->selectRaw('skip_reason, COUNT(*) as n')->groupBy('skip_reason')->pluck('n', 'skip_reason')->map(fn ($n) => (int) $n);
        $errors = $campaign->recipients()->whereNotNull('error_code')->whereIn('status', ['failed'])
            ->selectRaw('error_code, MAX(error_message) as message, COUNT(*) as n')->groupBy('error_code')->orderByDesc('n')->limit(10)->get()
            ->map(fn ($e) => ['code' => $e->error_code, 'message' => $e->message, 'count' => (int) $e->n]);
        $submitted = max(0, (int) $campaign->submitted_count);
        $pct = fn (int $n, int $of) => $of > 0 ? round($n * 100 / $of, 1) : null;

        $perMinute = DB::table('campaign_recipients')->where('campaign_id', $campaign->id)->whereNotNull('submitted_at')
            ->where('submitted_at', '>=', now()->subMinutes(60))
            ->selectRaw("DATE_FORMAT(submitted_at, '%Y-%m-%dT%H:%i:00Z') as minute, COUNT(*) as n")->groupBy('minute')->orderBy('minute')
            ->pluck('n', 'minute')->map(fn ($n) => (int) $n);

        return ApiResponse::ok([
            'campaign' => $this->summary($campaign),
            'recipients_by_status' => $byStatus,
            'skip_reasons' => $skips,
            'reason_labels' => AudienceBuilder::REASONS + ['missing_variable' => 'Missing personalization value'],
            'errors' => $errors,
            'rates' => [
                'delivered' => $pct((int) $campaign->delivered_count, $submitted),
                'read' => $pct((int) $campaign->read_count, $submitted),
                'replied' => $pct((int) $campaign->reply_count, $submitted),
                'opted_out' => $pct((int) $campaign->opt_out_count, $submitted),
            ],
            'sent_per_minute' => $perMinute,
            'capacity' => $this->capacity($campaign),
        ]);
    }

    public function recipients(Request $request, Campaign $campaign): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', 'in:pending,skipped,queued,sending,submitted,delivered,read,failed,cancelled'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $page = DB::table('campaign_recipients as r')->join('contacts as c', 'c.id', '=', 'r.contact_id')
            ->where('r.campaign_id', $campaign->id)
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('r.status', $s))
            ->when($f['q'] ?? null, function ($q, $t) {
                $like = '%'.addcslashes($t, '%_\\').'%';
                $q->where(fn ($w) => $w->where('c.name', 'like', $like)->orWhere('r.phone_e164', 'like', $like));
            })
            ->orderBy('r.id')
            ->select('r.id', 'r.contact_id', 'c.name', 'r.phone_e164', 'r.status', 'r.skip_reason', 'r.error_code', 'r.error_message', 'r.attempts', 'r.submitted_at', 'r.replied_at', 'r.updated_at')
            ->paginate(25);

        // Stored in UTC; send ISO 8601 with the offset so the browser shows local time.
        $iso = fn ($v) => $v ? Carbon::parse($v, 'UTC')->toIso8601String() : null;
        $labels = AudienceBuilder::REASONS + ['missing_variable' => 'Missing personalization value'];
        $items = array_map(fn ($r) => array_merge((array) $r, [
            'submitted_at' => $iso($r->submitted_at), 'replied_at' => $iso($r->replied_at), 'updated_at' => $iso($r->updated_at),
            'skip_label' => $r->skip_reason ? ($labels[$r->skip_reason] ?? $r->skip_reason) : null,
        ]), $page->items());

        return ApiResponse::ok($items, ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => 25]);
    }

    /** Recipients and outcomes as CSV. Contains phone numbers: password re-confirmation required, audited. */
    public function export(Campaign $campaign): StreamedResponse
    {
        $this->audit->log('campaign.exported', $campaign, metadata: ['recipients' => $campaign->recipients()->count()]);
        $labels = AudienceBuilder::REASONS + ['missing_variable' => 'Missing personalization value'];
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($campaign->name)), '-') ?: 'campaign';

        return Csv::download("campaign-{$campaign->id}-{$slug}.csv", [
            'phone', 'name', 'status', 'left_out_reason', 'sent_utc', 'delivered_utc', 'read_utc', 'replied_utc', 'error_code', 'error', 'attempts',
        ], function ($write) use ($campaign, $labels) {
            DB::table('campaign_recipients as r')->join('contacts as c', 'c.id', '=', 'r.contact_id')
                ->leftJoin('messages as m', 'm.id', '=', 'r.message_id')
                ->where('r.campaign_id', $campaign->id)
                ->select('r.id', 'r.phone_e164', 'c.name', 'r.status', 'r.skip_reason', 'r.submitted_at', 'm.delivered_at', 'm.read_at', 'r.replied_at', 'r.error_code', 'r.error_message', 'r.attempts')
                ->chunkById(2000, function ($rows) use ($write, $labels) {
                    foreach ($rows as $r) {
                        $write([$r->phone_e164, $r->name, $r->status, $r->skip_reason ? ($labels[$r->skip_reason] ?? $r->skip_reason) : '',
                            $r->submitted_at, $r->delivered_at, $r->read_at, $r->replied_at, $r->error_code, $r->error_message, $r->attempts]);
                    }
                }, 'r.id', 'id');
        });
    }

    // ------------------------------------------------------------------------

    /** Live 24-hour capacity for the campaign's number, so the monitor can explain a wait. */
    private function capacity(Campaign $campaign): ?array
    {
        $account = $campaign->account;
        if (! $account) {
            return null;
        }
        $limit = $account->dailyRecipientLimit();
        $used = app(SendLimiter::class)->usedInWindow($account);
        $waiting = $campaign->status === CampaignStatus::Sending && $limit !== null && $limit > 0 && $used >= $limit
            && $campaign->recipients()->where('status', 'queued')->exists();

        return ['limit' => $limit, 'used_24h' => $used, 'available' => $limit === null ? null : max(0, $limit - $used), 'waiting_for_capacity' => $waiting, 'throughput_mps' => (int) $account->throughput_mps];
    }

    /** What the review depends on, normalized (MySQL reorders JSON keys, so raw comparison is unreliable). */
    private function fingerprint(Campaign $c): string
    {
        $norm = function ($v) use (&$norm) {
            if (! is_array($v)) {
                return $v;
            }
            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map($norm, $v);
        };

        return json_encode($norm([
            $c->whatsapp_account_id, $c->template_id, $c->audience_json, $c->variable_mapping_json, $c->media_json,
        ]));
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (CampaignStateException $e) {
            $errors = $e->report ? ['review' => $e->report] : [];

            return response()->json(['message' => $e->getMessage()] + $errors, $e->status);
        }
    }

    private function summary(Campaign $c): array
    {
        // Processed = went through a batch and reached a final state (snapshot skips never enter a batch).
        $done = $c->audience_snapshot_at === null ? 0 : DB::table('campaign_recipients')->where('campaign_id', $c->id)
            ->whereNotNull('batch_id')->whereNotIn('status', ['pending', 'queued', 'sending'])->count();

        return [
            'id' => $c->id, 'name' => $c->name, 'description' => $c->description, 'status' => $c->status->value,
            'pause_reason' => $c->pause_reason, 'is_mock' => (bool) $c->is_mock,
            'template' => $c->template ? ['id' => $c->template->id, 'name' => $c->template->name, 'language' => $c->template->language, 'category' => $c->template->category] : null,
            'account' => $c->account ? ['id' => $c->account->id, 'display_phone' => $c->account->display_phone] : null,
            'counts' => [
                'recipients' => (int) $c->recipient_count, 'submitted' => (int) $c->submitted_count, 'delivered' => (int) $c->delivered_count,
                'read' => (int) $c->read_count, 'failed' => (int) $c->failed_count, 'skipped' => (int) $c->skipped_count,
                'replies' => (int) $c->reply_count, 'opt_outs' => (int) $c->opt_out_count,
            ],
            'processed' => $done,
            'progress' => $c->recipient_count > 0 ? min(100, round($done * 100 / $c->recipient_count, 1)) : ($c->status->isTerminal() ? 100 : 0),
            'eligible_at_review' => $c->validation_json['counts']['eligible'] ?? null,
            'created_at' => $c->created_at?->toIso8601String(), 'updated_at' => $c->updated_at?->toIso8601String(),
            'started_at' => $c->started_at?->toIso8601String(), 'completed_at' => $c->completed_at?->toIso8601String(),
            'cancelled_at' => $c->cancelled_at?->toIso8601String(), 'paused_at' => $c->paused_at?->toIso8601String(),
        ];
    }

    private function detail(Campaign $c): array
    {
        $c->loadMissing(['template', 'account']);

        return $this->summary($c) + [
            'whatsapp_account_id' => $c->whatsapp_account_id,
            'template_id' => $c->template_id,
            'template_detail' => $c->template ? $this->templateInfo($c->template) : null,
            'audience' => $c->audience_json ?? ['segment_id' => null, 'group_ids' => [], 'rules' => null],
            'variable_mapping' => $c->variable_mapping_json ?? (object) [],
            'media' => $c->media_json ?? (object) [],
            'review' => $c->validation_json,
            'validated_at' => $c->validated_at?->toIso8601String(),
            'editable' => $c->status->isEditable(),
            'launched' => $c->launch_idempotency_key !== null,
            'audience_snapshot_at' => $c->audience_snapshot_at?->toIso8601String(),
        ];
    }

    private function templateInfo(WhatsAppTemplate $t): array
    {
        return [
            'id' => $t->id, 'whatsapp_account_id' => $t->whatsapp_account_id, 'name' => $t->name, 'language' => $t->language,
            'category' => $t->category, 'status' => $t->status, 'quality' => $t->quality_status,
            'components' => $t->components_json, 'requirements' => $this->builder->requirements($t),
            'slots' => $this->personalizer->slots($t),
        ];
    }
}
