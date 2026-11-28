<?php

$trustedProxyCidrs = array_values(array_filter(array_map(
    static fn (string $value): string => trim($value),
    explode(',', (string) env('TRUSTED_PROXY_CIDRS', ''))
)));
$adminBypassCidrs = array_values(array_filter(array_map(
    static fn (string $value): string => trim($value),
    explode(',', (string) env('AUTH_IP_ADMIN_WHITELIST', ''))
)));
$defaultAdminBypassCidrs = [
    // Emergency lockout safety net for software-admin access.
    '192.248.151.38/32',
];
$adminBypassCidrs = array_values(array_unique(array_merge($defaultAdminBypassCidrs, $adminBypassCidrs)));

return [
    // Read by App\Support\ClientIp, which decides the address $request->ip()
    // returns (App\Http\Middleware\TrustProxies pins it on every request).
    'proxy' => [
        // Read X-Forwarded-For from whatever address connects. Only for an origin
        // that nothing can reach except through your own reverse proxy.
        'trust_all' => filter_var(env('TRUST_ALL_PROXIES', false), FILTER_VALIDATE_BOOLEAN),
        // Comma-separated CIDRs of your own reverse proxies or load balancers;
        // X-Forwarded-For is read from these. Cloudflare's ranges do not go here.
        'trusted_proxies' => $trustedProxyCidrs,
        // Take the visitor's address from CF-Connecting-IP, and their country from
        // CF-IPCountry, when the connection comes from one of cloudflare_ranges and
        // is not a Worker subrequest (CF-Worker). From any other address those
        // headers are ignored: the origin answers direct requests, so anyone could
        // send them.
        'trust_cloudflare_headers' => filter_var(env('TRUST_CLOUDFLARE_HEADERS', true), FILTER_VALIDATE_BOOLEAN),
        // Cloudflare's published edge ranges, https://www.cloudflare.com/ips/.
        // Matched https://api.cloudflare.com/client/v4/ips on 2026-09-15.
        'cloudflare_ranges' => [
            '173.245.48.0/20',
            '103.21.244.0/22',
            '103.22.200.0/22',
            '103.31.4.0/22',
            '141.101.64.0/18',
            '108.162.192.0/18',
            '190.93.240.0/20',
            '188.114.96.0/20',
            '197.234.240.0/22',
            '198.41.128.0/17',
            '162.158.0.0/15',
            '104.16.0.0/13',
            '104.24.0.0/14',
            '172.64.0.0/13',
            '131.0.72.0/22',
            '2400:cb00::/32',
            '2606:4700::/32',
            '2803:f800::/32',
            '2405:b500::/32',
            '2405:8100::/32',
            '2a06:98c0::/29',
            '2c0f:f248::/32',
        ],
    ],

    'auth' => [
        'ip_blocking' => [
            'enabled' => filter_var(env('AUTH_IP_BLOCK_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
            'max_failed_attempts' => (int) env('AUTH_IP_BLOCK_MAX_FAILED_ATTEMPTS', 10),
            'window_minutes' => (int) env('AUTH_IP_BLOCK_WINDOW_MINUTES', 30),
            'auto_block_minutes' => (int) env('AUTH_IP_BLOCK_MINUTES', 30),
            'default_manual_block_minutes' => (int) env('AUTH_IP_BLOCK_DEFAULT_MANUAL_MINUTES', 60),
            // Comma-separated list of trusted admin office/VPN IPs or CIDRs that may bypass IP blocks.
            'admin_bypass_cidrs' => $adminBypassCidrs,
        ],
        'staff_invites' => [
            // Default expiry for staff invitation acceptance links.
            'expiry_hours' => max(1, (int) env('STAFF_INVITE_EXPIRY_HOURS', 72)),
        ],
    ],
];
