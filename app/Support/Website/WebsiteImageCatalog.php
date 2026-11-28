<?php

namespace App\Support\Website;

final class WebsiteImageCatalog
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        $manifestPath = base_path('docs/website-assets/catalog-manifest.json');

        if (!is_file($manifestPath)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($manifestPath), true);

        if (!is_array($decoded)) {
            return [];
        }

        $assets = $decoded['assets'] ?? [];

        return is_array($assets) ? array_values($assets) : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $asset) {
            if (($asset['id'] ?? null) === $id) {
                return $asset;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forSlot(string $slotId, ?string $templateKey = null): array
    {
        return array_values(array_filter(
            $this->all(),
            static function (array $asset) use ($slotId, $templateKey): bool {
                $slots = $asset['slots'] ?? [];
                $templateKeys = $asset['template_keys'] ?? [];

                if (!is_array($slots) || !in_array($slotId, $slots, true)) {
                    return false;
                }

                if ($templateKey === null) {
                    return true;
                }

                return is_array($templateKeys) && in_array($templateKey, $templateKeys, true);
            }
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recommendedForSlot(string $slotId, ?string $templateKey = null): array
    {
        return array_values(array_filter(
            $this->forSlot($slotId, $templateKey),
            static fn (array $asset): bool => in_array($slotId, $asset['recommended_for'] ?? [], true)
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function defaultForSlot(string $slotId, ?string $templateKey = null): ?array
    {
        $recommended = $this->recommendedForSlot($slotId, $templateKey);

        if ($recommended !== []) {
            return $recommended[0];
        }

        $assets = $this->forSlot($slotId, $templateKey);

        return $assets[0] ?? null;
    }
}
