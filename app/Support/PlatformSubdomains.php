<?php

namespace App\Support;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Services\CloudflareSaasService;

/**
 * Names under the platform domain that a gym must never be given.
 *
 * A gym's web address and the platform's own servers share one Cloudflare
 * zone. Routing a gym replaces whatever DNS record holds its name, so a gym
 * called after a server node would take that node's address and every gym,
 * kiosk and sign-in on the node would go to the wrong machine.
 */
class PlatformSubdomains
{
    /**
     * Names kept back for the platform even when no record uses them yet.
     */
    private const RESERVED_NAMES = [
        'abuse', 'account', 'accounts', 'admin', 'api', 'app', 'apps', 'assets', 'auth',
        'autoconfig', 'autodiscover', 'beta', 'billing', 'biometric', 'blog', 'cdn', 'checkout',
        'cluster', 'cpanel', 'dashboard', 'db', 'demo', 'dev', 'dns', 'docs', 'download',
        'downloads', 'email', 'files', 'ftp', 'git', 'help', 'host', 'hostmaster', 'hub',
        'imap', 'internal', 'kiosk', 'localhost', 'login', 'mail', 'mailcast', 'media', 'mx',
        'node', 'nodepanel', 'nodes', 'ns', 'ns1', 'ns2', 'ns3', 'ns4', 'offline', 'origin',
        'panel', 'pay', 'payments', 'pop', 'pop3', 'portal', 'pos', 'postmaster', 'preview',
        'reach', 'register', 'relay', 'root', 'security', 'server', 'servers', 'sftp', 'signup',
        'smtp', 'ssh', 'sso', 'stage', 'staging', 'static', 'status', 'support', 'test',
        'tunnel', 'vpn', 'webhook', 'webhooks', 'webmail', 'www',
    ];

    /**
     * Whether a gym choosing a new web address must be turned away from this
     * one: a platform name, any "origin-" name (the prefix every node's
     * origin host uses), any "bio-" name, or a name a server already holds.
     */
    public static function isReserved(string $subdomain): bool
    {
        $label = self::normalize($subdomain);
        if ($label === '') {
            return false;
        }

        if (in_array($label, self::RESERVED_NAMES, true) || str_starts_with($label, 'origin-') || self::isTunnelName($label)) {
            return true;
        }

        return self::isPlatformHost($label);
    }

    /**
     * Whether the name has the "bio-" prefix. A gym's fingerprint tunnel
     * answers on "bio-" plus the gym's own name, so a gym called "bio-x"
     * and the tunnel of gym "x" would write over each other's DNS record.
     */
    public static function isTunnelName(string $subdomain): bool
    {
        return str_starts_with(self::normalize($subdomain), 'bio-');
    }

    /**
     * Whether the name belongs to a platform server: a node, a node being
     * launched (a failed launch may already have written its record), the
     * "origin-" host of either, or a host the platform is configured to use.
     * Routing a gym under this name would take the server off the internet.
     */
    public static function isPlatformHost(string $subdomain): bool
    {
        $label = self::normalize($subdomain);
        if ($label === '') {
            return false;
        }

        if ($label === 'www' || $label === 'origin') {
            return true;
        }

        $candidates = [$label];
        if (str_starts_with($label, 'origin-') && strlen($label) > strlen('origin-')) {
            $candidates[] = substr($label, strlen('origin-'));
        }

        $taken = self::serverLabels();
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $taken, true)) {
                return true;
            }

            if (ServerNodeLaunch::query()->where('request_payload->node_subdomain', $candidate)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why a server node must not be launched under this name, or null when it
     * may be. The launch writes plain address records for the name and its
     * "origin-" host and removes the name's Cloudflare hostname, so a gym or
     * platform service already there would be cut off.
     *
     * Not isPlatformHost(): by the time the launch job asks, the launch has
     * its own row and would be turned away by it.
     */
    public static function nodeLaunchConflict(string $subdomain): ?string
    {
        $label = self::normalize($subdomain);
        if ($label === '') {
            return null;
        }

        if (in_array($label, self::RESERVED_NAMES, true) || str_starts_with($label, 'origin-')) {
            return 'This subdomain is reserved for the platform. Choose a different one.';
        }

        $gymHoldsName = Gym::query()
            ->whereRaw('LOWER(subdomain) IN (?, ?)', [$label, 'origin-'.$label])
            ->exists();
        if ($gymHoldsName) {
            return 'A gym already uses this subdomain. Choose a different one.';
        }

        return null;
    }

    /**
     * Labels under the platform domain that servers and configured platform
     * hosts already answer on.
     *
     * @return array<int, string>
     */
    private static function serverLabels(): array
    {
        $baseDomain = strtolower(trim(app(CloudflareSaasService::class)->baseDomain(), '.'));
        if ($baseDomain === '') {
            return [];
        }

        $urls = ServerNode::query()->pluck('url')->all();
        array_push(
            $urls,
            config('app.url'),
            config('cluster.admin_url'),
            config('cluster.cloudflare.fallback_origin'),
            config('services.mailcow.provisioning.base_url'),
            config('services.mailcow.provisioning.mx_host'),
            config('mail.mailers.smtp.host'),
            config('mail.mailers.mailcow.host'),
        );

        $labels = [];
        foreach ($urls as $url) {
            $host = self::hostOf((string) $url);
            $suffix = '.'.$baseDomain;
            if ($host === '' || ! str_ends_with($host, $suffix)) {
                continue;
            }

            $labels[] = substr($host, 0, -strlen($suffix));
        }

        return array_values(array_unique(array_filter($labels)));
    }

    private static function hostOf(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);

        return is_string($host) ? strtolower(trim($host, '.')) : '';
    }

    private static function normalize(string $subdomain): string
    {
        return strtolower(trim($subdomain, " \t\n\r\0\x0B."));
    }
}
