<?php

namespace App\Http\Middleware;

use App\Services\LocaleResolver;
use App\Support\TenantHostContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On tenant hosts, redirect public page GET requests that lack a locale
 * prefix to their locale-prefixed equivalents.
 *
 * /          → /en
 * /classes   → /en/classes
 * /memberships/checkout → /en/memberships/checkout
 */
class TenantLocalePrefixRedirect
{
    /** Public first-path-segments on the tenant website that need a locale prefix. */
    private const PUBLIC_PREFIXES = ['classes', 'facilities', 'memberships', 'contact'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->bound(TenantHostContext::class) || ! app(TenantHostContext::class)->isTenantHost()) {
            return $next($request);
        }

        if (! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $path = $request->getPathInfo();
        $segments = array_values(array_filter(
            explode('/', ltrim($path, '/')),
            static fn (string $s): bool => $s !== ''
        ));

        $resolver = app(LocaleResolver::class);
        $supportedSegments = $resolver->supportedLocaleSegments();

        // Already locale-prefixed — pass through.
        if ($segments !== [] && in_array(strtolower($segments[0]), $supportedSegments, true)) {
            return $next($request);
        }

        // Only redirect root ("/") and known public tenant page paths.
        $isRoot = $segments === [];
        $isPublicPage = $segments !== [] && in_array($segments[0], self::PUBLIC_PREFIXES, true);

        if (! $isRoot && ! $isPublicPage) {
            return $next($request);
        }

        $locale = $resolver->toUrlSegment(app()->getLocale());
        $newPath = '/'.$locale.($path === '/' ? '' : $path);

        $queryString = $request->getQueryString();
        if ($queryString !== null && $queryString !== '') {
            $newPath .= '?'.$queryString;
        }

        // 302, never 301: which locale this lands on depends on the visitor —
        // the language they picked, the country they are in, the languages
        // their browser asks for. A browser that filed the answer as permanent
        // would keep sending itself to that one language without asking again,
        // so a later switch would never reach the unprefixed address.
        return redirect($newPath, 302)
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Vary', 'Accept-Language, Cookie');
    }
}
