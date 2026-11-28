<?php

namespace App\Services\ReachEditor;

class LinkTypeService
{
    public function definitions(): array
    {
        return config('reach_editor_link_types.types', []);
    }

    public function defaultType(): string
    {
        $default = (string) config('reach_editor_link_types.default', 'url');

        return array_key_exists($default, $this->definitions())
            ? $default
            : 'url';
    }

    public function publicDefinitions(): array
    {
        $types = [];

        foreach ($this->definitions() as $key => $definition) {
            if (!is_array($definition)) {
                continue;
            }

            $types[] = [
                'key' => $key,
                'label' => (string) ($definition['label'] ?? ucfirst($key)),
                'placeholder' => (string) ($definition['placeholder'] ?? ''),
                'requires_value' => (bool) ($definition['requires_value'] ?? true),
            ];
        }

        return $types;
    }

    public function resolve(?string $type, mixed $value, ?string $fallback = '#'): string
    {
        $definitions = $this->definitions();
        $typeKey = is_string($type) && array_key_exists($type, $definitions)
            ? $type
            : $this->defaultType();

        $definition = $definitions[$typeKey] ?? [];
        $raw = trim((string) ($value ?? ''));
        $raw = $this->normalizeEncodedMergeTagPlaceholders($raw);

        if ($this->containsMergeTagPlaceholder($raw)) {
            return $raw;
        }

        if (isset($definition['template']) && is_string($definition['template']) && $definition['template'] !== '') {
            return $definition['template'];
        }

        $prepared = $this->prepareValue(
            $raw,
            (string) ($definition['sanitize'] ?? '')
        );

        if ($prepared === '') {
            return (string) ($fallback ?? '#');
        }

        if (($definition['mode'] ?? '') === 'passthrough') {
            return $prepared;
        }

        $prefix = (string) ($definition['prefix'] ?? '');
        if ($prefix === '') {
            return $prepared;
        }

        return $prefix . ltrim($prepared, ':');
    }

    protected function prepareValue(string $value, string $sanitize): string
    {
        if ($value === '') {
            return '';
        }

        if ($this->containsMergeTagPlaceholder($value)) {
            return $value;
        }

        if ($sanitize === 'email') {
            if (filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
                return $value;
            }

            return preg_replace('/\s+/', '', $value) ?? '';
        }

        if ($sanitize === 'phone') {
            $clean = preg_replace('/[^0-9+]/', '', $value) ?? '';
            if ($clean === '') {
                return '';
            }

            if (str_starts_with($clean, '+')) {
                return '+' . ltrim(substr($clean, 1), '+');
            }

            return ltrim($clean, '+');
        }

        return $value;
    }

    protected function normalizeEncodedMergeTagPlaceholders(string $value): string
    {
        return (string) preg_replace_callback(
            '/%7B%7B\s*([A-Za-z0-9_.-]+)\s*%7D%7D/i',
            static fn (array $m): string => '{{' . $m[1] . '}}',
            $value
        );
    }

    protected function containsMergeTagPlaceholder(string $value): bool
    {
        return preg_match('/\{\{\s*[A-Za-z0-9_.-]+\s*\}\}/', $value) === 1;
    }
}
