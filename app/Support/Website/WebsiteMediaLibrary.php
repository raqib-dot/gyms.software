<?php

namespace App\Support\Website;

use App\Models\Gym;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class WebsiteMediaLibrary
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function library(Gym $gym): array
    {
        $library = data_get($gym->settings, 'website.media.library', []);

        return is_array($library) ? array_values($library) : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function stagedAssets(Gym $gym): array
    {
        $directory = $this->stagedDirectory($gym);

        if (!Storage::disk('public')->exists($directory)) {
            return [];
        }

        $metadataFiles = array_values(array_filter(
            Storage::disk('public')->files($directory),
            static fn (string $path): bool => str_ends_with($path, '.json')
        ));

        $assets = [];

        foreach ($metadataFiles as $metadataFile) {
            $decoded = json_decode((string) Storage::disk('public')->get($metadataFile), true);

            if (!is_array($decoded)) {
                continue;
            }

            $assets[] = $decoded;
        }

        usort(
            $assets,
            static fn (array $left, array $right): int => strcmp(
                (string) ($left['token'] ?? ''),
                (string) ($right['token'] ?? '')
            )
        );

        return $assets;
    }

    /**
     * @return array<string, mixed>
     */
    public function stageUpload(Gym $gym, UploadedFile $file): array
    {
        $token = (string) Str::lower(Str::ulid());
        $extension = strtolower((string) ($file->extension() ?: $file->clientExtension() ?: 'jpg'));
        $stagedDirectory = $this->stagedDirectory($gym);
        $filePath = "{$stagedDirectory}/{$token}.{$extension}";

        [$width, $height] = $this->imageDimensions($file->getRealPath());

        Storage::disk('public')->putFileAs($stagedDirectory, $file, "{$token}.{$extension}");

        $payload = [
            'token' => $token,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?: 'image/jpeg',
            'extension' => $extension,
            'width' => $width,
            'height' => $height,
            'orientation' => $width >= $height ? 'landscape' : 'portrait',
            'path' => $filePath,
            'preview_url' => Storage::disk('public')->url($filePath),
        ];

        Storage::disk('public')->put(
            $this->stagedMetadataPath($gym, $token),
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );

        return $payload;
    }

    public function deleteStagedUpload(Gym $gym, string $token): void
    {
        $staged = $this->stagedAsset($gym, $token);

        if ($staged === null) {
            return;
        }

        Storage::disk('public')->delete([
            (string) ($staged['path'] ?? ''),
            $this->stagedMetadataPath($gym, $token),
        ]);
    }

    /**
     * @param  array<int, string>  $tokens
     * @return array<int, array<string, mixed>>
     */
    public function promoteStagedUploads(Gym $gym, array $tokens): array
    {
        return $this->promoteStagedUploadsResult($gym, $tokens)['library'];
    }

    /**
     * @param  array<int, string>  $tokens
     * @return array{library: array<int, array<string, mixed>>, promoted: array<string, array<string, mixed>>}
     */
    public function promoteStagedUploadsResult(Gym $gym, array $tokens): array
    {
        $library = $this->library($gym);
        $promoted = [];

        foreach ($tokens as $token) {
            $staged = $this->stagedAsset($gym, (string) $token);

            if ($staged === null) {
                continue;
            }

            $assetId = 'upload-' . Str::lower((string) Str::ulid());
            $extension = (string) ($staged['extension'] ?? 'jpg');
            $libraryPath = "{$this->libraryDirectory($gym)}/{$assetId}.{$extension}";

            Storage::disk('public')->move((string) $staged['path'], $libraryPath);
            Storage::disk('public')->delete($this->stagedMetadataPath($gym, (string) $staged['token']));

            $asset = [
                'id' => $assetId,
                'source' => 'upload',
                'original_name' => (string) ($staged['original_name'] ?? ''),
                'mime_type' => (string) ($staged['mime_type'] ?? 'image/jpeg'),
                'width' => (int) ($staged['width'] ?? 0),
                'height' => (int) ($staged['height'] ?? 0),
                'orientation' => (string) ($staged['orientation'] ?? 'landscape'),
                'path' => $libraryPath,
                'preview_url' => Storage::disk('public')->url($libraryPath),
            ];

            $library[] = $asset;
            $promoted[(string) $staged['token']] = $asset;
        }

        return [
            'library' => $library,
            'promoted' => $promoted,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function stagedAsset(Gym $gym, string $token): ?array
    {
        $path = $this->stagedMetadataPath($gym, $token);

        if (!Storage::disk('public')->exists($path)) {
            return null;
        }

        $decoded = json_decode((string) Storage::disk('public')->get($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function stagedDirectory(Gym $gym): string
    {
        return "website/{$gym->id}/staged";
    }

    private function libraryDirectory(Gym $gym): string
    {
        return "website/{$gym->id}/library";
    }

    private function stagedMetadataPath(Gym $gym, string $token): string
    {
        return "{$this->stagedDirectory($gym)}/{$token}.json";
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function imageDimensions(?string $path): array
    {
        if (!is_string($path) || $path === '') {
            return [0, 0];
        }

        $dimensions = @getimagesize($path);

        if (!is_array($dimensions)) {
            return [0, 0];
        }

        return [
            (int) ($dimensions[0] ?? 0),
            (int) ($dimensions[1] ?? 0),
        ];
    }
}
