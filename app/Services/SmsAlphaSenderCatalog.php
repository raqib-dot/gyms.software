<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SmsAlphaSenderCatalog
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function all(): Collection
    {
        return collect($this->definitions())->flatMap(function (array $definition, string $label): array {
            $isoCodes = $this->resolveIsoCodes($label);

            if ($isoCodes === []) {
                return [[
                    'country_name' => $label,
                    'iso_code' => null,
                    ...$definition,
                ]];
            }

            return array_map(fn (string $isoCode): array => [
                'country_name' => $label,
                'iso_code' => $isoCode,
                ...$definition,
            ], $isoCodes);
        })->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forIso(string $isoCode): ?array
    {
        $isoCode = strtoupper(trim($isoCode));

        return $this->all()->first(fn (array $entry): bool => $entry['iso_code'] === $isoCode);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function registrationCountries(): Collection
    {
        return $this->all()
            ->filter(fn (array $entry): bool => $entry['iso_code'] !== null && $entry['registration_requestable'] === true)
            ->values();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        $rows = preg_split('/\r\n|\r|\n/', (string) config('sms_alpha_sender_countries.rows', '')) ?: [];

        $definitions = [];

        foreach ($rows as $row) {
            $row = trim($row);
            if ($row === '' || !str_contains($row, '|')) {
                continue;
            }

            [$country, $support] = array_map('trim', explode('|', $row, 2));

            $normalizedSupport = Str::lower($support);
            $supportStatus = 'supported';
            $registrationRequirement = 'none';
            $registrationRequestable = false;

            if (Str::startsWith($normalizedSupport, 'no')) {
                $supportStatus = 'unsupported';
            } elseif (str_contains($normalizedSupport, 'paused')) {
                $supportStatus = 'paused';
                $registrationRequirement = 'required';
            } elseif (str_contains($normalizedSupport, 'optional')) {
                $registrationRequirement = 'optional';
                $registrationRequestable = true;
            } elseif (str_contains($normalizedSupport, 'required only')
                || str_contains($normalizedSupport, 'minimum 1,000')
                || str_contains($normalizedSupport, 'non-saudi')
                || str_contains($normalizedSupport, 'not supported for ksa')) {
                $registrationRequirement = 'conditional';
                $registrationRequestable = true;
            } elseif (str_contains($normalizedSupport, 'registration required') || str_contains($normalizedSupport, 'registration')) {
                $registrationRequirement = 'required';
                $registrationRequestable = true;
            }

            $definitions[$country] = [
                'support_status' => $supportStatus,
                'registration_requirement' => $registrationRequirement,
                'support_summary' => $support,
                'registration_requestable' => $registrationRequestable && $supportStatus === 'supported',
            ];
        }

        return $definitions;
    }

    /**
     * @return array<int, string>
     */
    private function resolveIsoCodes(string $label): array
    {
        $explicit = config('sms_alpha_sender_countries.explicit_iso_codes.' . $label);
        if (is_array($explicit) && $explicit !== []) {
            return array_values(array_unique(array_map(static fn (mixed $code): string => strtoupper((string) $code), $explicit)));
        }

        $reverse = $this->reverseRegionMap();
        $normalizedLabel = $this->normalizeLabel($label);

        if (isset($reverse[$normalizedLabel])) {
            return [$reverse[$normalizedLabel]];
        }

        return [];
    }

    /**
     * @return array<string, string>
     */
    private function reverseRegionMap(): array
    {
        static $map = null;

        if (is_array($map)) {
            return $map;
        }

        $regions = require base_path('vendor/nesbot/carbon/src/Carbon/List/regions.php');
        $aliases = config('sms_alpha_sender_countries.aliases', []);

        $map = [];

        foreach ($regions as $isoCode => $name) {
            $map[$this->normalizeLabel((string) $name)] = (string) $isoCode;
        }

        foreach ($aliases as $source => $target) {
            $normalizedSource = $this->normalizeLabel((string) $source);
            $normalizedTarget = $this->normalizeLabel((string) $target);

            if (isset($map[$normalizedSource])) {
                $map[$normalizedTarget] = $map[$normalizedSource];
                continue;
            }

            if (isset($map[$normalizedTarget])) {
                $map[$normalizedSource] = $map[$normalizedTarget];
            }
        }

        return $map;
    }

    private function normalizeLabel(string $value): string
    {
        $value = Str::ascii($value);
        $value = str_replace(['&', '*'], ['and', ''], $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;
        $value = preg_replace('/[^a-zA-Z0-9 ]+/', ' ', $value) ?? $value;

        return Str::lower(trim($value));
    }
}
