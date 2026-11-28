<?php

namespace App\Http\Middleware;

use App\Models\Gym;
use App\Support\ClientIp;
use App\Support\LegacyPlatformDomain;
use App\Support\TenantHostContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class CanonicalHostRedirect
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower((string) $request->getHost());

        $context = app()->bound(TenantHostContext::class)
            ? app(TenantHostContext::class)
            : null;

        $isOnTenantCustomDomain = $context instanceof TenantHostContext
            && $context->isTenantHost()
            && strcasecmp(trim((string) ($context->gym->custom_domain ?? '')), $host) === 0;

        if ($isOnTenantCustomDomain) {
            $this->rememberLiveCustomDomain($request, $context->gym, $host);
        }

        // The domain the platform used to run on. Page visits move to the same
        // path on the current domain; webhooks, form posts and the kiosk app's
        // API calls are answered here, because they cannot follow a redirect.
        if (LegacyPlatformDomain::domainOf($host) !== null
            && $context instanceof TenantHostContext
            && ($context->isTenantHost() || $context->isMasterHost())) {
            if (LegacyPlatformDomain::servesInPlace($request)) {
                return $next($request);
            }

            $targetHost = $context->isTenantHost()
                ? (string) $context->canonicalHost
                : strtolower((string) parse_url((string) config('app.url', ''), PHP_URL_HOST));

            if ($targetHost === '' || strcasecmp($targetHost, $host) === 0) {
                return $next($request);
            }

            $scheme = $request->isSecure() ? 'https' : 'http';

            return redirect()->to($scheme . '://' . $targetHost . $request->getRequestUri(), 301);
        }

        // A gym whose custom domain is saved as www.example.com is found by that
        // exact host. Stripping the www would send every visitor to an apex that
        // no gym owns, so such a host follows the gym's canonical host instead.
        // Other www hosts (www.<base domain>, www in front of an apex custom
        // domain) keep redirecting to the bare host.
        if ($context instanceof TenantHostContext
            && $context->isTenantHost()
            && (!str_starts_with($host, 'www.') || $isOnTenantCustomDomain)) {
            if ($context->requiresCanonicalRedirect()) {
                $scheme = $request->isSecure() ? 'https' : 'http';
                $targetUrl = $scheme . '://' . $context->canonicalHost . $request->getRequestUri();
                $status = in_array($request->getMethod(), ['GET', 'HEAD'], true) ? 301 : 308;

                return redirect()->to($targetUrl, $status);
            }

            return $next($request);
        }

        if (!str_starts_with($host, 'www.')) {
            return $next($request);
        }

        $canonicalHost = substr($host, 4);
        if ($canonicalHost === '') {
            return $next($request);
        }

        $scheme = $request->isSecure() ? 'https' : 'http';
        $targetUrl = $scheme . '://' . $canonicalHost . $request->getRequestUri();
        $status = in_array($request->getMethod(), ['GET', 'HEAD'], true) ? 301 : 308;

        return redirect()->to($targetUrl, $status);
    }

    /**
     * A page request that reached us over HTTPS on the gym's custom domain
     * shows the owner's DNS points here and the certificate is issued. From
     * then on TenantHostResolver sends the platform subdomain there. Before
     * that, the subdomain keeps working on its own.
     */
    private function rememberLiveCustomDomain(Request $request, ?Gym $gym, string $host): void
    {
        if (! $gym instanceof Gym || ! $this->visitorUsedHttps($request)) {
            return;
        }

        // TenantHostResolver loads the whole gym row, so a missing attribute
        // means this node has not run the migration yet. Checked this way,
        // such a node asks the database nothing on each request.
        if (! array_key_exists('custom_domain_live_host', $gym->getAttributes())) {
            return;
        }

        if (strtolower(trim((string) ($gym->custom_domain_live_host ?? ''))) === $host) {
            return;
        }

        try {
            // A plain query: saving the model would send the gym to the admin
            // node and fire its other update hooks on a visitor's request. The
            // domain is matched too, in case an admin changed it just now.
            Gym::query()
                ->whereKey($gym->getKey())
                ->whereRaw('LOWER(custom_domain) = ?', [$host])
                ->toBase()
                ->update(['custom_domain_live_host' => $host]);

            $gym->setAttribute('custom_domain_live_host', $host);
            $gym->syncOriginalAttribute('custom_domain_live_host');
        } catch (\Throwable $exception) {
            // The page is still served. The next visit tries again.
            Log::warning('Could not record that a custom domain is live', [
                'gym_id' => $gym->getKey(),
                'host' => $host,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Whether the visitor's own connection was HTTPS, which only happens once
     * the domain's certificate works.
     *
     * Every node sits behind Cloudflare, and TrustProxies does not read
     * X-Forwarded-Proto, so isSecure() describes the Cloudflare-to-origin leg.
     * That leg can be HTTPS for a visitor on plain HTTP (an origin rule while
     * the certificate is still being validated), and anyone can open HTTPS to
     * a node directly with any Host header. So the request must have come
     * through Cloudflare, and Cloudflare's CF-Visitor header must say the
     * visitor used HTTPS. A development machine has no Cloudflare in front.
     */
    private function visitorUsedHttps(Request $request): bool
    {
        if (app()->environment('local')) {
            return $request->isSecure();
        }

        if (! ClientIp::forRequest($request)->viaCloudflare()) {
            return false;
        }

        $visitor = json_decode((string) $request->headers->get('CF-Visitor', ''), true);

        return is_array($visitor)
            && is_string($visitor['scheme'] ?? null)
            && strtolower($visitor['scheme']) === 'https';
    }
}
