<?php

namespace App\Support;

use App\Models\WhatsAppTemplate;
use Illuminate\Validation\ValidationException;

class InboxTemplateRenderer
{
    /**
     * @param  array<string, list<string>>  $values
     * @return array{body: string, components: list<array<string, mixed>>, media_type: ?string}
     */
    public function render(WhatsAppTemplate $template, array $values): array
    {
        $parts = [];
        $parameters = [];
        $mediaType = null;
        $seen = [];
        $buttonValueIndex = 0;
        foreach ($template->components as $component) {
            $type = strtoupper($component['type'] ?? '');
            if (isset($seen[$type])) {
                throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
            }
            $seen[$type] = true;
            if ($type === 'HEADER' && ($component['format'] ?? '') !== 'TEXT') {
                $mediaType = strtolower($component['format'] ?? '');
                if (! in_array($mediaType, ['image', 'video', 'document'], true)) {
                    throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
                }

                continue;
            }
            if (in_array($type, ['HEADER', 'BODY'], true)) {
                $text = $component['text'] ?? null;
                if (! is_string($text)) {
                    throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
                }
                $names = $this->variables($text);
                $componentValues = $values[strtolower($type)] ?? [];
                if (! array_is_list($componentValues) || count($componentValues) !== count($names)) {
                    throw ValidationException::withMessages(['values' => 'inbox.template_values_required']);
                }
                if ($componentValues) {
                    $entries = [];
                    foreach ($names as $index => $name) {
                        $entries[] = ['type' => 'text', ...(! ctype_digit($name) ? ['parameter_name' => $name] : []), 'text' => $componentValues[$index]];
                    }
                    $parameters[] = ['type' => strtolower($type), 'parameters' => $entries];
                }
                $text = preg_replace_callback('/\{\{([a-zA-Z_][a-zA-Z0-9_]*|[0-9]+)\}\}/',
                    fn (array $match): string => $componentValues[array_search($match[1], $names, true)], $text);
                $parts[] = $text;
            } elseif ($type === 'FOOTER' && is_string($component['text'] ?? null)) {
                $parts[] = $component['text'];
            } elseif ($type === 'BUTTONS' && is_array($component['buttons'] ?? null)) {
                foreach ($component['buttons'] as $index => $button) {
                    if (! is_string($button['text'] ?? null)) {
                        throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
                    }
                    $url = $button['url'] ?? '';
                    $names = is_string($url) ? $this->variables($url) : [];
                    if ($names) {
                        $buttonValues = $values['buttons'] ?? [];
                        if (($button['type'] ?? null) !== 'URL' || count($names) !== 1 || ! isset($buttonValues[$buttonValueIndex])) {
                            throw ValidationException::withMessages(['values' => 'inbox.template_values_required']);
                        }
                        $name = $names[0];
                        $parameters[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $index, 'parameters' => [[
                            'type' => 'text', ...(! ctype_digit($name) ? ['parameter_name' => $name] : []),
                            'text' => rawurlencode($buttonValues[$buttonValueIndex++]),
                        ]]];
                    } elseif (str_contains(json_encode($button, JSON_THROW_ON_ERROR), '{{')) {
                        throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
                    }
                    $parts[] = $button['text'];
                }
            } else {
                throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
            }
        }
        if (! isset($seen['BODY']) || ((! isset($seen['HEADER']) || $mediaType !== null) && ! empty($values['header']))
            || ! array_is_list($values['buttons'] ?? []) || count($values['buttons'] ?? []) !== $buttonValueIndex) {
            throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
        }

        return ['body' => implode("\n", $parts), 'components' => $parameters, 'media_type' => $mediaType];
    }

    /** @return list<string> */
    private function variables(string $text): array
    {
        preg_match_all('/\{\{([a-zA-Z_][a-zA-Z0-9_]*|[0-9]+)\}\}/', $text, $matches);
        $names = array_values(array_unique($matches[1]));
        if (str_contains(preg_replace('/\{\{([a-zA-Z_][a-zA-Z0-9_]*|[0-9]+)\}\}/', '', $text), '{{') || count($names) > 20) {
            throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
        }
        if ($names && ctype_digit($names[0])) {
            if (count(array_filter($names, ctype_digit(...))) !== count($names)) {
                throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
            }
            sort($names, SORT_NUMERIC);
            if (array_map(intval(...), $names) !== range(1, count($names))) {
                throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
            }
        } elseif (array_filter($names, ctype_digit(...))) {
            throw ValidationException::withMessages(['template_id' => 'inbox.template_unsupported']);
        }

        return $names;
    }
}
