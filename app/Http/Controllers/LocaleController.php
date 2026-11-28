<?php

namespace App\Http\Controllers;

use App\Services\LocaleResolver;
use App\Support\TenantHostContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\ValidationException;

class LocaleController extends Controller
{
    public function update(Request $request, LocaleResolver $resolver): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string'],
            'redirect_to' => ['nullable', 'string', 'max:2048'],
        ]);

        $locale = $resolver->normalizeToSupported((string) $validated['locale']);
        if ($locale === null) {
            throw ValidationException::withMessages([
                'locale' => __('validation.in', ['attribute' => 'locale']),
            ]);
        }

        App::setLocale($locale);

        if ($request->hasSession()) {
            $request->session()->put($resolver->sessionKey(), $locale);
        }

        Cookie::queue(cookie()->forever($resolver->cookieKey(), $locale));

        if ((bool) config('localization.persist_user_preference', true) && $request->user()) {
            $request->user()->forceFill([
                'preferred_language' => $locale,
            ])->save();
        }

        $redirectTarget = $this->safeRedirectTarget($request, (string) ($validated['redirect_to'] ?? ''));
        $tenantHostContext = app()->bound(TenantHostContext::class)
            ? app(TenantHostContext::class)
            : null;
        $isTenantHost = $tenantHostContext instanceof TenantHostContext && $tenantHostContext->isTenantHost();
        $redirectTarget = $this->normalizeRedirectPathToLocale($redirectTarget, $locale, $resolver, $isTenantHost);

        return redirect()
            ->to($redirectTarget)
            ->with('success', __('common.language_updated'));
    }

    private function safeRedirectTarget(Request $request, string $candidate): string
    {
        $candidate = trim($candidate);
        if ($candidate !== '' && str_starts_with($candidate, '/') && ! str_starts_with($candidate, '//')) {
            return $candidate;
        }

        $previous = url()->previous();
        if ($this->isSameHostUrl($request, $previous)) {
            return $previous;
        }

        $tenantHostContext = app()->bound(TenantHostContext::class)
            ? app(TenantHostContext::class)
            : null;

        if ($tenantHostContext instanceof TenantHostContext && $tenantHostContext->isMasterHost()) {
            return route('home.localized', [
                'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
            ]);
        }

        return route('home');
    }

    private function isSameHostUrl(Request $request, ?string $url): bool
    {
        if (! is_string($url) || trim($url) === '') {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($host === '') {
            return true;
        }

        return $host === strtolower(trim((string) $request->getHost()));
    }

    private function normalizeRedirectPathToLocale(
        string $target,
        string $locale,
        LocaleResolver $resolver,
        bool $isTenantHost = false
    ): string {
        $parts = parse_url($target);
        if (! is_array($parts)) {
            return $target;
        }

        $path = (string) ($parts['path'] ?? '');
        if ($path === '' || ! str_starts_with($path, '/')) {
            return $target;
        }

        $query = isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== ''
            ? '?'.$parts['query']
            : '';
        $fragment = isset($parts['fragment']) && is_string($parts['fragment']) && $parts['fragment'] !== ''
            ? '#'.$parts['fragment']
            : '';

        $segments = array_values(array_filter(explode('/', ltrim($path, '/')), static fn (string $segment): bool => $segment !== ''));
        $supportedSegments = $resolver->supportedLocaleSegments();
        $newLocaleSegment = $resolver->toUrlSegment($locale);

        // Already locale-prefixed — swap the segment (works for both surfaces).
        if ($segments !== [] && in_array(strtolower($segments[0]), $supportedSegments, true)) {
            $segments[0] = $newLocaleSegment;

            return '/'.implode('/', $segments).$query.$fragment;
        }

        $firstSegment = strtolower((string) ($segments[0] ?? ''));

        if ($isTenantHost) {
            if ($firstSegment === '') {
                return '/'.$query.$fragment;
            }

            $publicTenantSegments = ['', 'classes', 'facilities', 'memberships', 'contact'];
            if (in_array($firstSegment, $publicTenantSegments, true)) {
                return '/'.trim($newLocaleSegment.'/'.ltrim($path, '/'), '/').$query.$fragment;
            }

            return $target;
        }

        $publicMasterSegments = ['', 'pricing', 'plans', 'privacy', 'terms', 'contact'];
        if (in_array($firstSegment, $publicMasterSegments, true)) {
            return '/'.trim($newLocaleSegment.'/'.ltrim($path, '/'), '/').$query.$fragment;
        }

        return $target;
    }
}
