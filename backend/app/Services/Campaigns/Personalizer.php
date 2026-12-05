<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\CustomField;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\TemplateMessageBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Fills template variables for each recipient from contact fields, custom fields or fixed text.
 *
 * Mapping shape (variable_mapping_json):
 *   {"header": {"1": {...}}, "body": {"1": {"source": "field", "field": "first_name", "fallback": "there"},
 *                                     "2": {"source": "static", "value": "SPRING15"}},
 *    "buttons": {"0": {"source": "static", "value": "spring"}}}
 * Keys are the template's variable names ("1", "2" for numbered templates, or the name for named ones),
 * and button keys are the button's index. Header media lives in media_json: {"link": "https://..."}.
 */
class Personalizer
{
    public const FIELDS = [
        'first_name' => 'First name', 'name' => 'Full name', 'company' => 'Company', 'city' => 'City', 'state' => 'State',
        'country' => 'Country code', 'industry' => 'Industry', 'product_interest' => 'Product interest', 'email' => 'Email',
        'phone' => 'Phone number',
    ];

    public function __construct(private readonly TemplateMessageBuilder $builder) {}

    /** Field choices for the mapping screen. */
    public function sources(): array
    {
        $out = [];
        foreach (self::FIELDS as $k => $label) {
            $out[] = ['key' => $k, 'label' => $label];
        }
        foreach (CustomField::orderBy('field_label')->get(['field_key', 'field_label']) as $cf) {
            $out[] = ['key' => 'custom:'.$cf->field_key, 'label' => $cf->field_label, 'custom' => true];
        }

        return $out;
    }

    /** Every variable and button the template needs, with labels: [{part, key, label}]. */
    public function slots(WhatsAppTemplate $template): array
    {
        $req = $this->builder->requirements($template);
        $slots = [];
        foreach (['header' => $req['header_variables'], 'body' => $req['body_variables']] as $part => $vars) {
            foreach ($vars as $var) {
                $slots[] = ['part' => $part, 'key' => (string) $var, 'label' => ucfirst($part).' {{'.$var.'}}'];
            }
        }
        foreach ($req['buttons'] as $b) {
            $slots[] = ['part' => 'buttons', 'key' => (string) $b['index'], 'label' => 'Button "'.$b['text'].'" '.($b['type'] === 'url' ? '(end of the link)' : '(code)')];
        }

        return $slots;
    }

    /** Checks the mapping itself, before any contact is involved. @return list<string> */
    public function validate(Campaign $campaign, WhatsAppTemplate $template): array
    {
        $errors = [];
        $map = $campaign->variable_mapping_json ?? [];
        $known = array_column($this->sources(), 'key');
        foreach ($this->slots($template) as $slot) {
            $m = $map[$slot['part']][$slot['key']] ?? null;
            if (! is_array($m) || ! in_array($m['source'] ?? null, ['field', 'static'], true)) {
                $errors[] = "{$slot['label']} is not mapped.";

                continue;
            }
            if ($m['source'] === 'static') {
                $err = $this->textProblem((string) ($m['value'] ?? ''));
                if ($err) {
                    $errors[] = "{$slot['label']}: {$err}";
                }
            } elseif (! in_array($m['field'] ?? null, $known, true)) {
                $errors[] = "{$slot['label']}: the field \"".($m['field'] ?? '')."\" doesn't exist.";
            } elseif (($m['fallback'] ?? '') !== '' && ($err = $this->textProblem((string) $m['fallback']))) {
                $errors[] = "{$slot['label']} fallback: {$err}";
            }
        }

        $req = $this->builder->requirements($template);
        if (in_array($req['header'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            $media = $campaign->media_json ?? [];
            $kind = strtolower($req['header']);
            if (empty($media['id']) && ! (isset($media['link']) && str_starts_with((string) $media['link'], 'https://') && filter_var($media['link'], FILTER_VALIDATE_URL))) {
                $errors[] = 'This template has '.($kind === 'image' ? 'an' : 'a')." {$kind} header: add a public https link to the file.";
            }
        } elseif ($req['header'] === 'LOCATION') {
            $errors[] = 'Templates with a location header are not supported in campaigns.';
        }

        return $errors;
    }

    /** Custom field values for many contacts at once: [contact_id => [field_key => value]]. */
    public function customValues(array $contactIds): array
    {
        if (! $contactIds) {
            return [];
        }
        $out = [];
        DB::table('contact_custom_values as v')->join('custom_fields as f', 'f.id', '=', 'v.custom_field_id')
            ->whereIn('v.contact_id', $contactIds)->get(['v.contact_id', 'f.field_key', 'v.value'])
            ->each(function ($r) use (&$out) {
                $out[$r->contact_id][$r->field_key] = $r->value;
            });

        return $out;
    }

    /**
     * Builder values for one contact.
     *
     * @param  array|object  $contact  contact row (name, company, phone_e164, ...)
     * @return array{values: array, missing: list<string>}
     */
    public function valuesFor(Campaign $campaign, WhatsAppTemplate $template, array|object $contact, array $custom = []): array
    {
        $contact = (array) $contact;
        $map = $campaign->variable_mapping_json ?? [];
        $req = $this->builder->requirements($template);
        $named = $req['format'] === 'NAMED';
        $values = [];
        $missing = [];

        foreach (['header' => $req['header_variables'], 'body' => $req['body_variables']] as $part => $vars) {
            foreach ($vars as $i => $var) {
                $v = $this->resolve($map[$part][(string) $var] ?? null, $contact, $custom);
                if ($v === '') {
                    $missing[] = ucfirst($part).' {{'.$var.'}}';
                }
                $values[$part][$named ? $var : $i] = $v;
            }
        }
        foreach ($req['buttons'] as $b) {
            $v = $this->resolve($map['buttons'][(string) $b['index']] ?? null, $contact, $custom);
            if ($v === '') {
                $missing[] = 'Button "'.$b['text'].'"';
            }
            $values['buttons'][$b['index']] = $v;
        }
        if (in_array($req['header'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            $values['header_media'] = array_intersect_key($campaign->media_json ?? [], ['link' => 1, 'id' => 1]);
        }

        return ['values' => $values, 'missing' => $missing];
    }

    private function resolve(?array $m, array $contact, array $custom): string
    {
        if (! $m) {
            return '';
        }
        if (($m['source'] ?? '') === 'static') {
            return $this->clean((string) ($m['value'] ?? ''));
        }
        $field = (string) ($m['field'] ?? '');
        $raw = match (true) {
            $field === 'first_name' => $this->firstName((string) ($contact['name'] ?? '')),
            $field === 'phone' => (string) ($contact['phone_e164'] ?? ''),
            str_starts_with($field, 'custom:') => (string) ($custom[substr($field, 7)] ?? ''),
            default => (string) ($contact[$field] ?? ''),
        };
        $v = $this->clean($raw);

        return $v !== '' ? $v : $this->clean((string) ($m['fallback'] ?? ''));
    }

    /** Contact data can contain line breaks or long runs of spaces, which Meta rejects in parameters. */
    private function clean(string $v): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $v)), 0, 1024);
    }

    private function firstName(string $name): string
    {
        $name = trim($name);

        return $name === '' ? '' : explode(' ', $this->clean($name))[0];
    }

    private function textProblem(string $v): ?string
    {
        return match (true) {
            trim($v) === '' => 'needs a value.',
            (bool) preg_match('/[\r\n\t]| {5,}/', $v) => 'contains a line break, tab or more than 4 spaces in a row.',
            mb_strlen($v) > 1024 => 'is longer than 1,024 characters.',
            default => null,
        };
    }
}
