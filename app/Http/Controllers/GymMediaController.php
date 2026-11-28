<?php

namespace App\Http\Controllers;

use App\Models\Gym;
use App\Services\ServerConnector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class GymMediaController extends Controller
{
    public function logo(Request $request, Gym $gym): Response
    {
        return $this->streamGymMedia($gym, 'logo_path', 'logo');
    }

    public function publicLogo(Request $request, Gym $gym): Response
    {
        return $this->streamGymMedia(
            $gym,
            'logo_path',
            'logo',
            authorize: false,
            cacheControl: 'public, max-age=3600'
        );
    }

    /**
     * The logo for dark backgrounds. A gym that never uploaded a light version
     * gets its main logo here, so callers never have to check which one exists.
     */
    public function lightLogo(Request $request, Gym $gym): Response
    {
        if (! $gym->logo_light_path) {
            return $this->logo($request, $gym);
        }

        return $this->streamGymMedia($gym, 'logo_light_path', 'logo_light');
    }

    public function publicLightLogo(Request $request, Gym $gym): Response
    {
        if (! $gym->logo_light_path) {
            return $this->publicLogo($request, $gym);
        }

        return $this->streamGymMedia(
            $gym,
            'logo_light_path',
            'logo_light',
            authorize: false,
            cacheControl: 'public, max-age=3600'
        );
    }

    public function banner(Request $request, Gym $gym): Response
    {
        return $this->streamGymMedia($gym, 'banner_path', 'banner');
    }

    private function streamGymMedia(
        Gym $gym,
        string $pathField,
        string $media,
        bool $authorize = true,
        string $cacheControl = 'private, no-store, max-age=0',
    ): Response
    {
        if ($authorize) {
            $this->authorize('view', $gym);
        }

        $path = $this->resolveGymMediaPath($gym, $pathField);

        if ($path !== null && Storage::disk('local')->exists($path)) {
            return $this->streamFromDisk($path, $cacheControl);
        }

        if ($path !== null) {
            $remote = $this->fetchRemoteGymMedia($gym, $media);
            if ($remote !== null) {
                return response($remote['binary'], 200, [
                    'Content-Type' => $remote['content_type'],
                    'Cache-Control' => $cacheControl,
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }

        // A light logo whose file has gone missing falls back to the main one.
        if ($media === 'logo_light') {
            return $this->streamGymMedia($gym, 'logo_path', 'logo', authorize: false, cacheControl: $cacheControl);
        }

        if ($media === 'logo') {
            return $this->streamBundledLogoFallback($cacheControl);
        }

        abort(404);
    }

    private function streamFromDisk(string $path, string $cacheControl): Response
    {
        $disk = Storage::disk('local');
        $path = ltrim($path, '/');

        if ($path === '' || !$disk->exists($path)) {
            abort(404);
        }

        $absolutePath = $disk->path($path);
        $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
        $contentType = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return response()->stream(function () use ($absolutePath) {
            $handle = fopen($absolutePath, 'rb');

            if ($handle === false) {
                return;
            }

            while (!feof($handle)) {
                echo fread($handle, 1024 * 128);
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function resolveGymMediaPath(Gym $gym, string $pathField): ?string
    {
        $path = ltrim((string) ($gym->{$pathField} ?? ''), '/');
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        if (preg_match('/^gyms\/(\d+)\//', $path, $matches) === 1) {
            $pathGymId = (int) ($matches[1] ?? 0);
            if ($pathGymId > 0 && $pathGymId !== (int) $gym->id) {
                return null;
            }
        }

        return $path;
    }

    private function streamBundledLogoFallback(string $cacheControl): Response
    {
        $fallbackPath = public_path('images/logo-black.png');
        if (!is_file($fallbackPath)) {
            abort(404);
        }

        return response()->stream(function () use ($fallbackPath) {
            $handle = fopen($fallbackPath, 'rb');

            if ($handle === false) {
                return;
            }

            while (!feof($handle)) {
                echo fread($handle, 1024 * 128);
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Fetch gym media from the owning remote node when this node does not have
     * the media file on local disk (common on admin nodes rendering remote gyms).
     *
     * @return array{binary: string, content_type: string}|null
     */
    private function fetchRemoteGymMedia(Gym $gym, string $media): ?array
    {
        if (config('cluster.node_role') !== 'admin') {
            return null;
        }

        $node = $gym->serverNode;
        if (!$node || $node->is_admin_node) {
            return null;
        }

        try {
            $response = app(ServerConnector::class)
                ->toNode($node)
                ->timeout(10)
                ->post('/api/internal/gym-media', [
                    'gym_uuid' => $gym->uuid,
                    'media' => $media,
                ]);

            if (!$response->successful() || !$response->json('success')) {
                return null;
            }

            $payload = (string) $response->json('data', '');
            if ($payload === '') {
                return null;
            }

            $binary = base64_decode($payload, true);
            if ($binary === false) {
                return null;
            }

            return [
                'binary' => $binary,
                'content_type' => (string) $response->json('content_type', 'image/jpeg'),
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
