<?php

namespace App\Services;

use App\Models\ServerNode;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * CloudflareSaasService
 *
 * Manages Cloudflare for SaaS custom hostnames.
 *
 * Each gym tenant gets a custom hostname (e.g. mygym.gyms.software) that
 * Cloudflare routes to the appropriate origin server (the client node
 * hosting that tenant).
 *
 * @see https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/
 */
class CloudflareSaasService
{
    public function isEnabled(): bool
    {
        return $this->runtimeEnabledFlag() && $this->runtimeApiToken() !== '' && $this->runtimeZoneId() !== '';
    }

    /**
     * @return array{enabled: bool, configured: bool, zone_id: string, base_domain: string, fallback_origin: string}
     */
    public function runtimeConfig(): array
    {
        $enabled = $this->runtimeEnabledFlag();
        $apiToken = $this->runtimeApiToken();
        $zoneId = $this->runtimeZoneId();

        return [
            'enabled' => $enabled,
            'configured' => $enabled && $apiToken !== '' && $zoneId !== '',
            'zone_id' => $zoneId,
            'base_domain' => $this->runtimeBaseDomain(),
            'fallback_origin' => $this->runtimeFallbackOrigin(),
        ];
    }

    public function baseDomain(): string
    {
        return $this->runtimeBaseDomain();
    }

    /**
     * The fallback origin as entered under Platform Integrations (or
     * CLOUDFLARE_SAAS_FALLBACK_ORIGIN), as host or host:port, '' when unset.
     * It is a copy of the zone's Fallback Origin in Cloudflare, used as the
     * CNAME target of an admin-hosted gym's DNS record and to keep that name
     * off the list of free subdomains. Routing does not depend on it: a gym
     * the admin node serves has its hostnames on Cloudflare's Default origin
     * server, so Cloudflare itself sends them to the zone's fallback origin.
     * zoneFallbackOrigin() reads that one.
     */
    public function fallbackOrigin(): string
    {
        return $this->normalizeOriginServer($this->runtimeFallbackOrigin()) ?? '';
    }

    /**
     * What to do when Cloudflare has no fallback origin for the zone. Static
     * so the services that refuse work without it can quote it without a
     * client.
     */
    public static function missingFallbackOriginMessage(): string
    {
        $baseDomain = trim((string) config('cluster.cloudflare.base_domain', 'gyms.software'), '.');
        if ($baseDomain === '') {
            $baseDomain = 'gyms.software';
        }

        return "Cloudflare has no fallback origin for the {$baseDomain} zone, so it cannot route the gyms the admin node serves. "
            .'In Cloudflare, open SSL/TLS → Custom Hostnames and set the Fallback Origin to a proxied record in the zone '
            ."that points at the admin node, for example app.{$baseDomain}. Wait until it shows Active, then start the move again.";
    }

    /**
     * The zone's fallback origin as Cloudflare has it: where it sends traffic
     * for a custom hostname whose origin server is Default. Gyms the admin
     * node serves are routed that way, so this is what decides where they are
     * served from. 'origin' is '' when none is set, 'status' is Cloudflare's
     * own (active, pending_deployment, ...) and 'errors' is what it says is
     * wrong with the record.
     *
     * @return array{success: bool, origin: string, status: string, errors: array<int, string>, message?: string}
     */
    public function zoneFallbackOrigin(): array
    {
        $none = ['success' => false, 'origin' => '', 'status' => '', 'errors' => []];

        if (! $this->isEnabled()) {
            return $none + ['message' => 'Cloudflare SaaS not enabled.'];
        }

        try {
            $response = $this->client()->get("zones/{$this->runtimeZoneId()}/custom_hostnames/fallback_origin");
        } catch (\Throwable $e) {
            return $none + ['message' => $e->getMessage()];
        }

        // A zone that never had a fallback origin answers 404: nothing is set.
        if ($response->status() === 404) {
            return ['success' => true, 'origin' => '', 'status' => '', 'errors' => []];
        }

        if (! $response->successful() || ! (bool) $response->json('success')) {
            $errors = $response->json('errors', []);

            return $none + ['message' => (string) ($errors[0]['message'] ?? 'HTTP '.$response->status())];
        }

        $result = $response->json('result');
        $result = is_array($result) ? $result : [];

        $errors = [];
        foreach ((array) ($result['errors'] ?? []) as $error) {
            $text = is_array($error) ? trim((string) ($error['message'] ?? '')) : trim((string) $error);
            if ($text !== '') {
                $errors[] = $text;
            }
        }

        $origin = $this->normalizeOriginServer((string) ($result['origin'] ?? '')) ?? '';
        if ($origin !== '') {
            $parts = $this->splitHostAndPort($origin);
            $origin = strtolower(trim($parts['host'], '.')).($parts['port'] !== null ? ':'.$parts['port'] : '');
        }

        return [
            'success' => true,
            'origin' => $origin,
            'status' => strtolower(trim((string) ($result['status'] ?? ''))),
            'errors' => $errors,
        ];
    }

    /**
     * The zone's address record for an origin hostname, as the DNS tab shows
     * it. 'found' false means no A, AAAA or CNAME record has that name. A port
     * on the hostname is ignored.
     *
     * @return array{success: bool, found: bool, type?: string, content?: string, proxied?: bool|null, message?: string}
     */
    public function originDnsRecord(string $hostname): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'found' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $host = $this->normalizeHost($hostname);
        if ($host === '') {
            return ['success' => false, 'found' => false, 'message' => 'Invalid hostname.'];
        }

        try {
            $response = $this->client()->get("zones/{$this->runtimeZoneId()}/dns_records", [
                'name' => $host,
                'per_page' => 100,
                'page' => 1,
            ]);
        } catch (\Throwable $e) {
            return ['success' => false, 'found' => false, 'message' => $e->getMessage()];
        }

        if (! $response->successful() || ! (bool) $response->json('success')) {
            $errors = $response->json('errors', []);

            return [
                'success' => false,
                'found' => false,
                'message' => (string) ($errors[0]['message'] ?? 'HTTP '.$response->status()),
            ];
        }

        $records = $response->json('result', []);
        foreach (is_array($records) ? $records : [] as $record) {
            if (! is_array($record)) {
                continue;
            }

            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            if (! in_array($type, ['A', 'AAAA', 'CNAME'], true)
                || $this->normalizeHost((string) ($record['name'] ?? '')) !== $host) {
                continue;
            }

            return [
                'success' => true,
                'found' => true,
                'type' => $type,
                'content' => trim((string) ($record['content'] ?? '')),
                'proxied' => array_key_exists('proxied', $record) ? (bool) $record['proxied'] : null,
            ];
        }

        return ['success' => true, 'found' => false];
    }

    /**
     * Ensure an explicit DNS A record exists for a public hostname.
     *
     * This is useful for stable node URL routing when Cloudflare Custom Hostnames
     * are still validating.
     *
     * @return array{success: bool, message?: string}
     */
    public function upsertPublicDnsARecord(string $hostname, string $ipAddress, bool $proxied = false): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $normalizedHost = $this->normalizeHost($hostname);
        if ($normalizedHost === '') {
            return ['success' => false, 'message' => 'Invalid hostname.'];
        }

        $normalizedIp = trim($ipAddress);
        if (! $this->isUsablePublicIpv4($normalizedIp)) {
            return ['success' => false, 'message' => 'Invalid public IPv4 address.'];
        }

        return $this->upsertDnsARecord($normalizedHost, $normalizedIp, $proxied);
    }

    public function hostnameForSubdomain(string $subdomain): string
    {
        $subdomain = $this->normalizeSubdomain($subdomain);

        return $subdomain.'.'.$this->runtimeBaseDomain();
    }

    /**
     * The origin a custom hostname create or update would send Cloudflare,
     * worked out without touching DNS, for dry runs. A client node's own host
     * (uk-london-1.gyms.software) is a DNS-only record, so it goes out as its
     * proxied origin-uk-london-1 twin; an IPv4 goes out as the managed
     * origin-<hostname> record; anything else goes as given. The real call
     * also writes those records and can still fail there. Null when the
     * origin is empty.
     *
     * @param  string  $hostname  The custom hostname, or the gym's subdomain.
     */
    public function customOriginServerFor(string $hostname, string $originServer): ?string
    {
        $origin = $this->normalizeOriginServer($originServer);
        if ($origin === null) {
            return null;
        }

        $parts = $this->splitHostAndPort($origin);
        $port = $parts['port'] !== null ? ':'.$parts['port'] : '';

        if (filter_var($parts['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->buildManagedOriginHostname($hostname, $parts['host']).$port;
        }

        $managedNodeOrigin = $this->managedOriginHostnameForNodeHost($parts['host']);
        if ($managedNodeOrigin !== null && $this->resolveServerNodeByHostname($parts['host']) !== null) {
            return $managedNodeOrigin.$port;
        }

        return $origin;
    }

    /**
     * Create a custom hostname for a gym subdomain.
     *
     * @param  string  $subdomain  e.g. "mygym"
     * @param  string|null  $originServer  The origin to route to (e.g. "eu1.gyms.software"). Null = Cloudflare's Default origin server, the zone's fallback origin, which is what a gym on the admin node gets.
     * @return array{success: bool, hostname_id?: string, message?: string}
     */
    public function createCustomHostname(string $subdomain, ?string $originServer = null): array
    {
        $hostname = $this->hostnameForSubdomain($subdomain);

        return $this->createCustomHostnameForDomain($hostname, $originServer);
    }

    /**
     * Create a custom hostname for an explicit domain/hostname.
     *
     * @param  string  $hostname  e.g. "members.client-domain.com"
     * @param  string|null  $originServer  The origin to route to (e.g. "eu1.gyms.software"). Null = Cloudflare's Default origin server, the zone's fallback origin, which is what a gym on the admin node gets.
     * @return array{success: bool, hostname_id?: string, message?: string}
     */
    public function createCustomHostnameForDomain(string $hostname, ?string $originServer = null): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $normalizedHostname = $this->normalizeCustomHostnameFqdn($hostname);
        if ($normalizedHostname === null) {
            return ['success' => false, 'message' => 'Invalid custom domain hostname.'];
        }

        // No origin means Default: the hostname is created without one of its
        // own and Cloudflare sends it to the zone's fallback origin. Only a
        // client node's gym names an origin here.
        $origin = $this->normalizeOriginServer($originServer);
        if ($origin !== null) {
            $resolved = $this->resolveCustomOriginServer($normalizedHostname, $origin);
            if (! $resolved['success']) {
                return [
                    'success' => false,
                    'message' => (string) ($resolved['message'] ?? 'Failed to resolve custom origin server.'),
                ];
            }

            $origin = (string) ($resolved['origin'] ?? '');
        }

        $payload = [
            'hostname' => $normalizedHostname,
            'ssl' => [
                'method' => 'http',
                'type' => 'dv',
            ],
        ];

        if ($origin) {
            $payload['custom_origin_server'] = $origin;
        }

        $response = $this->client()
            ->post("zones/{$this->runtimeZoneId()}/custom_hostnames", $payload);

        if ($response->successful() && $response->json('success')) {
            $result = $response->json('result');

            return [
                'success' => true,
                'hostname_id' => $result['id'] ?? null,
                'hostname' => $result['hostname'] ?? $normalizedHostname,
            ];
        }

        $existingHostnameId = $this->findCustomHostnameIdByHostname($normalizedHostname);
        if ($existingHostnameId !== null) {
            return [
                'success' => true,
                'hostname_id' => $existingHostnameId,
                'hostname' => $normalizedHostname,
                'existing' => true,
            ];
        }

        $errors = $response->json('errors', []);
        $message = $errors[0]['message'] ?? 'Unknown error';

        Log::warning('Cloudflare SaaS: Failed to create custom hostname', [
            'hostname' => $normalizedHostname,
            'errors' => $errors,
        ]);

        return ['success' => false, 'message' => $message];
    }

    /**
     * Make sure a domain has a custom hostname on the given origin, whether or
     * not Cloudflare has it already. For names the gym row keeps no id for.
     *
     * @param  string|null  $originServer  Null = Cloudflare's Default origin server, the zone's fallback origin.
     * @return array{success: bool, hostname_id?: string, message?: string}
     */
    public function ensureCustomHostnameForDomain(string $hostname, ?string $originServer = null): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $normalizedHostname = $this->normalizeCustomHostnameFqdn($hostname);
        if ($normalizedHostname === null) {
            return ['success' => false, 'message' => 'Invalid custom domain hostname.'];
        }

        $hostnameId = $this->findCustomHostnameIdByHostname($normalizedHostname);
        if ($hostnameId === null) {
            $create = $this->createCustomHostnameForDomain($normalizedHostname, $originServer);
            $hostnameId = (string) ($create['hostname_id'] ?? '');
            // "Existing" means the lookup above missed it, so it is there but
            // may still be on another origin.
            if (! ($create['success'] ?? false) || ! ($create['existing'] ?? false) || $hostnameId === '') {
                return $create;
            }
        }

        // The name is already right. It is only sent along with an origin of
        // its own, which may be built from it; without one, a hostname already
        // on Default needs no change at all.
        $update = $this->updateCustomHostnameByHostname(
            $hostnameId,
            $this->normalizeOriginServer($originServer) === null ? null : $normalizedHostname,
            $originServer
        );

        return ($update['success'] ?? false)
            ? ['success' => true, 'hostname_id' => $hostnameId]
            : ['success' => false, 'message' => (string) ($update['message'] ?? 'Unknown error')];
    }

    /**
     * Update the origin server for an existing custom hostname.
     *
     * Used during tenant migration to point the subdomain to the new server.
     */
    public function updateCustomHostnameOrigin(string $hostnameId, string $newOriginServer): array
    {
        return $this->updateCustomHostname($hostnameId, null, $newOriginServer);
    }

    /**
     * Update an existing custom hostname (hostname and origin).
     *
     * @param  string|null  $subdomain  New subdomain label. Null keeps hostname unchanged.
     * @param  string|null  $originServer  New origin server host/url. Null sets the origin server back to Default (the zone's fallback origin), which is how a gym on the admin node is routed.
     * @return array{success: bool, message?: string}
     */
    public function updateCustomHostname(string $hostnameId, ?string $subdomain = null, ?string $originServer = null): array
    {
        $hostname = null;
        if ($subdomain !== null && trim($subdomain) !== '') {
            $hostname = $this->hostnameForSubdomain($subdomain);
        }

        return $this->updateCustomHostnameByHostname($hostnameId, $hostname, $originServer);
    }

    /**
     * Update an existing custom hostname by explicit hostname and origin.
     *
     * The origin is always applied: a named origin for a gym on a client
     * node, Default for a gym on the admin node. So a move in either
     * direction changes the origin server the moment the gym switches over.
     *
     * @param  string|null  $hostname  New full hostname. Null keeps hostname unchanged.
     * @param  string|null  $originServer  New origin server host/url. Null sets the origin server back to Default (the zone's fallback origin).
     * @return array{success: bool, message?: string}
     */
    public function updateCustomHostnameByHostname(string $hostnameId, ?string $hostname = null, ?string $originServer = null): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $payload = [];
        if ($hostname !== null && trim($hostname) !== '') {
            $normalizedHostname = $this->normalizeCustomHostnameFqdn($hostname);
            if ($normalizedHostname === null) {
                return ['success' => false, 'message' => 'Invalid custom domain hostname.'];
            }

            $payload['hostname'] = $normalizedHostname;
        }

        $normalizedOrigin = $this->normalizeOriginServer($originServer);
        if ($normalizedOrigin === null) {
            return $this->resetCustomOriginToDefault($hostnameId, $payload);
        }

        $originContext = $payload['hostname'] ?? $hostname ?? '';
        $resolved = $this->resolveCustomOriginServer((string) $originContext, $normalizedOrigin);
        if (! ($resolved['success'] ?? false)) {
            return [
                'success' => false,
                'message' => (string) ($resolved['message'] ?? 'Failed to resolve custom origin server.'),
            ];
        }

        $payload['custom_origin_server'] = (string) ($resolved['origin'] ?? $normalizedOrigin);

        $response = $this->client()
            ->patch("zones/{$this->runtimeZoneId()}/custom_hostnames/{$hostnameId}", $payload);

        if ($response->successful() && $response->json('success')) {
            return $this->updatedHostnameResult($response->json('result'));
        }

        $errors = $response->json('errors', []);

        return ['success' => false, 'message' => $errors[0]['message'] ?? 'Unknown error'];
    }

    /**
     * Put a custom hostname's origin server back to Default, so Cloudflare
     * sends it to the zone's fallback origin. Cloudflare's docs do not say
     * what clears custom_origin_server, so an empty string is tried, then
     * null, and the hostname Cloudflare returns is checked each time: success
     * means it reports no origin of its own. A hostname already on Default is
     * left alone unless its name is changing in the same call.
     *
     * @param  array<string, mixed>  $payload  Other changes for the same request, such as a new hostname.
     * @return array{success: bool, message?: string, skipped?: bool}
     */
    private function resetCustomOriginToDefault(string $hostnameId, array $payload): array
    {
        $current = $this->getCustomHostname($hostnameId);
        if (! ($current['success'] ?? false) || ! is_array($current['hostname'] ?? null)) {
            return ['success' => false, 'message' => (string) ($current['message'] ?? 'Hostname not found.')];
        }

        $label = trim((string) ($payload['hostname'] ?? $current['hostname']['hostname'] ?? $hostnameId));
        $endpoint = "zones/{$this->runtimeZoneId()}/custom_hostnames/{$hostnameId}";

        $currentOrigin = $this->customOriginServerOf($current['hostname']);
        if ($currentOrigin === '') {
            if ($payload === []) {
                return ['success' => true, 'skipped' => true];
            }

            $response = $this->client()->patch($endpoint, $payload);
            if ($response->successful() && (bool) $response->json('success')) {
                return $this->updatedHostnameResult($response->json('result'));
            }

            $errors = $response->json('errors', []);

            return ['success' => false, 'message' => (string) ($errors[0]['message'] ?? 'Unknown error')];
        }

        $lastMessage = '';
        foreach (['', null] as $clearValue) {
            $response = $this->client()->patch($endpoint, $payload + ['custom_origin_server' => $clearValue]);
            if (! $response->successful() || ! (bool) $response->json('success')) {
                $errors = $response->json('errors', []);
                $lastMessage = (string) ($errors[0]['message'] ?? 'HTTP '.$response->status());
                continue;
            }

            // The answer carries the hostname as Cloudflare now has it. If it
            // still names the old origin, Cloudflare ignored this value.
            $after = $response->json('result');
            if (! is_array($after)) {
                $lookup = $this->getCustomHostname($hostnameId);
                $after = is_array($lookup['hostname'] ?? null) ? $lookup['hostname'] : [];
            }

            if ($this->customOriginServerOf($after) === '') {
                return $this->updatedHostnameResult($after);
            }
        }

        return [
            'success' => false,
            'message' => "Cloudflare kept the origin server {$currentOrigin} on {$label}. "
                ."In Cloudflare, open SSL/TLS → Custom Hostnames, edit {$label} and set Origin server to Default."
                .($lastMessage !== '' ? " Cloudflare said: {$lastMessage}" : ''),
        ];
    }

    /**
     * A successful update, with the name Cloudflare has for the hostname when
     * it says. Its API does not list the name as something an update can
     * change, so callers that asked for another name have to compare.
     *
     * @return array{success: true, hostname?: string}
     */
    private function updatedHostnameResult(mixed $hostname): array
    {
        $name = is_array($hostname) ? strtolower(trim((string) ($hostname['hostname'] ?? ''))) : '';

        return $name !== '' ? ['success' => true, 'hostname' => $name] : ['success' => true];
    }

    /**
     * The origin server a custom hostname names, '' when it is on Default.
     *
     * @param  array<string, mixed>  $hostname  A custom hostname as Cloudflare returns it.
     */
    private function customOriginServerOf(array $hostname): string
    {
        return trim((string) ($hostname['custom_origin_server'] ?? ''));
    }

    /**
     * Delete a custom hostname.
     */
    public function deleteCustomHostname(string $hostnameId): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $response = $this->client()
            ->delete("zones/{$this->runtimeZoneId()}/custom_hostnames/{$hostnameId}");

        if ($response->successful()) {
            return ['success' => true];
        }

        $errors = $response->json('errors', []);

        return ['success' => false, 'message' => $errors[0]['message'] ?? 'Unknown error'];
    }

    /**
     * Delete a custom hostname using gym subdomain label.
     *
     * @return array{success: bool, message?: string}
     */
    public function deleteCustomHostnameBySubdomain(string $subdomain): array
    {
        $hostname = $this->hostnameForSubdomain($subdomain);

        return $this->deleteCustomHostnameByHostname($hostname);
    }

    /**
     * Point a tenant hostname at wherever its custom hostname routes.
     *
     * A custom hostname inside our own zone still needs a DNS record: without
     * one the name is NXDOMAIN, so no traffic arrives and Cloudflare's HTTP DV
     * check can never validate it — the hostname sits at pending_validation
     * forever. The deletion path has always removed these records; nothing
     * created them.
     *
     * @param  string|null  $originServer  the same origin handed to the custom hostname
     * @return array{success: bool, message?: string, target?: string, skipped?: bool}
     */
    public function ensureTenantHostnameDnsRecord(string $hostname, ?string $originServer = null): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $normalizedHost = $this->normalizeCustomHostnameFqdn($hostname);
        if ($normalizedHost === null) {
            return ['success' => false, 'message' => 'Invalid tenant hostname.'];
        }

        $origin = $this->normalizeOriginServer($originServer ?? $this->runtimeFallbackOrigin());
        if ($origin !== null && $origin !== '') {
            $resolved = $this->resolveCustomOriginServer($normalizedHost, $origin);
            if (! ($resolved['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => (string) ($resolved['message'] ?? 'Failed to resolve custom origin server.'),
                ];
            }

            $origin = (string) ($resolved['origin'] ?? '');
        }

        // No origin of our own to point at: the zone apex is where admin-local
        // tenants are served from, and it is what www already CNAMEs to.
        $target = $this->splitHostAndPort((string) $origin)['host'];
        if ($target === '') {
            $target = trim($this->runtimeBaseDomain(), '.');
        }

        if ($target === '' || strcasecmp($target, $normalizedHost) === 0) {
            return ['success' => true, 'skipped' => true];
        }

        // Tenant records are always proxied. A DNS-only record on the name is
        // a server node or a mail host, so it is left in place.
        $result = filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? $this->upsertDnsARecord($normalizedHost, $target, true, keepDnsOnlyRecords: true)
            : $this->upsertDnsCnameRecord($normalizedHost, $target, true, keepDnsOnlyRecords: true);

        if (! ($result['success'] ?? false)) {
            return $result;
        }

        return ['success' => true, 'target' => $target];
    }

    /**
     * Delete all Cloudflare DNS records for a managed gym subdomain.
     *
     * @return array{success: bool, message?: string, deleted?: int}
     */
    public function deleteDnsRecordsBySubdomain(string $subdomain): array
    {
        $hostname = $this->hostnameForSubdomain($subdomain);

        return $this->deleteDnsRecordsByHostname($hostname);
    }

    /**
     * Delete all Cloudflare DNS records with an exact hostname match.
     *
     * @return array{success: bool, message?: string, deleted?: int}
     */
    public function deleteDnsRecordsByHostname(string $hostname): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $normalizedHost = $this->normalizeHost($hostname);
        if ($normalizedHost === '') {
            return ['success' => false, 'message' => 'Invalid hostname.'];
        }

        $records = $this->findDnsRecordsByName($normalizedHost);
        $deleted = 0;

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            $recordId = trim((string) ($record['id'] ?? ''));
            if ($recordId === '') {
                continue;
            }

            $delete = $this->deleteDnsRecordById($recordId);
            if (! ($delete['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => (string) ($delete['message'] ?? 'Failed to delete Cloudflare DNS record.'),
                    'deleted' => $deleted,
                ];
            }

            $deleted++;
        }

        return [
            'success' => true,
            'deleted' => $deleted,
        ];
    }

    /**
     * Delete the A records on a hostname that point at one IPv4 address.
     *
     * For a server that has been destroyed: its address goes back to the
     * provider, so nothing of ours may keep resolving to it. A record that
     * points anywhere else is in use by something newer and is left alone.
     *
     * @return array{success: bool, message?: string, deleted?: int}
     */
    public function deleteDnsARecordsPointingAt(string $hostname, string $ipAddress): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $normalizedHost = $this->normalizeHost($hostname);
        if ($normalizedHost === '') {
            return ['success' => false, 'message' => 'Invalid hostname.'];
        }

        $normalizedIp = trim($ipAddress);
        if (! $this->isUsablePublicIpv4($normalizedIp)) {
            return ['success' => false, 'message' => 'Invalid public IPv4 address.'];
        }

        $deleted = 0;

        foreach ($this->findDnsRecordsByName($normalizedHost) as $record) {
            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            $recordId = trim((string) ($record['id'] ?? ''));
            if ($type !== 'A' || $recordId === '' || trim((string) ($record['content'] ?? '')) !== $normalizedIp) {
                continue;
            }

            $delete = $this->deleteDnsRecordById($recordId);
            if (! ($delete['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => (string) ($delete['message'] ?? 'Failed to delete Cloudflare DNS record.'),
                    'deleted' => $deleted,
                ];
            }

            $deleted++;
        }

        return [
            'success' => true,
            'deleted' => $deleted,
        ];
    }

    /**
     * Delete a custom hostname using an explicit hostname/domain lookup.
     *
     * @return array{success: bool, message?: string}
     */
    public function deleteCustomHostnameByHostname(string $hostname): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $normalizedHostname = $this->normalizeCustomHostnameFqdn($hostname);
        if ($normalizedHostname === null) {
            return ['success' => false, 'message' => 'Invalid custom domain hostname.'];
        }

        $hostnameId = $this->findCustomHostnameIdByHostname($normalizedHostname);
        if ($hostnameId === null) {
            return ['success' => true];
        }

        return $this->deleteCustomHostname($hostnameId);
    }

    /**
     * List custom hostnames (optionally filtered by hostname prefix).
     */
    public function listCustomHostnames(?string $hostname = null, int $page = 1, int $perPage = 50): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $query = [
            'page' => $page,
            'per_page' => $perPage,
        ];

        if ($hostname) {
            $query['hostname'] = $hostname;
        }

        $response = $this->client()
            ->get("zones/{$this->runtimeZoneId()}/custom_hostnames", $query);

        if ($response->successful() && $response->json('success')) {
            return [
                'success' => true,
                'hostnames' => $response->json('result', []),
                'total' => $response->json('result_info.total_count', 0),
            ];
        }

        return ['success' => false, 'message' => 'Failed to list custom hostnames.'];
    }

    /**
     * Get status of a custom hostname.
     */
    public function getCustomHostname(string $hostnameId): array
    {
        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'Cloudflare SaaS not enabled.'];
        }

        $response = $this->client()
            ->get("zones/{$this->runtimeZoneId()}/custom_hostnames/{$hostnameId}");

        if ($response->successful() && $response->json('success')) {
            return [
                'success' => true,
                'hostname' => $response->json('result'),
            ];
        }

        return ['success' => false, 'message' => 'Hostname not found.'];
    }

    /**
     * A custom domain that is its own zone in this Cloudflare account, with
     * that zone's DNS records for the name. Between zones of one account
     * Cloudflare does not hand the domain on to its custom hostname (O2O only
     * works across accounts), so these records can decide where visitors go
     * whatever origin the custom hostname names. Read only. Null when the API
     * token sees no such zone, which is also all a token scoped to the
     * platform zone can see.
     *
     * @return array{zone: string, records: array<int, array{type: string, content: string, proxied: bool}>}|null
     */
    public function customDomainZoneRecords(string $hostname): ?array
    {
        $fqdn = $this->normalizeCustomHostnameFqdn($hostname);
        if (! $this->isEnabled() || $fqdn === null) {
            return null;
        }

        // members.example.co.uk, then example.co.uk, then co.uk: the first
        // name Cloudflare knows as a zone is the domain's zone.
        $labels = explode('.', $fqdn);
        for (; count($labels) >= 2; array_shift($labels)) {
            $zoneName = implode('.', $labels);
            $zone = $this->client()->get('zones', ['name' => $zoneName]);
            $zoneId = $zone->successful() ? trim((string) $zone->json('result.0.id', '')) : '';
            if ($zoneId === '') {
                continue;
            }
            if ($zoneId === $this->runtimeZoneId()) {
                return null;
            }

            $dns = $this->client()->get("zones/{$zoneId}/dns_records", ['name' => $fqdn, 'per_page' => 100]);
            $records = [];
            foreach ((array) ($dns->successful() ? $dns->json('result', []) : []) as $record) {
                if (is_array($record) && in_array(strtoupper((string) ($record['type'] ?? '')), ['A', 'AAAA', 'CNAME'], true)) {
                    $records[] = [
                        'type' => strtoupper((string) $record['type']),
                        'content' => strtolower(trim((string) ($record['content'] ?? ''), '.')),
                        'proxied' => (bool) ($record['proxied'] ?? false),
                    ];
                }
            }

            return ['zone' => $zoneName, 'records' => $records];
        }

        return null;
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::baseUrl('https://api.cloudflare.com/client/v4/')
            ->withToken($this->runtimeApiToken())
            ->acceptJson()
            ->timeout(15);
    }

    private function runtimeEnabledFlag(): bool
    {
        $fromSetting = $this->safeSetting('cluster.cloudflare.enabled');
        if ($fromSetting !== null) {
            return filter_var($fromSetting, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) config('cluster.cloudflare.enabled', false);
    }

    private function runtimeApiToken(): string
    {
        $fromSetting = $this->safeSetting('cluster.cloudflare.api_token');
        if ($fromSetting !== null) {
            return trim((string) $fromSetting);
        }

        return trim((string) config('cluster.cloudflare.api_token', ''));
    }

    private function runtimeZoneId(): string
    {
        $fromSetting = $this->safeSetting('cluster.cloudflare.zone_id');
        if ($fromSetting !== null) {
            return trim((string) $fromSetting);
        }

        return trim((string) config('cluster.cloudflare.zone_id', ''));
    }

    private function runtimeBaseDomain(): string
    {
        $fromSetting = $this->safeSetting('cluster.cloudflare.base_domain');
        if ($fromSetting !== null) {
            $candidate = trim((string) $fromSetting);

            return $candidate !== '' ? $candidate : 'gyms.software';
        }

        return trim((string) config('cluster.cloudflare.base_domain', 'gyms.software'));
    }

    private function runtimeFallbackOrigin(): string
    {
        $fromSetting = $this->safeSetting('cluster.cloudflare.fallback_origin');
        if ($fromSetting !== null) {
            return trim((string) $fromSetting);
        }

        return trim((string) config('cluster.cloudflare.fallback_origin', ''));
    }

    private function normalizeSubdomain(string $subdomain): string
    {
        $subdomain = strtolower(trim($subdomain));
        $baseDomain = strtolower($this->runtimeBaseDomain());
        $suffix = '.'.$baseDomain;

        if ($baseDomain !== '' && str_ends_with($subdomain, $suffix)) {
            $subdomain = substr($subdomain, 0, -strlen($suffix));
        }

        return trim($subdomain, '.');
    }

    private function normalizeCustomHostnameFqdn(string $hostname): ?string
    {
        $candidate = trim($hostname);
        if ($candidate === '') {
            return null;
        }

        if (str_contains($candidate, '://')) {
            $parts = parse_url($candidate);
            if (! is_array($parts)) {
                return null;
            }

            $candidate = (string) ($parts['host'] ?? '');
            if ($candidate === '') {
                return null;
            }
        } else {
            $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
            $candidate = explode('/', $candidate, 2)[0];
            $candidate = explode('?', $candidate, 2)[0];
            $candidate = explode('#', $candidate, 2)[0];
        }

        $candidate = strtolower(trim($candidate, '.'));
        if ($candidate === '' || strlen($candidate) > 253) {
            return null;
        }

        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return null;
        }

        $labels = explode('.', $candidate);
        if (count($labels) < 2) {
            return null;
        }

        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63) {
                return null;
            }

            if (! preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) {
                return null;
            }
        }

        return $candidate;
    }

    private function normalizeOriginServer(?string $originServer): ?string
    {
        if (! is_string($originServer)) {
            return null;
        }

        $candidate = trim($originServer);
        if ($candidate === '') {
            return null;
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            $port = parse_url($candidate, PHP_URL_PORT);

            if (is_string($host) && $host !== '') {
                $candidate = $host;
                if (is_int($port) && $port > 0) {
                    $candidate .= ':'.$port;
                }
            }
        } else {
            $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
            $candidate = rtrim($candidate, '/');
            if (str_contains($candidate, '/')) {
                $candidate = explode('/', $candidate, 2)[0];
            }
        }

        return trim($candidate) !== '' ? trim($candidate) : null;
    }

    /**
     * @return array{success: bool, origin?: string, message?: string}
     */
    private function resolveCustomOriginServer(string $subdomain, string $origin): array
    {
        $parts = $this->splitHostAndPort($origin);
        $host = $parts['host'];
        $port = $parts['port'];

        if (! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $nodeOrigin = $this->ensureNodeHostnameRecord($host);
            if (($nodeOrigin['handled'] ?? false) === true) {
                if (! ($nodeOrigin['success'] ?? false)) {
                    return [
                        'success' => false,
                        'message' => (string) ($nodeOrigin['message'] ?? 'Failed to ensure node origin hostname DNS record.'),
                    ];
                }

                $managedNodeOrigin = $this->managedOriginHostnameForNodeHost($host);
                if ($managedNodeOrigin !== null) {
                    $ensureManaged = $this->ensureManagedOriginHostnameRecord($managedNodeOrigin);
                    if (! ($ensureManaged['success'] ?? false)) {
                        return [
                            'success' => false,
                            'message' => (string) ($ensureManaged['message'] ?? 'Managed custom origin hostname is missing DNS record.'),
                        ];
                    }

                    $resolved = $managedNodeOrigin;
                    if ($port !== null && $port !== '') {
                        $resolved .= ':'.$port;
                    }

                    return ['success' => true, 'origin' => $resolved];
                }

                return ['success' => true, 'origin' => $origin];
            }

            $ensureManaged = $this->ensureManagedOriginHostnameRecord($host);
            if (! ($ensureManaged['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => (string) ($ensureManaged['message'] ?? 'Managed custom origin hostname is missing DNS record.'),
                ];
            }

            return ['success' => true, 'origin' => $origin];
        }

        $managedHostname = $this->buildManagedOriginHostname($subdomain, $host);
        $upsert = $this->upsertDnsARecord($managedHostname, $host, true);
        if (! ($upsert['success'] ?? false)) {
            return [
                'success' => false,
                'message' => (string) ($upsert['message'] ?? 'Unable to create Cloudflare DNS record for origin host.'),
            ];
        }

        $resolved = $managedHostname;
        if ($port !== null && $port !== '') {
            $resolved .= ':'.$port;
        }

        return ['success' => true, 'origin' => $resolved];
    }

    /**
     * Ensure a node hostname origin (e.g. europe-01.gyms.software) has
     * an explicit DNS-only A record to its latest launch IPv4.
     *
     * @return array{handled: bool, success: bool, message?: string}
     */
    private function ensureNodeHostnameRecord(string $host): array
    {
        $normalizedHost = $this->normalizeHost($host);
        if ($normalizedHost === '') {
            return ['handled' => false, 'success' => true];
        }

        $baseDomain = $this->normalizeHost($this->runtimeBaseDomain());
        if ($baseDomain === '') {
            return ['handled' => false, 'success' => true];
        }

        $suffix = '.'.$baseDomain;
        if (! str_ends_with($normalizedHost, $suffix)) {
            return ['handled' => false, 'success' => true];
        }

        $nodeSubdomain = trim(substr($normalizedHost, 0, -strlen($suffix)), '.');
        if ($nodeSubdomain === '' || str_starts_with($nodeSubdomain, 'origin-')) {
            return ['handled' => false, 'success' => true];
        }

        $node = $this->resolveServerNodeByHostname($normalizedHost);
        if (! $node) {
            return ['handled' => false, 'success' => true];
        }

        $nodeIp = $this->resolveServerNodeLaunchIpv4($node);
        if (! $this->isUsablePublicIpv4($nodeIp)) {
            return [
                'handled' => true,
                'success' => false,
                'message' => "No launch IPv4 available to build Cloudflare node origin for '{$normalizedHost}'.",
            ];
        }

        $upsert = $this->upsertDnsARecord($normalizedHost, $nodeIp, false);
        if (! ($upsert['success'] ?? false)) {
            return [
                'handled' => true,
                'success' => false,
                'message' => (string) ($upsert['message'] ?? "Unable to create Cloudflare DNS record for '{$normalizedHost}'."),
            ];
        }

        return [
            'handled' => true,
            'success' => true,
        ];
    }

    /**
     * Ensure a managed origin host (origin-*.base-domain) has a DNS record.
     *
     * @return array{success: bool, message?: string}
     */
    private function ensureManagedOriginHostnameRecord(string $host): array
    {
        $normalizedHost = $this->normalizeHost($host);
        if (! $this->isManagedOriginHostname($normalizedHost)) {
            return ['success' => true];
        }

        $existingRecords = $this->findDnsRecordsByName($normalizedHost);
        $existingARecord = null;
        foreach ($existingRecords as $record) {
            if (! is_array($record)) {
                continue;
            }

            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            $name = $this->normalizeHost((string) ($record['name'] ?? ''));
            if ($type === 'A' && $name === $normalizedHost) {
                $existingARecord = $record;
                break;
            }
        }

        $desiredIp = null;
        $nodeHost = $this->resolveNodeHostnameForManagedOrigin($normalizedHost);
        if ($nodeHost !== null) {
            $node = $this->resolveServerNodeByHostname($nodeHost);
            if (! $node) {
                if ($existingARecord === null) {
                    return [
                        'success' => false,
                        'message' => "Managed origin hostname '{$normalizedHost}' is missing DNS and no matching server node was found for '{$nodeHost}'.",
                    ];
                }
            } else {
                $nodeIp = $this->resolveServerNodeLaunchIpv4($node);
                if ($this->isUsablePublicIpv4($nodeIp)) {
                    $desiredIp = $nodeIp;
                } elseif ($existingARecord === null) {
                    return [
                        'success' => false,
                        'message' => "Managed origin hostname '{$normalizedHost}' is missing DNS and no launch IPv4 is available for '{$nodeHost}'.",
                    ];
                }
            }
        }

        if ($desiredIp === null && is_array($existingARecord)) {
            $existingIp = trim((string) ($existingARecord['content'] ?? ''));
            if ($this->isUsablePublicIpv4($existingIp)) {
                $desiredIp = $existingIp;
            }
        }

        if (! $this->isUsablePublicIpv4((string) $desiredIp)) {
            return [
                'success' => false,
                'message' => "Managed origin hostname '{$normalizedHost}' is missing DNS and could not be resolved to a valid origin IPv4 address.",
            ];
        }

        return $this->upsertDnsARecord($normalizedHost, (string) $desiredIp, true);
    }

    /**
     * @return array{host: string, port: string|null}
     */
    private function splitHostAndPort(string $origin): array
    {
        $candidate = trim($origin);
        if ($candidate === '') {
            return ['host' => '', 'port' => null];
        }

        $parsed = parse_url('http://'.$candidate);
        if (! is_array($parsed)) {
            return ['host' => $candidate, 'port' => null];
        }

        $host = trim((string) ($parsed['host'] ?? $candidate));
        $port = isset($parsed['port']) ? (string) $parsed['port'] : null;

        return [
            'host' => $host,
            'port' => $port !== null && $port !== '' ? $port : null,
        ];
    }

    private function buildManagedOriginHostname(string $subdomain, string $ipAddress): string
    {
        $normalizedSubdomain = strtolower(trim($this->normalizeSubdomain($subdomain)));
        if ($normalizedSubdomain !== '') {
            $labelSeed = str_replace('.', '-', $normalizedSubdomain);
        } else {
            $labelSeed = str_replace('.', '-', trim($ipAddress));
        }

        $labelSeed = preg_replace('/[^a-z0-9-]/', '-', $labelSeed) ?? '';
        $labelSeed = preg_replace('/-+/', '-', $labelSeed) ?? '';
        $labelSeed = trim($labelSeed, '-');
        if ($labelSeed === '') {
            $labelSeed = 'origin';
        }

        $prefix = 'origin-';
        $maxSeedLength = max(1, 63 - strlen($prefix));
        $label = $prefix.substr($labelSeed, 0, $maxSeedLength);

        return $label.'.'.$this->runtimeBaseDomain();
    }

    private function isManagedOriginHostname(string $host): bool
    {
        $normalizedHost = $this->normalizeHost($host);
        $baseDomain = $this->normalizeHost($this->runtimeBaseDomain());
        if ($normalizedHost === '' || $baseDomain === '') {
            return false;
        }

        $suffix = '.'.$baseDomain;
        if (! str_ends_with($normalizedHost, $suffix)) {
            return false;
        }

        $label = trim(substr($normalizedHost, 0, -strlen($suffix)), '.');

        return $label !== '' && str_starts_with($label, 'origin-');
    }

    private function resolveNodeHostnameForManagedOrigin(string $managedOriginHost): ?string
    {
        $normalizedHost = $this->normalizeHost($managedOriginHost);
        if (! $this->isManagedOriginHostname($normalizedHost)) {
            return null;
        }

        $baseDomain = $this->normalizeHost($this->runtimeBaseDomain());
        $suffix = '.'.$baseDomain;
        $label = trim(substr($normalizedHost, 0, -strlen($suffix)), '.');
        $nodeLabel = trim(substr($label, strlen('origin-')), '.');

        if ($nodeLabel === '') {
            return null;
        }

        return $nodeLabel.'.'.$baseDomain;
    }

    private function managedOriginHostnameForNodeHost(string $nodeHost): ?string
    {
        $normalizedHost = $this->normalizeHost($nodeHost);
        $baseDomain = $this->normalizeHost($this->runtimeBaseDomain());
        if ($normalizedHost === '' || $baseDomain === '') {
            return null;
        }

        $suffix = '.'.$baseDomain;
        if (! str_ends_with($normalizedHost, $suffix)) {
            return null;
        }

        $nodeSubdomain = trim(substr($normalizedHost, 0, -strlen($suffix)), '.');
        if ($nodeSubdomain === '' || str_starts_with($nodeSubdomain, 'origin-')) {
            return null;
        }

        return 'origin-'.$nodeSubdomain.'.'.$baseDomain;
    }

    /**
     * A node's own hostname and mail hosts are DNS-only records. Only an
     * explicit proxied=false counts, so a record we cannot read is not
     * mistaken for one.
     *
     * @param  array<int, array<string, mixed>>  $records
     */
    private function hasDnsOnlyAddressRecord(array $records): bool
    {
        foreach ($records as $record) {
            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            if (in_array($type, ['A', 'AAAA', 'CNAME'], true)
                && array_key_exists('proxied', $record)
                && $record['proxied'] === false) {
                return true;
            }
        }

        return false;
    }

    private function dnsOnlyRecordMessage(string $fqdn): string
    {
        return $fqdn.' already points at another server, so it was left unchanged.';
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function upsertDnsARecord(string $fqdn, string $ipAddress, bool $proxied = false, bool $keepDnsOnlyRecords = false): array
    {
        $zoneId = $this->runtimeZoneId();
        $records = $this->findDnsRecordsByName($fqdn);
        if ($keepDnsOnlyRecords && $this->hasDnsOnlyAddressRecord($records)) {
            return ['success' => false, 'message' => $this->dnsOnlyRecordMessage($fqdn)];
        }

        $aRecords = [];
        $conflictingRecords = [];
        foreach ($records as $record) {
            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            if ($type === 'A') {
                $aRecords[] = $record;

                continue;
            }

            if (in_array($type, ['AAAA', 'CNAME'], true)) {
                $conflictingRecords[] = $record;
            }
        }

        foreach ($conflictingRecords as $conflict) {
            $recordId = trim((string) ($conflict['id'] ?? ''));
            if ($recordId === '') {
                return ['success' => false, 'message' => 'Cloudflare DNS conflict cleanup found a record without id.'];
            }

            $delete = $this->deleteDnsRecordById($recordId);
            if (! ($delete['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => (string) ($delete['message'] ?? 'Failed to delete conflicting Cloudflare DNS record.'),
                ];
            }
        }

        if ($aRecords !== []) {
            $primary = $aRecords[0];
            $primaryId = trim((string) ($primary['id'] ?? ''));
            if ($primaryId === '') {
                return ['success' => false, 'message' => 'Cloudflare DNS record lookup returned missing id.'];
            }

            $currentContent = trim((string) ($primary['content'] ?? ''));
            $currentProxied = (bool) ($primary['proxied'] ?? false);
            if ($currentContent !== $ipAddress || $currentProxied !== $proxied) {
                $updatePayload = [
                    'type' => 'A',
                    'name' => $fqdn,
                    'content' => $ipAddress,
                    'ttl' => 1,
                    'proxied' => $proxied,
                ];

                $updateResponse = $this->client()->put("zones/{$zoneId}/dns_records/{$primaryId}", $updatePayload);
                if (! ($updateResponse->successful() && (bool) $updateResponse->json('success'))) {
                    $errors = $updateResponse->json('errors', []);
                    $message = is_array($errors) && isset($errors[0]['message']) ? (string) $errors[0]['message'] : 'Failed to update Cloudflare DNS record.';

                    return ['success' => false, 'message' => $this->withCloudflareAuthHint($message)];
                }
            }

            // Remove duplicate A records for deterministic node routing.
            foreach (array_slice($aRecords, 1) as $duplicate) {
                $duplicateId = trim((string) ($duplicate['id'] ?? ''));
                if ($duplicateId === '') {
                    continue;
                }

                $delete = $this->deleteDnsRecordById($duplicateId);
                if (! ($delete['success'] ?? false)) {
                    return [
                        'success' => false,
                        'message' => (string) ($delete['message'] ?? 'Failed to delete duplicate Cloudflare A record.'),
                    ];
                }
            }

            return ['success' => true];
        }

        $createPayload = [
            'type' => 'A',
            'name' => $fqdn,
            'content' => $ipAddress,
            'ttl' => 1,
            'proxied' => $proxied,
        ];

        $createResponse = $this->client()->post("zones/{$zoneId}/dns_records", $createPayload);
        if ($createResponse->successful() && (bool) $createResponse->json('success')) {
            return ['success' => true];
        }

        $errors = $createResponse->json('errors', []);
        $message = is_array($errors) && isset($errors[0]['message']) ? (string) $errors[0]['message'] : 'Failed to create Cloudflare DNS record.';

        return ['success' => false, 'message' => $this->withCloudflareAuthHint($message)];
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function upsertDnsCnameRecord(string $fqdn, string $target, bool $proxied = true, bool $keepDnsOnlyRecords = false): array
    {
        $zoneId = $this->runtimeZoneId();
        $records = $this->findDnsRecordsByName($fqdn);
        if ($keepDnsOnlyRecords && $this->hasDnsOnlyAddressRecord($records)) {
            return ['success' => false, 'message' => $this->dnsOnlyRecordMessage($fqdn)];
        }

        $cnameRecords = [];
        $conflictingRecords = [];
        foreach ($records as $record) {
            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            if ($type === 'CNAME') {
                $cnameRecords[] = $record;

                continue;
            }

            // A CNAME cannot coexist with address records for the same name.
            if (in_array($type, ['A', 'AAAA'], true)) {
                $conflictingRecords[] = $record;
            }
        }

        foreach ($conflictingRecords as $conflict) {
            $recordId = trim((string) ($conflict['id'] ?? ''));
            if ($recordId === '') {
                return ['success' => false, 'message' => 'Cloudflare DNS conflict cleanup found a record without id.'];
            }

            $delete = $this->deleteDnsRecordById($recordId);
            if (! ($delete['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => (string) ($delete['message'] ?? 'Failed to delete conflicting Cloudflare DNS record.'),
                ];
            }
        }

        if ($cnameRecords !== []) {
            $primary = $cnameRecords[0];
            $primaryId = trim((string) ($primary['id'] ?? ''));
            if ($primaryId === '') {
                return ['success' => false, 'message' => 'Cloudflare DNS record lookup returned missing id.'];
            }

            $currentContent = trim((string) ($primary['content'] ?? ''));
            $currentProxied = (bool) ($primary['proxied'] ?? false);
            if (strcasecmp($currentContent, $target) !== 0 || $currentProxied !== $proxied) {
                $updateResponse = $this->client()->put("zones/{$zoneId}/dns_records/{$primaryId}", [
                    'type' => 'CNAME',
                    'name' => $fqdn,
                    'content' => $target,
                    'ttl' => 1,
                    'proxied' => $proxied,
                ]);

                if (! ($updateResponse->successful() && (bool) $updateResponse->json('success'))) {
                    $errors = $updateResponse->json('errors', []);
                    $message = is_array($errors) && isset($errors[0]['message'])
                        ? (string) $errors[0]['message']
                        : 'Failed to update Cloudflare DNS record.';

                    return ['success' => false, 'message' => $this->withCloudflareAuthHint($message)];
                }
            }

            // Keep one record per name so tenant routing stays deterministic.
            foreach (array_slice($cnameRecords, 1) as $duplicate) {
                $duplicateId = trim((string) ($duplicate['id'] ?? ''));
                if ($duplicateId === '') {
                    continue;
                }

                $delete = $this->deleteDnsRecordById($duplicateId);
                if (! ($delete['success'] ?? false)) {
                    return [
                        'success' => false,
                        'message' => (string) ($delete['message'] ?? 'Failed to delete duplicate Cloudflare CNAME record.'),
                    ];
                }
            }

            return ['success' => true];
        }

        $createResponse = $this->client()->post("zones/{$zoneId}/dns_records", [
            'type' => 'CNAME',
            'name' => $fqdn,
            'content' => $target,
            'ttl' => 1,
            'proxied' => $proxied,
        ]);

        if ($createResponse->successful() && (bool) $createResponse->json('success')) {
            return ['success' => true];
        }

        $errors = $createResponse->json('errors', []);
        $message = is_array($errors) && isset($errors[0]['message'])
            ? (string) $errors[0]['message']
            : 'Failed to create Cloudflare DNS record.';

        return ['success' => false, 'message' => $this->withCloudflareAuthHint($message)];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function findDnsRecordsByName(string $fqdn): array
    {
        $zoneId = $this->runtimeZoneId();
        $response = $this->client()->get("zones/{$zoneId}/dns_records", [
            'name' => $fqdn,
            'per_page' => 100,
            'page' => 1,
        ]);

        if (! $response->successful() || ! (bool) $response->json('success')) {
            return [];
        }

        $records = $response->json('result', []);
        if (! is_array($records)) {
            return [];
        }

        $normalizedName = $this->normalizeHost($fqdn);
        $filtered = array_values(array_filter($records, function (mixed $record) use ($normalizedName): bool {
            if (! is_array($record)) {
                return false;
            }

            $name = $this->normalizeHost((string) ($record['name'] ?? ''));

            return $name === $normalizedName;
        }));

        return $filtered;
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function deleteDnsRecordById(string $recordId): array
    {
        $zoneId = $this->runtimeZoneId();
        $id = trim($recordId);
        if ($id === '') {
            return ['success' => false, 'message' => 'DNS record id is empty.'];
        }

        $response = $this->client()->delete("zones/{$zoneId}/dns_records/{$id}");
        if ($response->successful() && (bool) $response->json('success', false)) {
            return ['success' => true];
        }

        $errors = $response->json('errors', []);
        $message = is_array($errors) && isset($errors[0]['message']) ? (string) $errors[0]['message'] : 'Failed to delete Cloudflare DNS record.';

        return ['success' => false, 'message' => $this->withCloudflareAuthHint($message)];
    }

    private function resolveServerNodeByHostname(string $host): ?ServerNode
    {
        $normalizedHost = $this->normalizeHost($host);
        if ($normalizedHost === '') {
            return null;
        }

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->whereNotNull('url')
            ->get(['id', 'uuid', 'url']);

        return $nodes->first(function (ServerNode $node) use ($normalizedHost): bool {
            $url = trim((string) $node->url);
            if ($url === '') {
                return false;
            }

            $candidateHost = parse_url($url, PHP_URL_HOST);
            if (! is_string($candidateHost) || trim($candidateHost) === '') {
                $candidateHost = $url;
            }

            return $this->normalizeHost((string) $candidateHost) === $normalizedHost;
        });
    }

    private function resolveServerNodeLaunchIpv4(ServerNode $node): ?string
    {
        $launchIp = trim((string) $node->launches()
            ->whereNotNull('vultr_instance_ip')
            ->latest('id')
            ->value('vultr_instance_ip'));

        return $this->isUsablePublicIpv4($launchIp) ? $launchIp : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findDnsARecordByName(string $fqdn): ?array
    {
        $zoneId = $this->runtimeZoneId();
        $response = $this->client()->get("zones/{$zoneId}/dns_records", [
            'type' => 'A',
            'name' => $fqdn,
            'per_page' => 20,
            'page' => 1,
        ]);

        if (! $response->successful() || ! (bool) $response->json('success')) {
            return null;
        }

        $records = $response->json('result', []);
        if (! is_array($records)) {
            return null;
        }

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            $name = strtolower(trim((string) ($record['name'] ?? '')));
            if ($type === 'A' && $name === strtolower(trim($fqdn))) {
                return $record;
            }
        }

        return null;
    }

    private function isUsablePublicIpv4(string $ip): bool
    {
        $candidate = trim($ip);
        if ($candidate === '') {
            return false;
        }

        if (! filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        return ! in_array($candidate, ['0.0.0.0', '127.0.0.1'], true);
    }

    private function normalizeHost(string $host): string
    {
        $normalized = strtolower(trim($host));
        if ($normalized === '') {
            return '';
        }

        if (str_contains($normalized, '://')) {
            $parsed = parse_url($normalized, PHP_URL_HOST);
            if (is_string($parsed) && trim($parsed) !== '') {
                $normalized = strtolower(trim($parsed));
            }
        }

        $normalized = rtrim($normalized, '.');
        if (str_contains($normalized, ':')) {
            $parsedHost = parse_url('http://'.$normalized, PHP_URL_HOST);
            if (is_string($parsedHost) && trim($parsedHost) !== '') {
                $normalized = strtolower(trim($parsedHost));
            } else {
                $normalized = explode(':', $normalized, 2)[0];
            }
        }

        return trim($normalized);
    }

    private function findCustomHostnameIdByHostname(string $hostname): ?string
    {
        $response = $this->listCustomHostnames($hostname, 1, 10);
        if (! (bool) ($response['success'] ?? false)) {
            return null;
        }

        $matches = is_array($response['hostnames'] ?? null) ? $response['hostnames'] : [];
        foreach ($matches as $item) {
            if (! is_array($item)) {
                continue;
            }

            if ((string) ($item['hostname'] ?? '') !== $hostname) {
                continue;
            }

            $id = (string) ($item['id'] ?? '');
            if ($id !== '') {
                return $id;
            }
        }

        return null;
    }

    private function safeSetting(string $key): mixed
    {
        try {
            return Setting::get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    private function withCloudflareAuthHint(string $message): string
    {
        $trimmed = trim($message);
        $lower = mb_strtolower($trimmed);
        if (! str_contains($lower, 'authentication error') && ! str_contains($lower, 'permission')) {
            return $trimmed;
        }

        return $trimmed
            .' Cloudflare token must include zone access for this domain with permissions: '
            .'Zone -> DNS -> Edit and Zone -> SSL and Certificates -> Edit (used by the Custom Hostnames API).';
    }
}
