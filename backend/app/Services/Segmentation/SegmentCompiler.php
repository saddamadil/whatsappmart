<?php

namespace App\Services\Segmentation;

use App\Models\CustomField;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turns a saved AND/OR rule tree into SQL over the contacts table (spec section 8).
 *
 * Definition shape:
 *   {"match": "all"|"any", "rules": [ {"field": "country", "op": "in", "value": ["US","CA"]},
 *                                      {"match": "any", "rules": [...]} ]}
 *
 * Rules only narrow the audience. Eligibility (active, opted in, not suppressed) is applied
 * separately by AudienceBuilder and cannot be switched off by any rule.
 */
class SegmentCompiler
{
    public const MAX_DEPTH = 3;

    public const MAX_RULES = 50;

    /** Text columns on contacts: field => column. */
    private const TEXT = [
        'country' => 'country', 'state' => 'state', 'city' => 'city', 'industry' => 'industry',
        'company' => 'company', 'source' => 'source', 'product_interest' => 'product_interest',
        'name' => 'name', 'email' => 'email',
    ];

    private const TEXT_OPS = ['is', 'is_not', 'in', 'not_in', 'contains', 'not_contains', 'starts_with', 'is_empty', 'is_not_empty'];

    private const DATE_OPS = ['within_days', 'not_within_days', 'before', 'after', 'is_empty', 'is_not_empty'];

    /** Field catalogue for the builder UI: key, label, type, operators. */
    public function fields(): array
    {
        $labels = [
            'country' => 'Country', 'state' => 'State', 'city' => 'City', 'industry' => 'Industry', 'company' => 'Company',
            'source' => 'Contact source', 'product_interest' => 'Product interest', 'name' => 'Name', 'email' => 'Email',
        ];
        $fields = [];
        foreach (self::TEXT as $key => $col) {
            $fields[] = ['key' => $key, 'label' => $labels[$key], 'type' => 'text', 'ops' => self::TEXT_OPS];
        }
        $fields[] = ['key' => 'group', 'label' => 'Group', 'type' => 'group', 'ops' => ['in', 'not_in']];
        $fields[] = ['key' => 'tag', 'label' => 'Tag', 'type' => 'tag', 'ops' => ['in', 'not_in', 'has_all']];
        $fields[] = ['key' => 'status', 'label' => 'Contact status', 'type' => 'enum', 'options' => ['active', 'invalid'], 'ops' => ['is', 'is_not']];
        $fields[] = ['key' => 'consent', 'label' => 'Consent status', 'type' => 'enum', 'options' => ['opted_in', 'unknown', 'opted_out'], 'ops' => ['is', 'is_not']];
        $fields[] = ['key' => 'last_interaction_at', 'label' => 'Last interaction', 'type' => 'date', 'ops' => self::DATE_OPS];
        $fields[] = ['key' => 'created_at', 'label' => 'Date added', 'type' => 'date', 'ops' => self::DATE_OPS];

        foreach (CustomField::orderBy('field_label')->get() as $cf) {
            $type = in_array($cf->field_type, ['number', 'date', 'boolean', 'select'], true) ? $cf->field_type : 'text';
            $fields[] = [
                'key' => 'custom:'.$cf->field_key, 'label' => $cf->field_label, 'type' => $type, 'custom' => true,
                'options' => $type === 'select' ? ($cf->options_json ?? []) : null,
                'ops' => match ($type) {
                    'number' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_empty', 'is_not_empty'],
                    'date' => self::DATE_OPS,
                    'boolean' => ['is_true', 'is_false', 'is_empty'],
                    'select' => ['in', 'not_in', 'is_empty', 'is_not_empty'],
                    default => self::TEXT_OPS,
                },
            ];
        }

        return $fields;
    }

    /** @return list<string> problems in plain words; empty when the definition is usable */
    public function validate(mixed $def): array
    {
        $errors = [];
        if (! is_array($def) || ! isset($def['rules']) || ! is_array($def['rules'])) {
            return ['The segment needs at least one rule.'];
        }
        $fields = collect($this->fields())->keyBy('key');
        $count = 0;
        $this->walk($def, 1, function (array $rule, string $path) use ($fields, &$errors, &$count) {
            $count++;
            $field = $fields->get($rule['field'] ?? '');
            if (! $field) {
                $errors[] = "Rule {$path}: unknown field \"".($rule['field'] ?? '').'".';

                return;
            }
            $op = $rule['op'] ?? '';
            if (! in_array($op, $field['ops'], true)) {
                $errors[] = "Rule {$path}: \"{$op}\" can't be used with {$field['label']}.";

                return;
            }
            if (in_array($op, ['is_empty', 'is_not_empty', 'is_true', 'is_false'], true)) {
                return;
            }
            $v = $rule['value'] ?? null;
            $empty = $v === null || $v === '' || (is_array($v) && array_filter($v, fn ($x) => $x !== '' && $x !== null) === []);
            if ($empty) {
                $errors[] = "Rule {$path}: {$field['label']} needs a value.";
            } elseif (in_array($op, ['within_days', 'not_within_days'], true) && (! is_numeric($v) || (int) $v < 1 || (int) $v > 3650)) {
                $errors[] = "Rule {$path}: number of days must be between 1 and 3650.";
            } elseif (in_array($op, ['before', 'after'], true) && ! $this->date($v)) {
                $errors[] = "Rule {$path}: use a date like 2026-12-31.";
            } elseif (in_array($op, ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'], true) && ! is_numeric($v)) {
                $errors[] = "Rule {$path}: {$field['label']} needs a number.";
            }
        }, $errors);

        if ($count === 0 && ! $errors) {
            $errors[] = 'The segment needs at least one rule.';
        }
        if ($count > self::MAX_RULES) {
            $errors[] = 'A segment can have at most '.self::MAX_RULES.' rules.';
        }

        return array_values(array_unique($errors));
    }

    /** Adds the rule tree to a contacts query. Call validate() first. */
    public function apply(Builder|QueryBuilder $query, array $def): Builder|QueryBuilder
    {
        $custom = CustomField::pluck('id', 'field_key')->all();
        $types = CustomField::pluck('field_type', 'field_key')->all();

        return $query->where(fn ($q) => $this->group($q, $def, $custom, $types));
    }

    /** One readable line per rule, for the review screen and audit log. */
    public function describe(array $def): string
    {
        $fields = collect($this->fields())->keyBy('key');
        $parts = [];
        foreach ($def['rules'] ?? [] as $rule) {
            if (isset($rule['rules'])) {
                $parts[] = '('.$this->describe($rule).')';

                continue;
            }
            $label = $fields->get($rule['field'] ?? '')['label'] ?? ($rule['field'] ?? '?');
            $v = $rule['value'] ?? null;
            $value = is_array($v) ? implode(', ', $v) : (string) $v;
            $op = str_replace('_', ' ', (string) ($rule['op'] ?? ''));
            $parts[] = trim("{$label} {$op} {$value}");
        }

        return implode(($def['match'] ?? 'all') === 'any' ? ' OR ' : ' AND ', $parts);
    }

    // ------------------------------------------------------------------------

    private function walk(array $node, int $depth, callable $visit, array &$errors, string $prefix = ''): void
    {
        if ($depth > self::MAX_DEPTH) {
            $errors[] = 'Rule groups can be nested at most '.self::MAX_DEPTH.' levels deep.';

            return;
        }
        if (isset($node['match']) && ! in_array($node['match'], ['all', 'any'], true)) {
            $errors[] = 'A rule group must match "all" or "any".';
        }
        foreach ($node['rules'] as $i => $rule) {
            $path = ltrim($prefix.'.'.($i + 1), '.');
            if (! is_array($rule)) {
                $errors[] = "Rule {$path} is not valid.";
            } elseif (isset($rule['rules'])) {
                if (is_array($rule['rules']) && $rule['rules'] !== []) {
                    $this->walk($rule, $depth + 1, $visit, $errors, $path);
                } else {
                    $errors[] = "Group {$path} is empty.";
                }
            } else {
                $visit($rule, $path);
            }
        }
    }

    private function group($q, array $node, array $custom, array $types): void
    {
        $or = ($node['match'] ?? 'all') === 'any';
        foreach ($node['rules'] as $rule) {
            $method = $or ? 'orWhere' : 'where';
            if (isset($rule['rules'])) {
                $q->{$method}(fn ($sub) => $this->group($sub, $rule, $custom, $types));
            } else {
                $q->{$method}(fn ($sub) => $this->rule($sub, $rule, $custom, $types));
            }
        }
    }

    private function rule($q, array $r, array $custom, array $types): void
    {
        $field = (string) $r['field'];
        $op = (string) $r['op'];
        $v = $r['value'] ?? null;

        if (isset(self::TEXT[$field])) {
            $col = 'contacts.'.self::TEXT[$field];
            if ($field === 'country') {
                $v = is_array($v) ? array_map('strtoupper', $v) : strtoupper((string) $v);
            }
            $this->text($q, $col, $op, $v);

            return;
        }

        switch ($field) {
            case 'status':
                $op === 'is' ? $q->where('contacts.status', $v) : $q->where('contacts.status', '!=', $v);

                return;
            case 'consent':
                $op === 'is' ? $q->where('contacts.consent_status', $v) : $q->where('contacts.consent_status', '!=', $v);

                return;
            case 'group':
                $this->membership($q, 'contact_group_members', 'group_id', $op, (array) $v);

                return;
            case 'tag':
                $this->membership($q, 'contact_tag_map', 'tag_id', $op, (array) $v);

                return;
            case 'last_interaction_at':
            case 'created_at':
                $this->dateCol($q, 'contacts.'.$field, $op, $v);

                return;
        }

        if (str_starts_with($field, 'custom:')) {
            $key = substr($field, 7);
            $id = $custom[$key] ?? 0;
            $type = $types[$key] ?? 'text';
            $this->customField($q, (int) $id, $type, $op, $v);
        }
    }

    private function text($q, string $col, string $op, mixed $v): void
    {
        $like = fn ($s) => addcslashes((string) $s, '%_\\');
        match ($op) {
            'is' => $q->where($col, (string) $v),
            'is_not' => $q->where(fn ($w) => $w->where($col, '!=', (string) $v)->orWhereNull($col)),
            'in' => $q->whereIn($col, array_values((array) $v)),
            'not_in' => $q->where(fn ($w) => $w->whereNotIn($col, array_values((array) $v))->orWhereNull($col)),
            'contains' => $q->where($col, 'like', '%'.$like($v).'%'),
            'not_contains' => $q->where(fn ($w) => $w->where($col, 'not like', '%'.$like($v).'%')->orWhereNull($col)),
            'starts_with' => $q->where($col, 'like', $like($v).'%'),
            'is_empty' => $q->where(fn ($w) => $w->whereNull($col)->orWhere($col, '')),
            'is_not_empty' => $q->whereNotNull($col)->where($col, '!=', ''),
        };
    }

    private function membership($q, string $table, string $col, string $op, array $ids): void
    {
        $ids = array_values(array_map('intval', $ids));
        $exists = fn ($sub) => $sub->selectRaw('1')->from($table.' as m')->whereColumn('m.contact_id', 'contacts.id')->whereIn('m.'.$col, $ids);
        if ($op === 'not_in') {
            $q->whereNotExists($exists);
        } elseif ($op === 'has_all') {
            foreach ($ids as $id) {
                $q->whereExists(fn ($sub) => $sub->selectRaw('1')->from($table.' as m')->whereColumn('m.contact_id', 'contacts.id')->where('m.'.$col, $id));
            }
        } else {
            $q->whereExists($exists);
        }
    }

    private function dateCol($q, string $col, string $op, mixed $v): void
    {
        match ($op) {
            'within_days' => $q->where($col, '>=', now()->subDays((int) $v)),
            'not_within_days' => $q->where(fn ($w) => $w->where($col, '<', now()->subDays((int) $v))->orWhereNull($col)),
            'before' => $q->where($col, '<', $this->date($v)->startOfDay()),
            'after' => $q->where($col, '>', $this->date($v)->endOfDay()),
            'is_empty' => $q->whereNull($col),
            'is_not_empty' => $q->whereNotNull($col),
        };
    }

    private function customField($q, int $fieldId, string $type, string $op, mixed $v): void
    {
        $value = fn ($sub) => $sub->from('contact_custom_values as cv')->whereColumn('cv.contact_id', 'contacts.id')->where('cv.custom_field_id', $fieldId);
        $has = fn (callable $cond) => $q->whereExists(fn ($sub) => $cond($value($sub->selectRaw('1'))));
        $empty = fn () => $q->whereNotExists(fn ($sub) => $value($sub->selectRaw('1'))->whereNotNull('cv.value')->where('cv.value', '!=', ''));

        if ($op === 'is_empty') {
            $empty();

            return;
        }
        if ($op === 'is_not_empty') {
            $has(fn ($s) => $s->whereNotNull('cv.value')->where('cv.value', '!=', ''));

            return;
        }

        switch ($type) {
            case 'number':
                $sym = ['eq' => '=', 'neq' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op];
                $has(fn ($s) => $s->whereRaw("cv.value REGEXP '^-?[0-9]+(\\\\.[0-9]+)?$'")->whereRaw("CAST(cv.value AS DECIMAL(20,4)) {$sym} ?", [(float) $v]));

                return;
            case 'boolean':
                $truthy = ['1', 'true', 'yes'];
                $op === 'is_true'
                    ? $has(fn ($s) => $s->whereIn(DB::raw('LOWER(cv.value)'), $truthy))
                    : $q->whereNotExists(fn ($sub) => $value($sub->selectRaw('1'))->whereIn(DB::raw('LOWER(cv.value)'), $truthy));

                return;
            case 'date':
                $d = fn ($s) => $s->whereRaw("cv.value REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}'");
                match ($op) {
                    'within_days' => $has(fn ($s) => $d($s)->where('cv.value', '>=', now()->subDays((int) $v)->toDateString())),
                    'not_within_days' => $q->whereNotExists(fn ($sub) => $d($value($sub->selectRaw('1')))->where('cv.value', '>=', now()->subDays((int) $v)->toDateString())),
                    'before' => $has(fn ($s) => $d($s)->where('cv.value', '<', $this->date($v)->toDateString())),
                    'after' => $has(fn ($s) => $d($s)->where('cv.value', '>', $this->date($v)->toDateString().' 23:59:59')),
                };

                return;
        }

        // text and select
        $like = fn ($s) => addcslashes((string) $s, '%_\\');
        match ($op) {
            'is' => $has(fn ($s) => $s->where('cv.value', (string) $v)),
            'in' => $has(fn ($s) => $s->whereIn('cv.value', array_values((array) $v))),
            'contains' => $has(fn ($s) => $s->where('cv.value', 'like', '%'.$like($v).'%')),
            'starts_with' => $has(fn ($s) => $s->where('cv.value', 'like', $like($v).'%')),
            'is_not' => $q->whereNotExists(fn ($sub) => $value($sub->selectRaw('1'))->where('cv.value', (string) $v)),
            'not_in' => $q->whereNotExists(fn ($sub) => $value($sub->selectRaw('1'))->whereIn('cv.value', array_values((array) $v))),
            'not_contains' => $q->whereNotExists(fn ($sub) => $value($sub->selectRaw('1'))->where('cv.value', 'like', '%'.$like($v).'%')),
        };
    }

    private function date(mixed $v): ?Carbon
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $v)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
