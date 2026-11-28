<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Support\LegacyPlatformDomain;
use App\Support\TenantHostContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class TenantHostResolver
{
    /**
     * @var array<string, bool>
     */
    private array $columnExistsCache = [];

    /**
     * @var array<string, bool>
     */
    private array $tableExistsCache = [];

    public function resolve(Request $request): TenantHostContext
    {
        $host = strtolower(trim((string) $request->getHost()));

        if ($host === '') {
            return TenantHostContext::unknown($host);
        }

        $tenantGym = $this->resolveActiveTenantGym($host);
        if ($tenantGym instanceof Gym) {
            return TenantHostContext::tenant($host, $tenantGym, $this->canonicalHostForGym($tenantGym, $host));
        }

        if ($this->isMasterHost($host)) {
            return TenantHostContext::master($host);
        }

        return TenantHostContext::unknown($host);
    }

    private function resolveActiveTenantGym(string $host): ?Gym
    {
        if ($this->gymColumnExists('custom_domain')) {
            $customDomainGym = Gym::query()
                ->where('is_active', true)
                ->whereNotNull('custom_domain')
                ->whereRaw('LOWER(custom_domain) = ?', [$host])
                ->first();

            if ($customDomainGym instanceof Gym) {
                return $customDomainGym;
            }
        }

        $subdomain = $this->resolvePlatformSubdomain($host);
        if ($subdomain === null) {
            return $this->resolveApexOfWwwCustomDomain($host);
        }

        if ($this->gymColumnExists('subdomain')) {
            $subdomainGym = Gym::query()
                ->where('is_active', true)
                ->where('subdomain', $subdomain)
                ->first();

            if ($subdomainGym instanceof Gym) {
                return $subdomainGym;
            }
        }

        return Gym::query()
            ->where('is_active', true)
            ->where('slug', $subdomain)
            ->first();
    }

    /**
     * A gym whose custom domain is saved as www.example.com is also reached
     * by visitors typing example.com, and by old links that we used to
     * redirect there. Finding the gym here lets the canonical redirect send
     * them on to the www host instead of a dead page. Our own domains are
     * never matched this way, so no gym can claim the platform's apex.
     */
    private function resolveApexOfWwwCustomDomain(string $host): ?Gym
    {
        if (str_starts_with($host, 'www.')
            || ! str_contains($host, '.')
            || ! $this->gymColumnExists('custom_domain')
            || $this->isMasterHost($host)) {
            return null;
        }

        $baseDomain = $this->baseDomain();
        if ($baseDomain !== null && ($host === $baseDomain || str_ends_with($host, '.'.$baseDomain))) {
            return null;
        }

        if (LegacyPlatformDomain::domainOf($host) !== null) {
            return null;
        }

        return Gym::query()
            ->where('is_active', true)
            ->whereNotNull('custom_domain')
            ->whereRaw('LOWER(custom_domain) = ?', ['www.'.$host])
            ->first();
    }

    private function resolvePlatformSubdomain(string $host): ?string
    {
        // <gym>.<legacy domain> is the same gym as <gym>.<base domain>; its
        // canonical host is on the base domain, so page visits move across.
        $domains = array_merge(
            array_filter([$this->baseDomain()]),
            LegacyPlatformDomain::domains()
        );

        foreach ($domains as $domain) {
            if ($host === $domain) {
                return null;
            }

            $suffix = '.' . $domain;
            if (!str_ends_with($host, $suffix)) {
                continue;
            }

            $subdomain = substr($host, 0, -strlen($suffix));
            if ($subdomain === false || $subdomain === '' || str_contains($subdomain, '.')) {
                return null;
            }

            return $subdomain;
        }

        return null;
    }

    private function canonicalHostForGym(Gym $gym, string $host): string
    {
        $customDomain = $this->gymColumnExists('custom_domain')
            ? strtolower(trim((string) ($gym->custom_domain ?? '')))
            : '';

        // An admin saves the custom domain before the owner has added the DNS
        // records, and the certificate can follow days later. Sending the
        // working subdomain there sooner locks members, staff, kiosks and
        // tills out, so the custom domain only becomes the main address once
        // it has served this gym over HTTPS (CanonicalHostRedirect records
        // that). A visitor who already arrived on it stays where they are.
        if ($customDomain !== '' && ($host === $customDomain || $this->customDomainIsLive($gym, $customDomain))) {
            return $customDomain;
        }

        $subdomain = $this->gymColumnExists('subdomain')
            ? strtolower(trim((string) ($gym->subdomain ?? '')))
            : '';
        $baseDomain = $this->baseDomain();

        if ($subdomain !== '' && $baseDomain !== null) {
            return $subdomain . '.' . $baseDomain;
        }

        $slug = strtolower(trim((string) ($gym->slug ?? '')));
        if ($slug !== '' && $baseDomain !== null) {
            return $slug . '.' . $baseDomain;
        }

        return $this->masterHost() ?? '';
    }

    private function customDomainIsLive(Gym $gym, string $customDomain): bool
    {
        // The gym row is loaded whole, so on a node that has not run the
        // migration the attribute is simply missing. No schema query needed.
        if (! array_key_exists('custom_domain_live_host', $gym->getAttributes())) {
            return false;
        }

        // The host itself is kept rather than a yes/no, so a domain the admin
        // changes starts out not live again even if nothing cleared it. Gym
        // also clears it whenever the domain changes, so a domain removed and
        // added back has to go live again too.
        return strtolower(trim((string) ($gym->custom_domain_live_host ?? ''))) === $customDomain;
    }

    private function gymColumnExists(string $column): bool
    {
        return $this->columnExistsCache[$column] ??= Schema::hasColumn('gyms', $column);
    }

    private function isMasterHost(string $host): bool
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return false;
        }

        $masterHost = $this->masterHost();
        if ($masterHost === null) {
            return false;
        }

        if (app()->environment(['local', 'testing'])
            && in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            && in_array($masterHost, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }

        if (strcasecmp($host, $masterHost) === 0) {
            return true;
        }

        // The old apex (and its www) is still the platform: CanonicalHostRedirect
        // moves page visits to the master host and serves webhooks in place.
        return LegacyPlatformDomain::isApex($host);
    }

    private function masterHost(): ?string
    {
        $adminNode = $this->resolveAdminNodeFromRegistry();

        if ($adminNode instanceof ServerNode) {
            return $this->hostFromUrl((string) ($adminNode->url ?? ''));
        }

        if (!$this->tableExists('server_nodes')) {
            return $this->hostFromUrl((string) config('cluster.admin_url', ''));
        }

        return null;
    }

    private function hostFromUrl(string $url): ?string
    {
        $candidate = trim($url);
        if ($candidate === '') {
            return null;
        }

        $parsed = parse_url($candidate, PHP_URL_HOST);
        if (!is_string($parsed) || $parsed === '') {
            return null;
        }

        return strtolower($parsed);
    }

    private function resolveAdminNodeFromRegistry(): ?ServerNode
    {
        if (!$this->tableExists('server_nodes')) {
            return null;
        }

        $adminUuid = trim((string) config('cluster.admin_node_uuid', ''));
        if ($adminUuid === '') {
            return null;
        }

        return ServerNode::query()
            ->where('uuid', $adminUuid)
            ->where('is_admin_node', true)
            ->first();
    }

    private function tableExists(string $table): bool
    {
        try {
            return $this->tableExistsCache[$table] ??= Schema::hasTable($table);
        } catch (\Throwable) {
            return $this->tableExistsCache[$table] = false;
        }
    }

    private function baseDomain(): ?string
    {
        $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', '')));

        return $baseDomain !== '' ? $baseDomain : null;
    }
}
