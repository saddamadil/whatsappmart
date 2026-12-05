<?php

namespace App\Services\Campaigns;

use App\Models\Contact;
use App\Models\Segment;
use App\Models\WhatsAppTemplate;
use App\Services\Segmentation\SegmentCompiler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Resolves a campaign audience (saved segment, groups, extra rules) to contacts and explains
 * who will be skipped and why. Eligibility is fixed here and no rule can override it:
 * active number, opted in, not on the suppression list (and, for marketing templates, not a +1
 * number while Meta's US marketing pause is on).
 *
 * Audience shape: {"segment_id": 3, "group_ids": [1, 2], "rules": {match, rules}}
 * The parts are combined with AND; several groups mean "in any of these groups".
 */
class AudienceBuilder
{
    /** Skip reasons in the order they are checked; the first that applies is recorded. */
    public const REASONS = [
        'invalid' => 'Invalid number',
        'suppressed' => 'On the suppression list',
        'opted_out' => 'Opted out',
        'no_consent' => 'No recorded opt-in',
        'us_marketing_pause' => 'US number (Meta pauses marketing to +1)',
    ];

    public function __construct(private readonly SegmentCompiler $compiler) {}

    /** @return list<string> */
    public function validate(?array $audience): array
    {
        $audience ??= [];
        $segmentId = $audience['segment_id'] ?? null;
        $groups = array_filter((array) ($audience['group_ids'] ?? []));
        $rules = $audience['rules'] ?? null;
        $hasRules = is_array($rules) && ! empty($rules['rules']);

        if (! $segmentId && ! $groups && ! $hasRules) {
            return ['Choose a segment, a group or add a filter.'];
        }
        $errors = [];
        if ($segmentId && ! Segment::whereKey($segmentId)->exists()) {
            $errors[] = 'The selected segment no longer exists.';
        }
        if ($groups && DB::table('contact_groups')->whereIn('id', $groups)->count() !== count(array_unique($groups))) {
            $errors[] = 'One of the selected groups no longer exists.';
        }
        if ($hasRules) {
            $errors = array_merge($errors, $this->compiler->validate($rules));
        }
        if ($segmentId && ($segment = Segment::find($segmentId))) {
            $errors = array_merge($errors, array_map(fn ($e) => "Segment \"{$segment->name}\": {$e}", $this->compiler->validate($segment->definition_json)));
        }

        return $errors;
    }

    /** Every non-archived contact the audience selects, before eligibility. */
    public function query(array $audience): Builder
    {
        $q = Contact::query()->where('contacts.status', '!=', 'archived');

        if (! empty($audience['segment_id']) && ($segment = Segment::find($audience['segment_id']))) {
            $this->compiler->apply($q, $segment->definition_json);
        }
        $groups = array_values(array_map('intval', array_filter((array) ($audience['group_ids'] ?? []))));
        if ($groups) {
            $q->whereExists(fn ($s) => $s->selectRaw('1')->from('contact_group_members as gm')
                ->whereColumn('gm.contact_id', 'contacts.id')->whereIn('gm.group_id', $groups));
        }
        if (! empty($audience['rules']['rules'])) {
            $this->compiler->apply($q, $audience['rules']);
        }

        return $q;
    }

    /** Only contacts that may receive the campaign. */
    public function eligible(Builder $query, ?WhatsAppTemplate $template = null): Builder
    {
        return $this->withReason($query, $template)->whereRaw($this->reasonSql($template).' IS NULL');
    }

    /** Adds the suppression join so reasonSql() can be selected or filtered on. */
    public function withReason(Builder $query, ?WhatsAppTemplate $template = null): Builder
    {
        return $query->leftJoin('suppression_list as sup', 'sup.phone_e164', '=', 'contacts.phone_e164');
    }

    /** SQL CASE giving the skip reason for a row, or NULL when the contact is eligible. */
    public function reasonSql(?WhatsAppTemplate $template = null): string
    {
        $us = $this->usPauseApplies($template)
            ? "WHEN contacts.phone_e164 LIKE '+1%' THEN 'us_marketing_pause' "
            : '';

        return "(CASE WHEN contacts.status = 'invalid' THEN 'invalid' "
            ."WHEN sup.id IS NOT NULL THEN 'suppressed' "
            ."WHEN contacts.consent_status = 'opted_out' THEN 'opted_out' "
            ."WHEN contacts.consent_status <> 'opted_in' THEN 'no_consent' "
            .$us.'ELSE NULL END)';
    }

    public function usPauseApplies(?WhatsAppTemplate $template): bool
    {
        return $template && strtoupper((string) $template->category) === 'MARKETING' && config('whatsapp.exclude_us_marketing');
    }

    /**
     * Counts for the preview and review step.
     *
     * @return array{total: int, eligible: int, skipped: array<string, int>}
     */
    public function breakdown(array $audience, ?WhatsAppTemplate $template = null): array
    {
        $reason = $this->reasonSql($template);
        $rows = $this->withReason($this->query($audience), $template)
            ->toBase()
            ->selectRaw("{$reason} as reason, COUNT(*) as n")
            ->groupByRaw($reason)
            ->pluck('n', 'reason');

        $skipped = [];
        foreach (array_keys(self::REASONS) as $r) {
            $skipped[$r] = (int) ($rows[$r] ?? 0);
        }
        $eligible = (int) ($rows[''] ?? $rows[null] ?? 0);

        return ['total' => $eligible + array_sum($skipped), 'eligible' => $eligible, 'skipped' => $skipped];
    }

    /** Eligible contacts by country, for the cost estimate. */
    public function countries(array $audience, ?WhatsAppTemplate $template = null): array
    {
        return $this->eligible($this->query($audience), $template)
            ->toBase()
            ->selectRaw("COALESCE(contacts.country, '') as country, COUNT(*) as n")
            ->groupBy('contacts.country')
            ->orderByDesc('n')
            ->pluck('n', 'country')
            ->map(fn ($n) => (int) $n)
            ->all();
    }
}
