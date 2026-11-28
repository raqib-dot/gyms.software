<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\Setting;
use App\Services\CloudflareSaasService;
use App\Services\ServerConnector;
use App\Services\TenantMigrationService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ClusterAuditCloudflareOrigins extends Command
{
    protected $signature = 'cluster:audit-cloudflare-origins
        {--include-gyms : Also audit gym custom hostnames}
        {--limit=0 : Max records per section (0 = no limit)}';

    protected $description = 'Audit Cloudflare SaaS hostname->origin mapping and detect DNS conflicts.';

    /**
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $dnsByNameCache = [];

    /**
     * @var array<string, array<string, mixed>|null>
     */
    private array $customHostnameCache = [];

    public function handle(CloudflareSaasService $cloudflare): int
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->error('This command must run on the admin node.');
            return self::FAILURE;
        }

        $runtime = $cloudflare->runtimeConfig();
        $zoneId = trim((string) ($runtime['zone_id'] ?? ''));
        $baseDomain = strtolower(trim((string) ($runtime['base_domain'] ?? ''), '.'));
        $enabled = (bool) ($runtime['configured'] ?? false);
        $token = $this->resolveApiToken();

        if (!$enabled || $zoneId === '' || $baseDomain === '' || $token === '') {
            $this->error('Cloudflare SaaS is not fully configured (enabled/token/zone/base-domain required).');
            return self::FAILURE;
        }

        $limit = max(0, (int) $this->option('limit'));
        $includeGyms = (bool) $this->option('include-gyms');

        $this->info('Cloudflare Origin Audit');
        $this->line('Zone ID: ' . $zoneId);
        $this->line('Base domain: ' . $baseDomain);
        $zoneDetails = $this->zoneDetails($token, $zoneId);
        if ($zoneDetails !== null) {
            $zoneName = (string) ($zoneDetails['name'] ?? '');
            $zoneStatus = (string) ($zoneDetails['status'] ?? '');
            $zoneNs = array_values(array_filter(array_map(
                static fn (mixed $value): string => strtolower(trim((string) $value, '.')),
                is_array($zoneDetails['name_servers'] ?? null) ? $zoneDetails['name_servers'] : []
            )));
            $publicNs = $this->resolvePublicNs($baseDomain);

            $this->line('Zone name: ' . ($zoneName !== '' ? $zoneName : '(unknown)'));
            $this->line('Zone status: ' . ($zoneStatus !== '' ? $zoneStatus : '(unknown)'));

            if ($zoneNs !== []) {
                $this->line('Zone NS (Cloudflare API): ' . implode(', ', $zoneNs));
            }
            if ($publicNs !== []) {
                $this->line('Public NS (DNS lookup): ' . implode(', ', $publicNs));
            }

            if ($zoneNs !== [] && $publicNs !== []) {
                $diffA = array_diff($zoneNs, $publicNs);
                $diffB = array_diff($publicNs, $zoneNs);
                if ($diffA !== [] || $diffB !== []) {
                    $this->warn('Zone NS mismatch detected: the configured Zone ID may not be the currently delegated live zone.');
                }
            }
        }

        $nodeRows = $this->auditNodes($token, $zoneId, $baseDomain, $limit);
        $this->newLine();
        $this->table(['Node', 'Status', 'Summary'], $nodeRows);

        $gymRows = [];
        if ($includeGyms) {
            $gymRows = $this->auditGyms($token, $zoneId, $baseDomain, $limit);
            $this->newLine();
            $this->table(['Gym', 'Status', 'Summary'], $gymRows);
        }

        $nodeFailures = collect($nodeRows)->where('Status', 'FAIL')->count();
        $gymFailures = collect($gymRows)->where('Status', 'FAIL')->count();
        $totalFailures = $nodeFailures + $gymFailures;

        $this->newLine();
        $this->line("Failures: {$totalFailures}");

        return $totalFailures > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<int, array{Node: string, Status: string, Summary: string}>
     */
    private function auditNodes(string $token, string $zoneId, string $baseDomain, int $limit): array
    {
        $rows = [];

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->orderBy('id')
            ->get(['id', 'uuid', 'name', 'url', 'api_token_encrypted']);

        foreach ($nodes as $node) {
            if ($limit > 0 && count($rows) >= $limit) {
                break;
            }

            $nodeHost = $this->extractHost((string) $node->url);
            $summaryBits = [];
            $issues = [];

            if ($nodeHost === null) {
                $rows[] = [
                    'Node' => '#'.$node->id.' '.$node->name,
                    'Status' => 'FAIL',
                    'Summary' => 'Invalid server URL host.',
                ];
                continue;
            }

            $subdomain = $this->extractSubdomainForBaseDomain($nodeHost, $baseDomain);
            if ($subdomain === null) {
                $rows[] = [
                    'Node' => '#'.$node->id.' '.$node->name,
                    'Status' => 'FAIL',
                    'Summary' => "Host '{$nodeHost}' is outside base domain '{$baseDomain}'.",
                ];
                continue;
            }

            $expectedOriginHost = $this->buildManagedOriginHostname($subdomain, $baseDomain);
            $latestLaunch = ServerNodeLaunch::query()
                ->where('server_node_id', $node->id)
                ->latest('id')
                ->first(['id', 'vultr_instance_ip']);
            $latestIp = trim((string) ($latestLaunch?->vultr_instance_ip ?? ''));
            $custom = $this->customHostnameByName($token, $zoneId, $nodeHost);
            if ($custom === null) {
                $summaryBits[] = 'custom_hostname=absent';
            } else {
                $hostnameStatus = strtolower(trim((string) ($custom['status'] ?? '')));
                $sslStatus = strtolower(trim((string) data_get($custom, 'ssl.status', '')));
                if ($hostnameStatus !== '' && $hostnameStatus !== 'active') {
                    $issues[] = "custom hostname status={$hostnameStatus}";
                }
                if ($sslStatus !== '' && !in_array($sslStatus, ['active', 'active_renewal'], true)) {
                    $issues[] = "custom hostname ssl.status={$sslStatus}";
                }
                $verificationErrors = data_get($custom, 'verification_errors');
                if (is_array($verificationErrors) && $verificationErrors !== []) {
                    $issues[] = 'custom hostname verification errors: ' . $this->formatVerificationErrors($verificationErrors);
                }

                $originServer = trim((string) ($custom['custom_origin_server'] ?? ''));
                $originHost = $this->extractHost($originServer);
                if ($originHost === null) {
                    $issues[] = 'custom origin is empty/invalid';
                } elseif ($originHost !== $expectedOriginHost) {
                    $issues[] = "origin mismatch ({$originHost} != {$expectedOriginHost})";
                } else {
                    $summaryBits[] = 'origin=' . $originHost;
                }
            }

            $originDnsRecords = $this->dnsRecordsByName($token, $zoneId, $expectedOriginHost);
            if ($originDnsRecords === []) {
                $issues[] = "missing DNS for {$expectedOriginHost}";
            } else {
                $aRecord = $this->firstRecordOfTypes($originDnsRecords, ['A']);
                if ($aRecord === null) {
                    $issues[] = "origin DNS has no A record ({$expectedOriginHost})";
                } else {
                    $content = trim((string) ($aRecord['content'] ?? ''));
                    if ($latestIp !== '' && filter_var($latestIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $content !== $latestIp) {
                        $issues[] = "origin A mismatch ({$content} != {$latestIp})";
                    } else {
                        $summaryBits[] = "origin_ip={$content}";
                    }
                }
            }

            $directHostRecords = $this->dnsRecordsByName($token, $zoneId, $nodeHost);
            $hasManagedDirectNodeDns = false;
            $directARecord = $this->firstRecordOfTypes($directHostRecords, ['A']);
            if ($directARecord !== null) {
                $directIp = trim((string) ($directARecord['content'] ?? ''));
                $directProxied = (bool) ($directARecord['proxied'] ?? false);

                if ($latestIp !== '' && filter_var($latestIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $directIp !== $latestIp) {
                    $issues[] = "direct DNS A mismatch on {$nodeHost} ({$directIp} != {$latestIp})";
                } else {
                    $hasManagedDirectNodeDns = true;
                    if ($directProxied) {
                        $issues[] = "direct DNS A on {$nodeHost} is proxied (expected dns_only)";
                    }
                    $summaryBits[] = 'direct_dns=' . $directIp . ($directProxied ? ' (proxied)' : ' (dns_only)');
                }
            }

            $directCnameRecord = $this->firstRecordOfTypes($directHostRecords, ['CNAME']);
            if ($directCnameRecord !== null) {
                $target = trim((string) ($directCnameRecord['content'] ?? ''));
                $issues[] = "direct DNS CNAME exists on {$nodeHost} ({$target}) and can shadow SaaS hostname";
            }

            $directAaaaRecord = $this->firstRecordOfTypes($directHostRecords, ['AAAA']);
            if ($directAaaaRecord !== null) {
                $content = trim((string) ($directAaaaRecord['content'] ?? ''));
                $issues[] = "direct DNS AAAA exists on {$nodeHost} ({$content}) and can shadow SaaS hostname";
            }

            $wildcardRecords = $this->recordsOfTypes(
                $this->dnsRecordsByName($token, $zoneId, '*.' . $baseDomain),
                ['A', 'AAAA', 'CNAME']
            );
            if ($wildcardRecords !== []) {
                $wildcardTypes = implode(',', array_unique(array_map(
                    static fn (array $record): string => strtoupper((string) ($record['type'] ?? '')),
                    $wildcardRecords
                )));
                $wildcardTargets = implode(',', array_unique(array_map(
                    static fn (array $record): string => trim((string) ($record['content'] ?? '')),
                    $wildcardRecords
                )));

                if (!$hasManagedDirectNodeDns) {
                    $issues[] = "wildcard DNS exists (*.{$baseDomain}, {$wildcardTypes} => {$wildcardTargets}) and may shadow SaaS hostname routing";
                } else {
                    $summaryBits[] = "wildcard=present({$wildcardTypes})";
                }
            }

            $nodeToken = $this->decryptedNodeToken($node);
            $adminNodeId = trim((string) config('cluster.node_id', ''));
            if ($nodeToken !== null && $adminNodeId !== '' && filter_var($latestIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $publicProbe = $this->signedPingProbe('https://' . $nodeHost, $adminNodeId, $nodeToken);
                $directProbe = $this->signedPingProbe('http://' . $latestIp, $adminNodeId, $nodeToken, $nodeHost);

                $expectedNodeId = is_string($node->uuid) ? trim((string) $node->uuid) : '';
                $publicOk = (bool) ($publicProbe['success'] ?? false)
                    && $expectedNodeId !== ''
                    && (string) ($publicProbe['node_id'] ?? '') === $expectedNodeId;
                $directOk = (bool) ($directProbe['success'] ?? false)
                    && $expectedNodeId !== ''
                    && (string) ($directProbe['node_id'] ?? '') === $expectedNodeId;

                if (!$publicOk) {
                    $publicMessage = is_string($publicProbe['message'] ?? null) && trim((string) $publicProbe['message']) !== ''
                        ? trim((string) $publicProbe['message'])
                        : 'unexpected response';
                    $publicNodeId = is_string($publicProbe['node_id'] ?? null)
                        ? trim((string) $publicProbe['node_id'])
                        : '';
                    if ($publicNodeId !== '' && $expectedNodeId !== '' && $publicNodeId !== $expectedNodeId) {
                        $publicMessage .= ", node_id={$publicNodeId}, expected={$expectedNodeId}";
                    }

                    // In direct-DNS node routing mode, public HTTPS may be intentionally
                    // unavailable while cluster control-plane traffic still works via
                    // signed direct-origin transport to the same node.
                    if ($directOk && $this->isPublicConnectivityFailure($publicMessage)) {
                        $summaryBits[] = 'public_ping=unreachable(https) | direct_origin_ping=ok';
                    } else {
                        $issues[] = "public signed ping failed ({$publicMessage})";
                        if ($directOk) {
                            $issues[] = 'direct origin ping succeeded (public Cloudflare routing differs from origin path)';
                        }
                    }
                } else {
                    $summaryBits[] = 'public_ping=ok';
                }
            }

            $rows[] = [
                'Node' => '#'.$node->id.' '.$node->name,
                'Status' => $issues === [] ? 'OK' : 'FAIL',
                'Summary' => $issues === []
                    ? implode(' | ', $summaryBits)
                    : implode(' ; ', $issues),
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, array{Gym: string, Status: string, Summary: string}>
     */
    private function auditGyms(string $token, string $zoneId, string $baseDomain, int $limit): array
    {
        $rows = [];

        $gyms = Gym::query()
            ->with(['serverNode:id,url,is_admin_node'])
            ->whereNotNull('subdomain')
            ->where('subdomain', '!=', '')
            ->orderBy('id')
            ->get(['id', 'name', 'subdomain', 'server_node_id']);

        foreach ($gyms as $gym) {
            if ($limit > 0 && count($rows) >= $limit) {
                break;
            }

            $gymHost = strtolower(trim((string) $gym->subdomain, '.')) . '.' . $baseDomain;
            $adminHosted = TenantMigrationService::gymHostedOnAdminNode($gym);
            $issues = [];
            $summaryBits = [];

            // A gym the admin node serves is on Cloudflare's Default origin
            // server (the zone's fallback origin), so its hostname names no
            // origin of its own. A gym on a client node names that node's
            // proxied origin-<node> twin.
            $expectedOriginHost = null;
            if (!$adminHosted) {
                $expectedOriginHost = $this->resolveGymOriginHost($gym);
                if ($expectedOriginHost === null) {
                    $rows[] = [
                        'Gym' => '#'.$gym->id.' '.$gym->name,
                        'Status' => 'FAIL',
                        'Summary' => 'Could not resolve expected origin host from the assigned node.',
                    ];
                    continue;
                }
                $expectedOriginHost = $this->resolveExpectedManagedOriginHost($expectedOriginHost, $baseDomain);
            }

            $custom = $this->customHostnameByName($token, $zoneId, $gymHost);
            if ($custom === null) {
                $issues[] = 'missing custom hostname';
            } else {
                $hostnameStatus = strtolower(trim((string) ($custom['status'] ?? '')));
                $sslStatus = strtolower(trim((string) data_get($custom, 'ssl.status', '')));
                if ($hostnameStatus !== '' && $hostnameStatus !== 'active') {
                    $issues[] = "custom hostname status={$hostnameStatus}";
                }
                if ($sslStatus !== '' && !in_array($sslStatus, ['active', 'active_renewal'], true)) {
                    $issues[] = "custom hostname ssl.status={$sslStatus}";
                }
                $verificationErrors = data_get($custom, 'verification_errors');
                if (is_array($verificationErrors) && $verificationErrors !== []) {
                    $issues[] = 'custom hostname verification errors: ' . $this->formatVerificationErrors($verificationErrors);
                }

                $originHost = $this->extractHost((string) ($custom['custom_origin_server'] ?? ''));
                if ($adminHosted) {
                    if ($originHost !== null) {
                        $issues[] = "origin mismatch ({$originHost} != Default)";
                    } else {
                        $summaryBits[] = 'origin=Default (zone fallback origin)';
                    }
                } elseif ($originHost === null) {
                    $issues[] = 'custom origin is empty/invalid';
                } elseif ($originHost !== $expectedOriginHost) {
                    $issues[] = "origin mismatch ({$originHost} != {$expectedOriginHost})";
                } else {
                    $summaryBits[] = 'origin=' . $originHost;
                }
            }

            $rows[] = [
                'Gym' => '#'.$gym->id.' '.$gym->name,
                'Status' => $issues === [] ? 'OK' : 'FAIL',
                'Summary' => $issues === [] ? implode(' | ', $summaryBits) : implode(' ; ', $issues),
            ];
        }

        return $rows;
    }

    /**
     * The host a client-node gym's origin is built from. Not for a gym the
     * admin node serves: that one is on Cloudflare's Default origin server.
     */
    private function resolveGymOriginHost(Gym $gym): ?string
    {
        if (!$gym->serverNode instanceof ServerNode) {
            return null;
        }

        return $this->extractHost((string) ($gym->serverNode->url ?? ''));
    }

    private function resolveApiToken(): string
    {
        $token = Setting::get('cluster.cloudflare.api_token');
        if (is_string($token) && trim($token) !== '') {
            return trim($token);
        }

        return trim((string) config('cluster.cloudflare.api_token', ''));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function dnsRecordsByName(string $token, string $zoneId, string $name): array
    {
        $cacheKey = strtolower(trim($name));
        if (array_key_exists($cacheKey, $this->dnsByNameCache)) {
            return $this->dnsByNameCache[$cacheKey];
        }

        $response = $this->cloudflareClient($token)->get("zones/{$zoneId}/dns_records", [
            'name' => $name,
            'per_page' => 100,
            'page' => 1,
        ]);

        if (!$response->successful() || !(bool) $response->json('success')) {
            $this->dnsByNameCache[$cacheKey] = [];
            return [];
        }

        $result = $response->json('result', []);
        $records = is_array($result) ? array_values(array_filter($result, 'is_array')) : [];
        $this->dnsByNameCache[$cacheKey] = $records;

        return $records;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function customHostnameByName(string $token, string $zoneId, string $hostname): ?array
    {
        $cacheKey = strtolower(trim($hostname));
        if (array_key_exists($cacheKey, $this->customHostnameCache)) {
            return $this->customHostnameCache[$cacheKey];
        }

        $response = $this->cloudflareClient($token)->get("zones/{$zoneId}/custom_hostnames", [
            'hostname' => $hostname,
            'per_page' => 10,
            'page' => 1,
        ]);

        if (!$response->successful() || !(bool) $response->json('success')) {
            $this->customHostnameCache[$cacheKey] = null;
            return null;
        }

        $items = $response->json('result', []);
        if (!is_array($items)) {
            $this->customHostnameCache[$cacheKey] = null;
            return null;
        }

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            if (strtolower(trim((string) ($item['hostname'] ?? ''))) === $cacheKey) {
                $this->customHostnameCache[$cacheKey] = $item;
                return $item;
            }
        }

        $this->customHostnameCache[$cacheKey] = null;
        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @param array<int, string> $types
     * @return array<int, array<string, mixed>>
     */
    private function recordsOfTypes(array $records, array $types): array
    {
        $normalizedTypes = array_map(static fn (string $type): string => strtoupper(trim($type)), $types);

        return array_values(array_filter($records, static function (array $record) use ($normalizedTypes): bool {
            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            return in_array($type, $normalizedTypes, true);
        }));
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @param array<int, string> $types
     * @return array<string, mixed>|null
     */
    private function firstRecordOfTypes(array $records, array $types): ?array
    {
        $filtered = $this->recordsOfTypes($records, $types);
        return $filtered[0] ?? null;
    }

    private function extractHost(string $value): ?string
    {
        $candidate = trim($value);
        if ($candidate === '') {
            return null;
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            if (is_string($host) && trim($host) !== '') {
                return strtolower(trim($host, '.'));
            }
        }

        $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
        $candidate = rtrim($candidate, '/');
        if (str_contains($candidate, '/')) {
            $candidate = explode('/', $candidate, 2)[0];
        }

        $parsed = parse_url('http://' . $candidate, PHP_URL_HOST);
        if (is_string($parsed) && trim($parsed) !== '') {
            return strtolower(trim($parsed, '.'));
        }

        return null;
    }

    private function extractSubdomainForBaseDomain(string $host, string $baseDomain): ?string
    {
        $normalizedHost = strtolower(trim($host, '.'));
        $normalizedBase = strtolower(trim($baseDomain, '.'));
        $suffix = '.' . $normalizedBase;

        if (!str_ends_with($normalizedHost, $suffix)) {
            return null;
        }

        $subdomain = trim(substr($normalizedHost, 0, -strlen($suffix)), '.');
        return $subdomain !== '' ? $subdomain : null;
    }

    private function buildManagedOriginHostname(string $subdomain, string $baseDomain): string
    {
        $seed = str_replace('.', '-', strtolower(trim($subdomain)));
        $seed = preg_replace('/[^a-z0-9-]/', '-', $seed) ?? '';
        $seed = preg_replace('/-+/', '-', $seed) ?? '';
        $seed = trim($seed, '-');
        if ($seed === '') {
            $seed = 'origin';
        }

        $prefix = 'origin-';
        $maxSeedLength = max(1, 63 - strlen($prefix));
        $label = $prefix . substr($seed, 0, $maxSeedLength);

        return $label . '.' . strtolower(trim($baseDomain, '.'));
    }

    private function resolveExpectedManagedOriginHost(string $originHost, string $baseDomain): string
    {
        $normalizedOrigin = strtolower(trim($originHost, '.'));
        $subdomain = $this->extractSubdomainForBaseDomain($normalizedOrigin, $baseDomain);
        if ($subdomain === null) {
            return $normalizedOrigin;
        }

        if (str_starts_with($subdomain, 'origin-')) {
            return $normalizedOrigin;
        }

        return $this->buildManagedOriginHostname($subdomain, $baseDomain);
    }

    /**
     * @param array<int, mixed> $errors
     */
    private function formatVerificationErrors(array $errors): string
    {
        $messages = [];

        foreach ($errors as $error) {
            if (is_string($error) && trim($error) !== '') {
                $messages[] = trim($error);
                continue;
            }

            if (!is_array($error)) {
                continue;
            }

            $message = trim((string) ($error['message'] ?? $error['error'] ?? ''));
            if ($message !== '') {
                $messages[] = $message;
            }
        }

        $messages = array_values(array_unique(array_filter($messages, static fn (string $message): bool => $message !== '')));
        if ($messages === []) {
            return 'present';
        }

        return implode(' | ', array_slice($messages, 0, 3));
    }

    private function cloudflareClient(string $token): PendingRequest
    {
        return Http::baseUrl('https://api.cloudflare.com/client/v4/')
            ->withToken($token)
            ->acceptJson()
            ->timeout(20);
    }

    private function decryptedNodeToken(ServerNode $node): ?string
    {
        if (!is_string($node->api_token_encrypted) || trim($node->api_token_encrypted) === '') {
            return null;
        }

        try {
            $plain = (string) decrypt($node->api_token_encrypted);
            return $plain !== '' ? $plain : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{success: bool, status: int|null, message: string|null, node_id: string|null}
     */
    private function signedPingProbe(string $baseUrl, string $nodeId, string $token, ?string $hostHeader = null): array
    {
        $path = '/api/internal/ping';
        $timestamp = (string) time();
        $nonce = Str::random(32);
        $payload = implode('.', ['GET', $path, hash('sha256', ''), $timestamp, $nonce]);
        $signature = hash_hmac('sha256', $payload, $token);

        $headers = [
            ServerConnector::NODE_ID_HEADER => $nodeId,
            ServerConnector::TIMESTAMP_HEADER => $timestamp,
            ServerConnector::NONCE_HEADER => $nonce,
            ServerConnector::SIGNATURE_HEADER => $signature,
            'X-Nonce' => $nonce,
        ];
        if (is_string($hostHeader) && trim($hostHeader) !== '') {
            $headers['Host'] = trim($hostHeader);
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout(20)
                ->connectTimeout(8)
                ->withHeaders($headers)
                ->get(rtrim($baseUrl, '/') . $path, ['__cn' => $nonce, 'cn' => $nonce]);

            return [
                'success' => $response->successful() && (bool) $response->json('success', false),
                'status' => $response->status(),
                'message' => is_string($response->json('message')) ? (string) $response->json('message') : null,
                'node_id' => is_string($response->json('node_id')) ? (string) $response->json('node_id') : null,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'status' => null,
                'message' => mb_substr($e->getMessage(), 0, 220),
                'node_id' => null,
            ];
        }
    }

    private function isPublicConnectivityFailure(string $message): bool
    {
        $normalized = mb_strtolower(trim($message));
        if ($normalized === '') {
            return false;
        }

        return str_contains($normalized, 'curl error 7')
            || str_contains($normalized, 'failed to connect')
            || str_contains($normalized, 'couldn\'t connect')
            || str_contains($normalized, 'connection refused')
            || str_contains($normalized, 'timed out')
            || str_contains($normalized, 'ssl connect error');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function zoneDetails(string $token, string $zoneId): ?array
    {
        $response = $this->cloudflareClient($token)->get("zones/{$zoneId}");
        if (!$response->successful() || !(bool) $response->json('success')) {
            return null;
        }

        $result = $response->json('result');
        return is_array($result) ? $result : null;
    }

    /**
     * @return array<int, string>
     */
    private function resolvePublicNs(string $domain): array
    {
        try {
            $records = dns_get_record($domain, DNS_NS);
        } catch (\Throwable) {
            return [];
        }

        if (!is_array($records)) {
            return [];
        }

        $ns = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $target = strtolower(trim((string) ($record['target'] ?? ''), '.'));
            if ($target !== '') {
                $ns[] = $target;
            }
        }

        $ns = array_values(array_unique($ns));
        sort($ns);
        return $ns;
    }
}
