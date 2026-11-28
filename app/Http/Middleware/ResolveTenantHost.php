<?php

namespace App\Http\Middleware;

use App\Services\TenantHostResolver;
use App\Support\TenantHostContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantHost
{
    public function __construct(
        protected TenantHostResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->configureSessionCookieDomainForPlatformSubdomains($request);

        $context = $this->resolver->resolve($request);

        app()->instance(TenantHostContext::class, $context);
        app()->instance('tenant_host_context', $context);
        $request->attributes->set('tenant_host_context', $context);

        return $next($request);
    }

    protected function configureSessionCookieDomainForPlatformSubdomains(Request $request): void
    {
        $explicitDomain = trim((string) config('session.domain', ''));
        if ($explicitDomain !== '') {
            return;
        }

        $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', '')));
        if ($baseDomain === '') {
            return;
        }

        $host = strtolower(trim((string) $request->getHost()));
        if ($host === '') {
            return;
        }

        if ($host !== $baseDomain && !str_ends_with($host, '.' . $baseDomain)) {
            return;
        }

        $baseCookieName = $this->baseSessionCookieName();
        if ($baseCookieName !== '') {
            Config::set('session.cookie', $baseCookieName);
        }

        if (!$this->shouldShareSessionAcrossPlatformHosts()) {
            Config::set('session.domain', null);
            $this->namespaceSessionCookieForHost($host, $baseDomain, $baseCookieName);
            return;
        }

        Config::set('session.domain', '.' . ltrim($baseDomain, '.'));
    }

    protected function shouldShareSessionAcrossPlatformHosts(): bool
    {
        // Share across platform subdomains only when the admin node is
        // intentionally hosting tenant surfaces in the same application.
        return (string) config('cluster.node_role', 'admin') === 'admin'
            && (bool) config('cluster.admin_hosts_tenants', true);
    }

    protected function namespaceSessionCookieForHost(string $host, string $baseDomain, string $baseCookieName): void
    {
        if ($baseCookieName === '') {
            return;
        }

        $suffix = $host === $baseDomain ? 'master' : 'tenant';
        Config::set('session.cookie', $baseCookieName . '-' . $suffix);
    }

    protected function baseSessionCookieName(): string
    {
        $cookieName = trim((string) config('session.cookie', ''));
        if ($cookieName === '') {
            return '';
        }

        foreach (['-master', '-tenant'] as $suffix) {
            if (str_ends_with($cookieName, $suffix)) {
                return substr($cookieName, 0, -strlen($suffix));
            }
        }

        return $cookieName;
    }
}
