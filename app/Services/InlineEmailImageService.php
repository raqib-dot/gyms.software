<?php

namespace App\Services;

use App\Models\Gym;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

class InlineEmailImageService
{
    public function __construct(
        private readonly ServerConnector $serverConnector,
    ) {}

    public function embedHostedImages(Email $message): void
    {
        $html = $message->getHtmlBody();

        if (!is_string($html) || trim($html) === '') {
            return;
        }

        $cache = [];

        $rewrittenHtml = $this->rewriteImageAttributes($html, $message, $cache);
        $rewrittenHtml = $this->rewriteBackgroundAttributes($rewrittenHtml, $message, $cache);
        $rewrittenHtml = $this->rewriteCssUrls($rewrittenHtml, $message, $cache);

        if ($rewrittenHtml !== $html) {
            $message->html($rewrittenHtml, $message->getHtmlCharset() ?? 'utf-8');
        }
    }

    private function rewriteImageAttributes(string $html, Email $message, array &$cache): string
    {
        return preg_replace_callback(
            '/(<img\b[^>]*\bsrc\s*=\s*)(["\'])(.*?)\2/i',
            function (array $matches) use ($message, &$cache): string {
                return $this->replaceUrlMatch($matches, 3, $message, $cache);
            },
            $html
        ) ?? $html;
    }

    private function rewriteBackgroundAttributes(string $html, Email $message, array &$cache): string
    {
        return preg_replace_callback(
            '/(\bbackground\s*=\s*)(["\'])(.*?)\2/i',
            function (array $matches) use ($message, &$cache): string {
                return $this->replaceUrlMatch($matches, 3, $message, $cache);
            },
            $html
        ) ?? $html;
    }

    private function rewriteCssUrls(string $html, Email $message, array &$cache): string
    {
        return preg_replace_callback(
            '/(url\(\s*)(["\']?)([^)"\']+)\2(\s*\))/i',
            function (array $matches) use ($message, &$cache): string {
                $embeddedUrl = $this->embedUrl($matches[3], $message, $cache);

                if ($embeddedUrl === null) {
                    return $matches[0];
                }

                return $matches[1] . $matches[2] . $embeddedUrl . $matches[2] . $matches[4];
            },
            $html
        ) ?? $html;
    }

    private function replaceUrlMatch(array $matches, int $urlIndex, Email $message, array &$cache): string
    {
        $embeddedUrl = $this->embedUrl($matches[$urlIndex], $message, $cache);

        if ($embeddedUrl === null) {
            return $matches[0];
        }

        // The closing quote is a regex backreference, not a captured group.
        // Keep it or the next attribute becomes part of the CID URL.
        return $matches[1].$matches[2].$embeddedUrl.$matches[2];
    }

    private function embedUrl(string $url, Email $message, array &$cache): ?string
    {
        $normalizedUrl = $this->normalizeUrl($url);

        if ($normalizedUrl === null) {
            return null;
        }

        if (array_key_exists($normalizedUrl, $cache)) {
            return $cache[$normalizedUrl];
        }

        $image = $this->resolveHostedImage($normalizedUrl);

        if ($image === null) {
            $cache[$normalizedUrl] = null;

            return null;
        }

        $cid = hash('sha256', $normalizedUrl) . '@gyms.software.inline';

        $part = isset($image['path'])
            ? DataPart::fromPath($image['path'], $image['name'], $image['content_type'])
            : new DataPart($image['body'], $image['name'], $image['content_type']);

        $message->addPart($part->asInline()->setContentId($cid));

        return $cache[$normalizedUrl] = 'cid:' . $cid;
    }

    private function normalizeUrl(string $url): ?string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($url === '') {
            return null;
        }

        if (Str::startsWith($url, ['cid:', 'data:', 'mailto:', '#'])) {
            return null;
        }

        if (Str::startsWith($url, '//')) {
            $scheme = (string) (parse_url((string) config('app.url', ''), PHP_URL_SCHEME) ?: 'https');
            $url = $scheme . ':' . $url;
        }

        return $url;
    }

    /**
     * @return array{name:string,content_type:string,path?:string,body?:string}|null
     */
    private function resolveHostedImage(string $url): ?array
    {
        if (Str::startsWith($url, ['/images/', 'images/', '/storage/', 'storage/', '/gyms/', 'gyms/'])) {
            return $this->resolveImagePathReference('/' . ltrim($url, '/'));
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $appHost = strtolower((string) parse_url((string) config('app.url', ''), PHP_URL_HOST));
        $urlHost = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($appHost === '' || $urlHost === '' || $appHost !== $urlHost) {
            return null;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);

        return $this->resolveImagePathReference($path);
    }

    /**
     * @return array{name:string,content_type:string,path?:string,body?:string}|null
     */
    private function resolveImagePathReference(string $path): ?array
    {
        $path = '/' . ltrim(rawurldecode($path), '/');

        if ($path === '/' || str_contains($path, '..')) {
            return null;
        }

        if (Str::startsWith($path, '/images/')) {
            $absolutePath = public_path(ltrim($path, '/'));

            return $this->fileImageDetails($absolutePath);
        }

        if (Str::startsWith($path, '/storage/')) {
            $publicPath = public_path(ltrim($path, '/'));
            if (is_file($publicPath)) {
                return $this->fileImageDetails($publicPath);
            }

            $storageRelativePath = ltrim(Str::after($path, '/storage/'), '/');
            $storagePath = storage_path('app/public/' . $storageRelativePath);

            return $this->fileImageDetails($storagePath);
        }

        if (preg_match('#^/gyms/([^/]+)/(public-logo|logo|banner)$#', $path, $matches) === 1) {
            $gym = $this->findGymByRouteKey(rawurldecode((string) $matches[1]));

            if (!$gym instanceof Gym) {
                return null;
            }

            $media = (string) $matches[2];

            return match ($media) {
                'public-logo', 'logo' => $this->resolveGymMediaImage($gym, 'logo_path', 'logo', true),
                'banner' => $this->resolveGymMediaImage($gym, 'banner_path', 'banner', false),
                default => null,
            };
        }

        return null;
    }

    private function findGymByRouteKey(string $routeKey): ?Gym
    {
        if ($routeKey === '') {
            return null;
        }

        if (ctype_digit($routeKey)) {
            return Gym::query()->find((int) $routeKey);
        }

        return Gym::query()->where('slug', $routeKey)->first();
    }

    /**
     * @return array{name:string,content_type:string,path?:string,body?:string}|null
     */
    private function resolveGymMediaImage(
        Gym $gym,
        string $pathField,
        string $media,
        bool $allowLogoFallback,
    ): ?array {
        $path = $this->normalizeGymMediaPath($gym, $pathField);

        if ($path !== null && Storage::disk('local')->exists($path)) {
            return $this->fileImageDetails(Storage::disk('local')->path($path));
        }

        if ($path !== null) {
            $remote = $this->fetchRemoteGymMedia($gym, $media);
            if ($remote !== null) {
                return $remote;
            }
        }

        if ($allowLogoFallback) {
            return $this->fileImageDetails(public_path('images/logo-black.png'));
        }

        return null;
    }

    private function normalizeGymMediaPath(Gym $gym, string $pathField): ?string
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

    /**
     * @return array{name:string,content_type:string,path:string}|null
     */
    private function fileImageDetails(string $absolutePath): ?array
    {
        if (!is_file($absolutePath)) {
            return null;
        }

        $contentType = $this->detectImageContentType($absolutePath);
        if (!str_starts_with($contentType, 'image/')) {
            return null;
        }

        return [
            'name' => basename($absolutePath),
            'content_type' => $contentType,
            'path' => $absolutePath,
        ];
    }

    /**
     * @return array{name:string,content_type:string,body:string}|null
     */
    private function fetchRemoteGymMedia(Gym $gym, string $media): ?array
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return null;
        }

        $node = $gym->serverNode;
        if (!$node || $node->is_admin_node) {
            return null;
        }

        try {
            $response = $this->serverConnector
                ->toNode($node)
                ->timeout(10)
                ->post('/api/internal/gym-media', [
                    'gym_uuid' => $gym->uuid,
                    'media' => $media,
                ]);
        } catch (\Throwable) {
            return null;
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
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

        $contentType = trim((string) $response->json('content_type', 'image/jpeg'));
        if (!str_starts_with($contentType, 'image/')) {
            return null;
        }

        $extension = $this->extensionForContentType($contentType);

        return [
            'name' => $media . ($extension !== '' ? '.' . $extension : ''),
            'content_type' => $contentType,
            'body' => $binary,
        ];
    }

    private function detectImageContentType(string $absolutePath): string
    {
        $detected = @mime_content_type($absolutePath);

        if (is_string($detected) && str_starts_with($detected, 'image/')) {
            return $detected;
        }

        return match (strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'bmp' => 'image/bmp',
            'avif' => 'image/avif',
            default => 'application/octet-stream',
        };
    }

    private function extensionForContentType(string $contentType): string
    {
        return match (strtolower($contentType)) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/svg+xml' => 'svg',
            'image/bmp' => 'bmp',
            'image/avif' => 'avif',
            default => 'img',
        };
    }
}
