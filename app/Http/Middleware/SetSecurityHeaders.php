<?php

namespace App\Http\Middleware;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Support\CspNonce;
use App\Support\GoogleAnalyticsTag;
use App\Support\TenantHostContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SetSecurityHeaders
{
    public function __construct(
        private readonly CspNonce $nonce,
        private readonly GoogleAnalyticsTag $googleAnalytics,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = $this->nonce->renew();
        $this->googleAnalytics->forgetRendered();
        Vite::useCspNonce($nonce);

        /** @var Response $response */
        $response = $next($request);

        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('X-Frame-Options', 'SAMEORIGIN');
        $headers->set('Permissions-Policy', "camera=(self), geolocation=(), microphone=(), payment=(self), serial=(), usb=()");

        if ($this->isHtmlResponse($response)) {
            $headers->set('Content-Security-Policy', $this->contentSecurityPolicyValue($request, $nonce));
            $this->applyNoStoreHeadersForAuthPages($request, $response);
        }

        $this->applyNoStoreHeadersForPrivateAdminSurfaces($request, $response);

        return $response;
    }

    private function isHtmlResponse(Response $response): bool
    {
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));

        return str_contains($contentType, 'text/html');
    }

    private function contentSecurityPolicyValue(Request $request, string $nonce): string
    {
        $mailcastOrigins = $this->mailcastOrigins();
        // Google's hosts are allowed only on a page that rendered the Google
        // Analytics tag, so dashboards and admin pages keep the tighter policy.
        $googleAnalytics = $this->googleAnalytics->wasRendered();
        // The till is the only surface that loads Stripe.js in the browser:
        // its card-without-a-reader panel mounts Stripe Elements. Reader
        // payments are driven server-side and need none of this, so the rest
        // of the app keeps the tighter policy, exactly as it does for Google.
        $stripeJs = $request->routeIs('pos.*');
        $scriptSources = array_values(array_unique(array_merge(
            ["'self'", "'nonce-{$nonce}'"],
            (array) config('csp.script_origins', []),
            $mailcastOrigins,
            $googleAnalytics ? GoogleAnalyticsTag::SCRIPT_SOURCES : [],
            $stripeJs ? ['https://js.stripe.com'] : [],
        )));
        $connectSources = array_values(array_unique(array_merge(
            $this->connectSources($mailcastOrigins),
            $googleAnalytics ? GoogleAnalyticsTag::CONNECT_SOURCES : [],
            $stripeJs ? ['https://api.stripe.com'] : [],
        )));

        return implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "frame-ancestors 'self'",
            'form-action ' . $this->formActionDirectiveValue($request),
            "object-src 'none'",
            'script-src '.$this->sourceList($scriptSources),
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net https://cdn.jsdelivr.net",
            "font-src 'self' data: https://fonts.bunny.net",
            "img-src 'self' data: blob: https:",
            'connect-src '.$this->sourceList($connectSources),
            'frame-src ' . implode(' ', array_values(array_unique(array_merge([
                "'self'",
                'https://challenges.cloudflare.com',
            ], $mailcastOrigins,
                $googleAnalytics ? GoogleAnalyticsTag::FRAME_SOURCES : [],
                // Stripe Elements renders the card field in its own iframe.
                $stripeJs ? ['https://js.stripe.com', 'https://hooks.stripe.com'] : [],
            )))),
            "worker-src 'self' blob:",
        ]);
    }

    /**
     * @param  list<string>  $mailcastOrigins
     * @return list<string>
     */
    private function connectSources(array $mailcastOrigins): array
    {
        $candidates = array_merge(
            (array) config('csp.connect_origins', []),
            $mailcastOrigins,
            [
                config('kiosk.fingerprint_ws_url'),
                $this->broadcastingOrigin(),
            ],
        );

        if (app()->environment(['local', 'testing'])) {
            $candidates = array_merge(
                $candidates,
                (array) config('csp.development_connect_origins', []),
            );
        }

        $origins = ["'self'"];
        foreach ($candidates as $candidate) {
            $origin = $this->connectOrigin($candidate);
            if ($origin !== null) {
                $origins[] = $origin;
            }
        }

        return array_values(array_unique($origins));
    }

    private function broadcastingOrigin(): ?string
    {
        $connection = trim((string) config('broadcasting.default', ''));
        if ($connection === '') {
            return null;
        }

        $options = config("broadcasting.connections.{$connection}.options", []);
        if (! is_array($options)) {
            return null;
        }

        $scheme = trim((string) ($options['scheme'] ?? ''));
        $host = trim((string) ($options['host'] ?? ''));
        if ($scheme === '' || $host === '') {
            return null;
        }

        $origin = $scheme.'://'.$host;
        if (isset($options['port']) && is_numeric($options['port'])) {
            $origin .= ':'.(int) $options['port'];
        }

        return $origin;
    }

    private function connectOrigin(mixed $candidate): ?string
    {
        if (! is_string($candidate) || trim($candidate) === '') {
            return null;
        }

        $parts = parse_url(trim($candidate));
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        if (! in_array($scheme, ['http', 'https', 'ws', 'wss'], true) || $host === '' || str_contains($host, '*')) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        if ($path !== '' && $path !== '/') {
            return null;
        }

        $origin = $scheme.'://'.$host;
        if (isset($parts['port'])) {
            $origin .= ':'.(int) $parts['port'];
        }

        return $origin;
    }

    /**
     * @param  array<int,mixed>  $sources
     */
    private function sourceList(array $sources): string
    {
        return implode(' ', array_values(array_unique(array_filter(
            $sources,
            static fn (mixed $source): bool => is_string($source) && trim($source) !== '',
        ))));
    }

    private function formActionDirectiveValue(Request $request): string
    {
        $sources = [
            "'self'",
            // Registration and billing flows redirect POST submissions to Stripe-hosted checkout.
            'https://checkout.stripe.com',
            'https://billing.stripe.com',
            // Member billing setup redirects POST submissions to GoCardless-hosted authorization pages.
            'https://pay-sandbox.gocardless.com',
            'https://pay.gocardless.com',
        ];

        $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', ''), '.'));
        if ($baseDomain !== '') {
            $sources[] = 'https://*.' . $baseDomain;
        }

        $candidateUrls = [
            $request->getSchemeAndHttpHost(),
        ];

        $tenantCanonicalOrigin = $this->tenantCanonicalOrigin($request);
        if ($tenantCanonicalOrigin !== null) {
            $candidateUrls[] = $tenantCanonicalOrigin;
        }

        foreach ($this->registeredServerNodeUrls() as $nodeUrl) {
            $candidateUrls[] = $nodeUrl;
        }

        foreach ($candidateUrls as $candidateUrl) {
            $origin = $this->originFromUrl($candidateUrl);
            if ($origin === null) {
                continue;
            }

            $sources[] = $origin;
        }

        if (app()->environment(['local', 'testing'])) {
            $sources[] = 'http://localhost:*';
            $sources[] = 'http://127.0.0.1:*';
        }

        return implode(' ', array_values(array_unique($sources)));
    }

    private function tenantCanonicalOrigin(Request $request): ?string
    {
        $scheme = $request->isSecure() ? 'https' : 'http';

        try {
            if (app()->bound(TenantHostContext::class)) {
                $context = app(TenantHostContext::class);
                if ($context instanceof TenantHostContext) {
                    $canonicalHost = strtolower(trim((string) ($context->canonicalHost ?? '')));
                    if ($canonicalHost !== '') {
                        return $scheme . '://' . $canonicalHost;
                    }
                }
            }
        } catch (\Throwable) {
            // Best effort only.
        }

        try {
            $gym = app()->bound('current_gym_model') ? app('current_gym_model') : null;
            if (is_object($gym)) {
                $customDomain = strtolower(trim((string) data_get($gym, 'custom_domain', '')));
                if ($customDomain !== '') {
                    return $scheme . '://' . $customDomain;
                }

                $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', '')));
                $subdomain = strtolower(trim((string) data_get($gym, 'subdomain', '')));
                if ($subdomain === '') {
                    $subdomain = strtolower(trim((string) data_get($gym, 'slug', '')));
                }

                if ($baseDomain !== '' && $subdomain !== '') {
                    return $scheme . '://' . $subdomain . '.' . $baseDomain;
                }
            }
        } catch (\Throwable) {
            // Best effort only.
        }

        try {
            $user = $request->user()
                ?? Auth::guard('web')->user()
                ?? Auth::guard('admin')->user()
                ?? Auth::user();
            $gymId = is_object($user) && is_numeric(data_get($user, 'gym_id'))
                ? (int) data_get($user, 'gym_id')
                : null;

            if ($gymId !== null && $gymId > 0) {
                $gym = Gym::withoutGlobalScopes()->find($gymId);
                $customDomain = strtolower(trim((string) data_get($gym, 'custom_domain', '')));
                if ($customDomain !== '') {
                    return $scheme . '://' . $customDomain;
                }

                $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', '')));
                $subdomain = strtolower(trim((string) data_get($gym, 'subdomain', '')));
                if ($subdomain === '') {
                    $subdomain = strtolower(trim((string) data_get($gym, 'slug', '')));
                }

                if ($baseDomain !== '' && $subdomain !== '') {
                    return $scheme . '://' . $subdomain . '.' . $baseDomain;
                }
            }
        } catch (\Throwable) {
            // Best effort only.
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function registeredServerNodeUrls(): array
    {
        try {
            return ServerNode::query()
                ->whereNotNull('url')
                ->pluck('url')
                ->map(static fn (mixed $url): string => is_string($url) ? trim($url) : '')
                ->filter(static fn (string $url): bool => $url !== '')
                ->values()
                ->all();
        } catch (\Throwable) {
            // Avoid failing response rendering if the DB is unavailable.
            return [];
        }
    }

    private function originFromUrl(string $url): ?string
    {
        if (trim($url) === '') {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme === '' || $host === '') {
            return null;
        }

        $origin = $scheme . '://' . $host;

        if (isset($parts['port']) && is_numeric($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }

        return $origin;
    }

    private function applyNoStoreHeadersForAuthPages(Request $request, Response $response): void
    {
        if (!$request->isMethod('GET')) {
            return;
        }

        $routeName = (string) ($request->route()?->getName() ?? '');
        $authRouteNames = [
            'login',
            'admin.login',
            'gym.login',
            'member.login',
            'cluster.auth.login',
            'two-factor.challenge',
            'password.request',
            'password.reset',
        ];

        $isAuthPage = in_array($routeName, $authRouteNames, true)
            || $request->is('login')
            || $request->is('admin/login')
            || $request->is('gym/login')
            || $request->is('member/login')
            || $request->is('auth/cluster/login')
            || $request->is('two-factor-challenge')
            || $request->is('forgot-password')
            || $request->is('reset-password/*');

        if (!$isAuthPage) {
            return;
        }

        $headers = $response->headers;
        $headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $headers->set('Pragma', 'no-cache');
        $headers->set('Expires', 'Thu, 01 Jan 1970 00:00:00 GMT');
    }

    private function applyNoStoreHeadersForPrivateAdminSurfaces(Request $request, Response $response): void
    {
        if (!$this->isPrivateAdminSurface($request)) {
            return;
        }

        $headers = $response->headers;
        $headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0');
        $headers->set('CDN-Cache-Control', 'no-store');
        $headers->set('Cloudflare-CDN-Cache-Control', 'no-store');
        $headers->set('Pragma', 'no-cache');
        $headers->set('Expires', 'Thu, 01 Jan 1970 00:00:00 GMT');
    }

    private function isPrivateAdminSurface(Request $request): bool
    {
        // Member portal pages carry the member's gate QR code and door PIN.
        // Without no-store the browser keeps them in its back/forward cache,
        // so after a member logs out on a shared phone or PC the next person
        // presses Back and gets the pages, PIN and all, without the server
        // being asked.
        return $request->is('member')
            || $request->is('member/*')
            || $request->is('api/super-admin')
            || $request->is('api/super-admin/*')
            || $request->is('super-admin')
            || $request->is('super-admin/*')
            || $request->is('admin')
            || $request->is('admin/*')
            || $request->is('dashboard')
            || $request->is('dashboard/*');
    }

    /**
     * @return list<string>
     */
    private function mailcastOrigins(): array
    {
        $origins = [];

        foreach ([
            'https://mailcast.co',
            config('services.mailcast.base_url', 'https://mailcast.co'),
            $this->storedMailcastBaseUrl(),
        ] as $candidate) {
            if (!is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $origin = $this->originFromUrl($candidate);
            if ($origin !== null) {
                $origins[] = $origin;
            }
        }

        return array_values(array_unique($origins));
    }

    private function storedMailcastBaseUrl(): ?string
    {
        try {
            $value = Setting::get('services.mailcast.base_url', null);

            return is_string($value) ? trim($value) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
