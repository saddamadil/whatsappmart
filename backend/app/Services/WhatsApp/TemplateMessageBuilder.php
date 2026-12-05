<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppTemplate;

/**
 * Reads what a template needs (header media, body/header variables, URL and copy-code button values)
 * and builds the "components" array for the send API, refusing anything Meta would reject.
 *
 * Values shape:
 *   ['header' => ['text value' | named => value], 'header_media' => ['link' => 'https://...'] or ['id' => media id],
 *    'body' => [positional values in order] or ['name' => value], 'buttons' => [buttonIndex => 'value']]
 */
class TemplateMessageBuilder
{
    /** What the template needs, for validation here and for the campaign wizard's mapping screen. */
    public function requirements(WhatsAppTemplate $template): array
    {
        $named = strtoupper((string) $template->parameter_format) === 'NAMED';
        $req = ['format' => $named ? 'NAMED' : 'POSITIONAL', 'header' => null, 'header_variables' => [], 'body_variables' => [], 'buttons' => []];

        foreach ($template->components_json ?? [] as $c) {
            $type = strtoupper($c['type'] ?? '');
            if ($type === 'HEADER') {
                $format = strtoupper($c['format'] ?? 'TEXT');
                $req['header'] = $format;
                if ($format === 'TEXT') {
                    $req['header_variables'] = self::variables((string) ($c['text'] ?? ''));
                }
            } elseif ($type === 'BODY') {
                $req['body_variables'] = self::variables((string) ($c['text'] ?? ''));
            } elseif ($type === 'BUTTONS') {
                foreach ($c['buttons'] ?? [] as $i => $b) {
                    $bt = strtoupper($b['type'] ?? '');
                    if ($bt === 'URL' && str_contains((string) ($b['url'] ?? ''), '{{')) {
                        $req['buttons'][] = ['index' => $i, 'type' => 'url', 'text' => $b['text'] ?? ''];
                    } elseif ($bt === 'COPY_CODE') {
                        $req['buttons'][] = ['index' => $i, 'type' => 'copy_code', 'text' => $b['text'] ?? ''];
                    }
                }
            }
        }

        return $req;
    }

    /** @return array{components: array, errors: list<string>} */
    public function build(WhatsAppTemplate $template, array $values): array
    {
        $req = $this->requirements($template);
        $named = $req['format'] === 'NAMED';
        $errors = [];
        $components = [];

        if (! $template->isApproved()) {
            $errors[] = "Template \"{$template->name}\" is {$template->status}; only approved templates can be sent.";
        }

        // Header
        if (in_array($req['header'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            $media = $values['header_media'] ?? [];
            $kind = strtolower($req['header']);
            if (! empty($media['id'])) {
                $components[] = ['type' => 'header', 'parameters' => [['type' => $kind, $kind => ['id' => (string) $media['id']]]]];
            } elseif (! empty($media['link']) && filter_var($media['link'], FILTER_VALIDATE_URL) && str_starts_with($media['link'], 'https://')) {
                $components[] = ['type' => 'header', 'parameters' => [['type' => $kind, $kind => ['link' => $media['link']]]]];
            } else {
                $errors[] = 'This template has '.($kind === 'image' ? 'an' : 'a')." {$kind} header: add an https link or an uploaded media id.";
            }
        } elseif ($req['header'] === 'LOCATION') {
            $errors[] = 'Location headers are not supported in campaigns.';
        } elseif ($req['header_variables']) {
            $params = $this->params($req['header_variables'], (array) ($values['header'] ?? []), $named, 'header', $errors);
            $components[] = ['type' => 'header', 'parameters' => $params];
        }

        // Body
        if ($req['body_variables']) {
            $params = $this->params($req['body_variables'], (array) ($values['body'] ?? []), $named, 'body', $errors);
            $components[] = ['type' => 'body', 'parameters' => $params];
        }

        // Buttons with variables
        foreach ($req['buttons'] as $b) {
            $v = trim((string) ($values['buttons'][$b['index']] ?? ''));
            if ($v === '') {
                $errors[] = "Button \"{$b['text']}\" needs a value.";

                continue;
            }
            $components[] = $b['type'] === 'url'
                ? ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $b['index'], 'parameters' => [['type' => 'text', 'text' => $v]]]
                : ['type' => 'button', 'sub_type' => 'copy_code', 'index' => (string) $b['index'], 'parameters' => [['type' => 'coupon_code', 'coupon_code' => mb_substr($v, 0, 15)]]];
        }

        return ['components' => $components, 'errors' => $errors];
    }

    /** Text with values filled in, for previews. */
    public function render(WhatsAppTemplate $template, array $values): array
    {
        $out = [];
        foreach ($template->components_json ?? [] as $c) {
            $type = strtoupper($c['type'] ?? '');
            if (in_array($type, ['HEADER', 'BODY', 'FOOTER'], true) && isset($c['text'])) {
                $bag = (array) ($values[strtolower($type)] ?? []);
                $out[strtolower($type)] = preg_replace_callback('/\{\{\s*([\w]+)\s*\}\}/', function ($m) use ($bag) {
                    $key = ctype_digit($m[1]) ? ((int) $m[1]) - 1 : $m[1];

                    return array_key_exists($key, $bag) && $bag[$key] !== '' ? (string) $bag[$key] : $m[0];
                }, $c['text']);
            }
        }

        return $out;
    }

    /** {{1}} {{2}} or {{name}} in order of first appearance. */
    public static function variables(string $text): array
    {
        preg_match_all('/\{\{\s*([\w]+)\s*\}\}/', $text, $m);

        return array_values(array_unique($m[1]));
    }

    private function params(array $vars, array $values, bool $named, string $where, array &$errors): array
    {
        $params = [];
        foreach ($vars as $i => $var) {
            $key = $named ? $var : $i;
            $value = (string) ($values[$key] ?? '');
            $label = $named ? "{{{$var}}}" : '{{'.($i + 1).'}}';
            if (trim($value) === '') {
                $errors[] = "The {$where} variable {$label} has no value.";

                continue;
            }
            // Meta rejects parameters with new lines, tabs or more than 4 consecutive spaces.
            if (preg_match('/[\r\n\t]| {5,}/', $value)) {
                $errors[] = "The {$where} variable {$label} contains a line break, tab or more than 4 spaces in a row.";

                continue;
            }
            if (mb_strlen($value) > 1024) {
                $errors[] = "The {$where} variable {$label} is longer than 1,024 characters.";

                continue;
            }
            $param = ['type' => 'text', 'text' => $value];
            if ($named) {
                $param['parameter_name'] = $var;
            }
            $params[] = $param;
        }

        return $params;
    }
}
