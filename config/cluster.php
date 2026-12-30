<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Node Role
    |--------------------------------------------------------------------------
    |
    | Determines whether this server instance acts as the "admin" (main hub)
    | or a "client" (tenant-hosting) node.
    |
    | - admin:  Serves the admin panel, central authentication, server pool
    |           management, and orchestration APIs.  May also host tenants.
    | - client: Serves tenant-facing routes (dashboard, members, classes,
    |           kiosk, API, etc.) and communicates with the admin node for
    |           auth and orchestration.
    |
    */

    /*
    |----------------------------------------------------------------------
    | Runtime Role (Compatibility Bootstrap Source)
    |----------------------------------------------------------------------
    |
    | Preferred source: settings.cluster.runtime_role in database.
    | Deprecated bootstrap source: NODE_ROLE in .env.
    | Do not use this to infer remote node routing when registry/runtime
    | metadata is available.
    |
    */
    'node_role' => env('NODE_ROLE', 'admin'),

    /*
    |--------------------------------------------------------------------------
    | Node Identifier
    |--------------------------------------------------------------------------
    |
    | A unique UUID assigned to this node. Used in inter-server communication
    | to identify the sender.  Auto-generated on first boot if not set.
    |
    */

    'node_id' => env('NODE_ID'),

    /*
    |--------------------------------------------------------------------------
    | Admin Server URL
    |--------------------------------------------------------------------------
    |
    | The base URL of the admin (main) server.  Client nodes use this to
    | communicate with the admin for auth token validation, tenant lookups,
    | and heartbeat reporting.
    |
    | On the admin node itself this should match APP_URL.
    |
    */

    /*
    |----------------------------------------------------------------------
    | Admin URL (Compatibility Bootstrap Source)
    |----------------------------------------------------------------------
    |
    | Preferred source: settings.cluster.admin_base_url in database.
    | Deprecated bootstrap source: CLUSTER_ADMIN_URL in .env.
    | Do not treat this as authoritative node-routing truth once the node
    | registry/runtime context is available.
    |
    */
    'admin_url' => env('CLUSTER_ADMIN_URL', env('APP_URL', 'https://gym.software')),

    /*
    |--------------------------------------------------------------------------
    | Internal API Token
    |--------------------------------------------------------------------------
    |
    | Client nodes store their node-specific token in CLUSTER_API_TOKEN.
    | The admin node stores per-node tokens on the ServerNode record
    | (api_token_encrypted/api_token_hash) so it can sign/verify internal
    | API requests without requiring a single shared secret across the cluster.
    |
    */

    /*
    |----------------------------------------------------------------------
    | Internal API Token (Compatibility Bootstrap Source)
    |----------------------------------------------------------------------
    |
    | Preferred source: server_nodes.api_token_encrypted (per node) in DB.
    | Deprecated bootstrap source: CLUSTER_API_TOKEN in .env.
    |
    */
    'api_token' => env('CLUSTER_API_TOKEN'),

    'replay' => [
        // Required in deployed environments; use a shared database, Redis,
        // Memcached, or DynamoDB store whose add operation is atomic.
        'cache_store' => env('CLUSTER_REPLAY_CACHE_STORE'),
        'timestamp_window_seconds' => 300,
        'ttl_seconds' => 600,
        'nonce_pattern' => '/\A[A-Za-z0-9._:-]{16,128}\z/',
    ],

    /*
    |----------------------------------------------------------------------
    | Admin Node UUID (Runtime)
    |----------------------------------------------------------------------
    |
    | Preferred source: settings.cluster.admin_node_uuid in database.
    | Secondary resolution source: the single server_nodes row marked
    | is_admin_node (hard error when missing/ambiguous in strict routing paths).
    |
    */
    'admin_node_uuid' => env('CLUSTER_ADMIN_NODE_UUID'),

    /*
    |----------------------------------------------------------------------
    | Authentication Strategy
    |----------------------------------------------------------------------
    |
    | local:
    |   Tenant credentials are authenticated on their owning node.
    |
    | legacy_sso:
    |   Preserve legacy admin-centric cross-server auth token validation flow.
    |
    */
    'auth_strategy' => env('CLUSTER_AUTH_STRATEGY', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Heartbeat Interval (seconds)
    |--------------------------------------------------------------------------
    |
    | How often client nodes should send a heartbeat to the admin node.
    |
    */

    'heartbeat_interval' => (int) env('CLUSTER_HEARTBEAT_INTERVAL', 60),

    /*
    |--------------------------------------------------------------------------
    | Heartbeat Stale Threshold (seconds)
    |--------------------------------------------------------------------------
    |
    | A client node is considered stale/unreachable when its last heartbeat
    | exceeds this threshold. The admin monitor command uses this to open/close
    | outage windows.
    |
    */

    'heartbeat_stale_after' => (int) env('CLUSTER_HEARTBEAT_STALE_AFTER', 135),

    /*
    |--------------------------------------------------------------------------
    | Heartbeat Alerting
    |--------------------------------------------------------------------------
    |
    | heartbeat_alert_enabled:
    |   Toggle outage alert emails on the admin node.
    |
    | heartbeat_alert_interval:
    |   Reminder cadence (seconds) while outage is active.
    |
    | heartbeat_alert_recipients:
    |   Optional comma-separated email list merged with active software admins.
    |
    */

    'heartbeat_alert_enabled' => filter_var(env('CLUSTER_HEARTBEAT_ALERT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'heartbeat_alert_interval' => (int) env('CLUSTER_HEARTBEAT_ALERT_INTERVAL', 300),
    'heartbeat_alert_recipients' => (string) env('CLUSTER_HEARTBEAT_ALERT_RECIPIENTS', ''),

    /*
    |--------------------------------------------------------------------------
    | Auth Cache TTL (seconds)
    |--------------------------------------------------------------------------
    |
    | When a client node successfully validates an auth token with the admin
    | server, it caches the result for this many seconds.  If the admin node
    | becomes unreachable, the client can serve recently-validated users
    | from cache instead of blocking login entirely.
    |
    | Set to 0 to disable auth caching (strict mode).
    |
    */

    'auth_cache_ttl' => (int) env('CLUSTER_AUTH_CACHE_TTL', 300),

    /*
    |--------------------------------------------------------------------------
    | Cloudflare for SaaS
    |--------------------------------------------------------------------------
    |
    | Configuration for Cloudflare's SaaS custom hostname feature.
    | The admin node manages custom hostnames (subdomains) for each tenant.
    |
    */

    'cloudflare' => [
        'enabled' => filter_var(env('CLOUDFLARE_SAAS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'api_token' => env('CLOUDFLARE_SAAS_API_TOKEN'),
        // Optional dedicated token for Cloudflare Tunnel account API calls.
        // Falls back to api_token when empty.
        'tunnel_api_token' => env('CLOUDFLARE_TUNNEL_API_TOKEN', ''),
        // Optional fixed account id for tunnel API calls (skips zone->account lookup).
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID', ''),
        'zone_id' => env('CLOUDFLARE_SAAS_ZONE_ID'),
        // A copy of the zone's Fallback Origin in Cloudflare (SSL/TLS > Custom
        // Hostnames), e.g. "app.gym.software": where Cloudflare sends a custom
        // hostname whose origin server is Default. Routing does not read this
        // value. A gym the admin node serves has its hostnames on Default, so
        // Cloudflare itself sends them to the zone's fallback origin, and a move
        // onto the admin node checks that one through the API
        // (CloudflareSaasService::zoneFallbackOrigin) before any data moves. A gym
        // on a client node names that node's proxied origin-<node> record instead.
        // This copy is the CNAME target of an admin-hosted gym's DNS record and
        // keeps the name off the list of free subdomains. The Fallback Origin
        // field on Platform Integrations overrides it.
        //
        // In Cloudflare the fallback origin has to be a proxied A, AAAA or CNAME
        // record in the base_domain zone pointing at the admin node. Never give a
        // gym's hostname the admin node's own URL host as its origin: hostnames
        // pointed at gym.software answered 421 and took a gym down on 2026-10-17.
        //
        // TLS: on the Default origin, Cloudflare sends the gym's own hostname
        // (flexfitnessgym.uk) as the SNI to the admin node, not the fallback
        // origin's name. A named custom origin would send its own name instead.
        // That works while the zone's SSL mode is Full. Under Full (strict) every
        // admin-hosted gym answers 526 unless the admin node holds a certificate
        // valid for each gym hostname, so check that before switching the mode.
        // Source: developers.cloudflare.com/cloudflare-for-platforms/
        // cloudflare-for-saas/reference/connection-details/
        'fallback_origin' => env('CLOUDFLARE_SAAS_FALLBACK_ORIGIN'),
        'base_domain' => env('CLOUDFLARE_SAAS_BASE_DOMAIN', 'gym.software'),
    ],

    /*
    | Domains the platform used to run on, comma separated (PLATFORM_LEGACY_DOMAINS,
    | e.g. "gyms.software" after the move back to gym.software). The apex, www and
    | every <gym>.<legacy domain> still reach the same gym or the platform, so
    | nothing pointed at the old name stops working:
    |  - browser page visits (GET/HEAD) get a 301 to the same path on the
    |    current domain (CanonicalHostRedirect);
    |  - everything else is served where it landed: Stripe and GoCardless
    |    webhooks (POSTs that never follow a redirect), /api/* for kiosk
    |    tablets still linked to the old address (pairing, self-update, admin
    |    PIN), and form posts from pages opened before the move.
    */
    'legacy_base_domains' => array_values(array_filter(array_map(
        static fn (string $domain): string => strtolower(trim($domain, " \t\n\r\0\x0B.")),
        explode(',', (string) env('PLATFORM_LEGACY_DOMAINS', ''))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Tenant Hosting on Admin Node
    |--------------------------------------------------------------------------
    |
    | When true, the admin node can also host tenant data (acts as both admin
    | and client).  This is the default for single-server / dev setups.
    |
    */

    'admin_hosts_tenants' => filter_var(env('CLUSTER_ADMIN_HOSTS_TENANTS', true), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Testing Override: User Sync Observer
    |--------------------------------------------------------------------------
    |
    | Disabled by default in unit/feature tests to avoid noisy HTTP fakes unless
    | a test explicitly enables it.
    |
    */
    'enable_user_sync_observer_in_tests' => filter_var(env('CLUSTER_ENABLE_USER_SYNC_OBSERVER_IN_TESTS', false), FILTER_VALIDATE_BOOLEAN),

];
