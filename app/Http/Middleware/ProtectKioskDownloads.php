<?php

namespace App\Http\Middleware;

use App\Services\KioskDownloadAccess;
use App\Services\LocaleResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProtectKioskDownloads
{
    public function __construct(private readonly KioskDownloadAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('resources.downloads.download', 'resources.downloads.latest') && ! $this->access->isUnlocked($request)) {
            $response = redirect()->route('resources.downloads.localized', [
                'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
            ]);
        } else {
            $response = $next($request);
        }

        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
