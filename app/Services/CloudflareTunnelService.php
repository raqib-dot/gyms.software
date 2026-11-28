<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Setting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CloudflareTunnelService
{
    public function __construct(
        private readonly CloudflareSaasService $cloudflareSaas,
    ) {}

    /**
     * Provision or refresh the per-gym Cloudflared tunnel used for biometric engine ingress.
     *
     * @return array{success: bool, message?: string, tunnel_id?: string, hostname?: string}
     */
    public function provisionGymBiometricTunnel(Gym $gym): array
    {
        if (!$this->cloudflareSaas->isEnabled()) {
            return [
                'success' => false,
                'message' => 'Cloudflare SaaS is not enabled. Configure Cloudflare before provisioning biometric tunnels.',
            ];
        }

        $zoneId = $this->runtimeZoneId();
        if ($zoneId === '') {
            return [
                'success' => false,
                'message' => 'Cloudflare zone id is missing.',
            ];
        }

        $subdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')), '.');
        if ($subdomain === '') {
            return [
                'success' => false,
                'message' => 'Gym subdomain is required before provisioning a Cloudflared tunnel.',
            ];
        }

        $baseDomain = trim(mb_strtolower($this->cloudflareSaas->baseDomain()), '.');
        if ($baseDomain === '') {
            return [
                'success' => false,
                'message' => 'Cloudflare base domain is missing.',
            ];
        }

        $accountId = $this->resolveAccountId($zoneId);
        if ($accountId === null) {
            return [
                'success' => false,
                'message' => 'Cloudflare account id could not be resolved from the configured zone.',
            ];
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];
        $previousTunnel = is_array(data_get($settings, 'biometric.tunnel')) ? data_get($settings, 'biometric.tunnel') : [];
        $previousHostname = trim(mb_strtolower((string) data_get($previousTunnel, 'hostname', '')), '.');
        $desiredHostname = $this->buildTunnelHostname($subdomain, $baseDomain);

        // The tunnel hostname sits in the same zone as gym web addresses.
        // Writing it over a name another gym uses would take that gym's site offline.
        if ($this->hostnameBelongsToAnotherGym($desiredHostname, $gym)) {
            return [
                'success' => false,
                'message' => sprintf(
                    "%s is another gym's web address, so the tunnel cannot use it. Change this gym's subdomain or the other gym's, then create the tunnel again.",
                    $desiredHostname
                ),
            ];
        }

        $existingTunnelId = trim((string) data_get($previousTunnel, 'tunnel_id', ''));
        $existingTunnelToken = trim((string) data_get($previousTunnel, 'tunnel_token', ''));

        $tunnelId = $existingTunnelId;
        $tunnelToken = $existingTunnelToken;

        if ($tunnelId !== '') {
            $lookup = $this->tunnelClient()->get("accounts/{$accountId}/cfd_tunnel/{$tunnelId}");
            if (!($lookup->successful() && (bool) $lookup->json('success', false))) {
                $tunnelId = '';
                $tunnelToken = '';
            }
        }

        if ($tunnelId === '') {
            $created = $this->createTunnel($accountId, $gym);
            if (!($created['success'] ?? false)) {
                $createFailureMessage = (string) ($created['message'] ?? 'Cloudflare tunnel creation failed.');

                // If an explicit account id is configured but invalid for this zone/token combo,
                // retry once with the account id resolved from the configured zone.
                if ($this->isAuthenticationLikeMessage($createFailureMessage) && $this->runtimeAccountId() !== '') {
                    $zoneResolvedAccountId = $this->resolveAccountIdFromZone($zoneId);
                    if ($zoneResolvedAccountId !== null && $zoneResolvedAccountId !== $accountId) {
                        $retryCreated = $this->createTunnel($zoneResolvedAccountId, $gym);
                        if ($retryCreated['success'] ?? false) {
                            $accountId = $zoneResolvedAccountId;
                            $created = $retryCreated;
                        }
                    }
                }

                // A tunnel with this gym's name already exists at Cloudflare (left behind by an
                // earlier delete that did not reach Cloudflare). It belongs to this gym, so adopt it.
                if (!($created['success'] ?? false) && $this->isDuplicateNameMessage((string) ($created['message'] ?? ''))) {
                    $existingId = $this->findTunnelIdByName($accountId, $this->buildTunnelName($gym));
                    if ($existingId !== null) {
                        $created = [
                            'success' => true,
                            'tunnel_id' => $existingId,
                            'tunnel_token' => '',
                        ];
                    }
                }

                if (!($created['success'] ?? false)) {
                    return [
                        'success' => false,
                        'message' => (string) ($created['message'] ?? 'Cloudflare tunnel creation failed.'),
                    ];
                }
            }

            $tunnelId = (string) ($created['tunnel_id'] ?? '');
            $tunnelToken = (string) ($created['tunnel_token'] ?? '');
        }

        if ($tunnelId === '') {
            return [
                'success' => false,
                'message' => 'Cloudflare tunnel was created but no tunnel id was returned.',
            ];
        }

        if ($tunnelToken === '') {
            $tokenLookup = $this->fetchTunnelToken($accountId, $tunnelId);
            if (!($tokenLookup['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => (string) ($tokenLookup['message'] ?? 'Cloudflare tunnel token lookup failed.'),
                ];
            }

            $tunnelToken = (string) ($tokenLookup['tunnel_token'] ?? '');
        }

        if ($tunnelToken === '') {
            return [
                'success' => false,
                'message' => 'Cloudflare tunnel token is missing.',
            ];
        }

        $configResponse = $this->tunnelClient()->put("accounts/{$accountId}/cfd_tunnel/{$tunnelId}/configurations", [
            'config' => [
                'ingress' => [
                    [
                        'hostname' => $desiredHostname,
                        'service' => $this->localServiceUrl(),
                    ],
                    [
                        'service' => 'http_status:404',
                    ],
                ],
            ],
        ]);

        if (!($configResponse->successful() && (bool) $configResponse->json('success', false))) {
            return [
                'success' => false,
                'message' => $this->responseErrorMessage(
                    $configResponse,
                    'Cloudflare tunnel ingress configuration failed.',
                    true,
                    $accountId
                ),
            ];
        }

        $dnsUpsert = $this->upsertTunnelDnsRecord($zoneId, $desiredHostname, $tunnelId . '.cfargotunnel.com');
        if (!($dnsUpsert['success'] ?? false)) {
            return [
                'success' => false,
                'message' => (string) ($dnsUpsert['message'] ?? 'Cloudflare DNS route update failed.'),
            ];
        }

        if (
            $previousHostname !== ''
            && $previousHostname !== $desiredHostname
            && !$this->hostnameBelongsToAnotherGym($previousHostname, $gym)
        ) {
            $cleanup = $this->deleteDnsRecordByName($zoneId, $previousHostname);
            if (!($cleanup['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => (string) ($cleanup['message'] ?? 'Cloudflare DNS cleanup failed for old tunnel hostname.'),
                ];
            }
        }

        $biometricApiKey = trim((string) data_get($settings, 'biometric.api_key', ''));
        if ($biometricApiKey === '') {
            $biometricApiKey = Str::random(48);
            data_set($settings, 'biometric.api_key', $biometricApiKey);
        }

        data_set($settings, 'biometric.tunnel', [
            'auto_managed' => true,
            'provider' => 'cloudflare',
            'account_id' => $accountId,
            'zone_id' => $zoneId,
            'tunnel_id' => $tunnelId,
            'tunnel_name' => $this->buildTunnelName($gym),
            'tunnel_token' => $tunnelToken,
            'hostname' => $desiredHostname,
            'service_url' => $this->localServiceUrl(),
            'fingerprint_engine_api_key' => $biometricApiKey,
            'install_command' => $this->buildInstallCommand($tunnelToken),
            'docker_command' => $this->buildDockerCommand($tunnelToken),
            'updated_at' => now()->toIso8601String(),
        ]);

        $currentBiometricUrl = trim((string) data_get($settings, 'biometric.url', ''));
        $previousTunnelUrl = $previousHostname !== '' ? 'https://' . $previousHostname : '';
        $newTunnelUrl = 'https://' . $desiredHostname;
        if (
            $currentBiometricUrl === ''
            || ($previousTunnelUrl !== '' && rtrim(mb_strtolower($currentBiometricUrl), '/') === rtrim(mb_strtolower($previousTunnelUrl), '/'))
        ) {
            data_set($settings, 'biometric.url', $newTunnelUrl);
        }

        $gym->forceFill([
            'settings' => $settings,
        ])->save();

        return [
            'success' => true,
            'tunnel_id' => $tunnelId,
            'hostname' => $desiredHostname,
        ];
    }

    /**
     * Delete the per-gym Cloudflared tunnel and clear all biometric settings for that gym.
     * If Cloudflare refuses the delete, nothing is cleared so the admin can retry.
     *
     * @return array{success: bool, warning?: string, message?: string}
     */
    public function deleteGymBiometricTunnel(Gym $gym): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $biometric = is_array(data_get($settings, 'biometric')) ? data_get($settings, 'biometric') : [];
        $tunnel = is_array(data_get($biometric, 'tunnel')) ? data_get($biometric, 'tunnel') : [];

        $zoneId = trim((string) data_get($tunnel, 'zone_id', ''));
        if ($zoneId === '') {
            $zoneId = $this->runtimeZoneId();
        }

        $hostname = trim(mb_strtolower((string) data_get($tunnel, 'hostname', '')), '.');
        $tunnelId = trim((string) data_get($tunnel, 'tunnel_id', ''));
        $storedAccountId = trim((string) data_get($tunnel, 'account_id', ''));
        $warnings = [];

        // A record on a name another gym uses as its web address is that gym's site, not the tunnel's.
        if ($zoneId !== '' && $hostname !== '' && !$this->hostnameBelongsToAnotherGym($hostname, $gym)) {
            $dnsCleanup = $this->deleteDnsRecordByName($zoneId, $hostname);
            if (!($dnsCleanup['success'] ?? false)) {
                $warnings[] = (string) ($dnsCleanup['message'] ?? 'Cloudflare DNS cleanup failed for tunnel hostname.');
            }
        }

        $tunnelName = trim((string) data_get($tunnel, 'tunnel_name', ''));
        if ($tunnelName === '') {
            $tunnelName = $this->buildTunnelName($gym);
        }

        if ($tunnelId !== '' || $this->cloudflareSaas->isEnabled()) {
            $accountCandidates = [];
            foreach ([
                $storedAccountId,
                $this->runtimeAccountId(),
                $zoneId !== '' ? $this->resolveAccountIdFromZone($zoneId) : null,
            ] as $candidate) {
                $candidateValue = trim((string) ($candidate ?? ''));
                if ($candidateValue !== '' && !in_array($candidateValue, $accountCandidates, true)) {
                    $accountCandidates[] = $candidateValue;
                }
            }

            if ($accountCandidates === []) {
                if ($tunnelId !== '') {
                    $warnings[] = 'Cloudflare account id is missing; tunnel could not be deleted from Cloudflare.';
                }
            } else {
                $deleted = false;
                $failureMessage = null;

                foreach ($accountCandidates as $accountId) {
                    // No stored id (or a stale one): find the tunnel by the name this gym's tunnels get.
                    $candidateTunnelId = $tunnelId !== '' ? $tunnelId : $this->findTunnelIdByName($accountId, $tunnelName);
                    if ($candidateTunnelId === null) {
                        continue;
                    }

                    $deleteResult = $this->deleteTunnel($accountId, $candidateTunnelId);
                    if (($deleteResult['not_found'] ?? false) && $tunnelId !== '') {
                        $byName = $this->findTunnelIdByName($accountId, $tunnelName);
                        if ($byName !== null && $byName !== $tunnelId) {
                            $deleteResult = $this->deleteTunnel($accountId, $byName);
                        }
                    }

                    if ($deleteResult['success'] ?? false) {
                        $deleted = true;
                        break;
                    }

                    if ($deleteResult['not_found'] ?? false) {
                        continue;
                    }

                    $failureMessage = (string) ($deleteResult['message'] ?? 'Cloudflare tunnel delete failed.');
                }

                // Keep the settings so the admin can retry; clearing them would orphan the tunnel
                // at Cloudflare and block the next create with a duplicate-name error.
                if (!$deleted && $failureMessage !== null) {
                    return [
                        'success' => false,
                        'message' => $failureMessage,
                    ];
                }
            }
        }

        unset($settings['biometric']);
        $gym->forceFill([
            'settings' => $settings,
        ])->save();

        $warningMessage = implode(' ', array_values(array_unique(array_filter(array_map(
            static fn (mixed $message): string => trim((string) $message),
            $warnings
        )))));

        if ($warningMessage !== '') {
            return [
                'success' => true,
                'warning' => $warningMessage,
            ];
        }

        return [
            'success' => true,
        ];
    }

    /**
     * @return array{success: bool, tunnel_id?: string, tunnel_token?: string, message?: string}
     */
    private function createTunnel(string $accountId, Gym $gym): array
    {
        $response = $this->tunnelClient()->post("accounts/{$accountId}/cfd_tunnel", [
            'name' => $this->buildTunnelName($gym),
            'config_src' => 'cloudflare',
        ]);

        if (!($response->successful() && (bool) $response->json('success', false))) {
            return [
                'success' => false,
                'message' => $this->responseErrorMessage($response, 'Cloudflare tunnel creation failed.', true, $accountId),
            ];
        }

        return [
            'success' => true,
            'tunnel_id' => trim((string) $response->json('result.id', '')),
            'tunnel_token' => trim((string) $response->json('result.token', '')),
        ];
    }

    /**
     * @return array{success: bool, tunnel_token?: string, message?: string}
     */
    private function fetchTunnelToken(string $accountId, string $tunnelId): array
    {
        $response = $this->tunnelClient()->get("accounts/{$accountId}/cfd_tunnel/{$tunnelId}/token");
        if (!($response->successful() && (bool) $response->json('success', false))) {
            return [
                'success' => false,
                'message' => $this->responseErrorMessage($response, 'Cloudflare tunnel token lookup failed.', true, $accountId),
            ];
        }

        $token = trim((string) ($response->json('result') ?? ''));
        if ($token === '') {
            $token = trim((string) ($response->json('result.token') ?? ''));
        }

        return [
            'success' => true,
            'tunnel_token' => $token,
        ];
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function upsertTunnelDnsRecord(string $zoneId, string $hostname, string $content): array
    {
        $records = $this->findDnsRecordsByName($zoneId, $hostname);
        $cnameRecords = [];
        $otherRecords = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            if ($type === 'CNAME') {
                $cnameRecords[] = $record;
            } else {
                $otherRecords[] = $record;
            }
        }

        foreach ($otherRecords as $record) {
            $recordId = trim((string) ($record['id'] ?? ''));
            if ($recordId === '') {
                continue;
            }

            $delete = $this->deleteDnsRecordById($zoneId, $recordId);
            if (!($delete['success'] ?? false)) {
                return $delete;
            }
        }

        if ($cnameRecords !== []) {
            $primary = $cnameRecords[0];
            $primaryId = trim((string) ($primary['id'] ?? ''));
            if ($primaryId === '') {
                return [
                    'success' => false,
                    'message' => 'Cloudflare DNS record is missing an id.',
                ];
            }

            $currentContent = trim((string) ($primary['content'] ?? ''));
            $currentProxied = (bool) ($primary['proxied'] ?? false);
            if ($currentContent !== $content || !$currentProxied) {
                $update = $this->saasClient()->put("zones/{$zoneId}/dns_records/{$primaryId}", [
                    'type' => 'CNAME',
                    'name' => $hostname,
                    'content' => $content,
                    'proxied' => true,
                    'ttl' => 1,
                ]);

                if (!($update->successful() && (bool) $update->json('success', false))) {
                    return [
                        'success' => false,
                        'message' => $this->responseErrorMessage($update, 'Cloudflare DNS update failed for tunnel hostname.', false),
                    ];
                }
            }

            foreach (array_slice($cnameRecords, 1) as $record) {
                $recordId = trim((string) ($record['id'] ?? ''));
                if ($recordId === '') {
                    continue;
                }

                $delete = $this->deleteDnsRecordById($zoneId, $recordId);
                if (!($delete['success'] ?? false)) {
                    return $delete;
                }
            }

            return [
                'success' => true,
            ];
        }

        $create = $this->saasClient()->post("zones/{$zoneId}/dns_records", [
            'type' => 'CNAME',
            'name' => $hostname,
            'content' => $content,
            'proxied' => true,
            'ttl' => 1,
        ]);

        if (!($create->successful() && (bool) $create->json('success', false))) {
            return [
                'success' => false,
                'message' => $this->responseErrorMessage($create, 'Cloudflare DNS creation failed for tunnel hostname.', false),
            ];
        }

        return [
            'success' => true,
        ];
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function deleteDnsRecordByName(string $zoneId, string $hostname): array
    {
        $records = $this->findDnsRecordsByName($zoneId, $hostname);
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $recordId = trim((string) ($record['id'] ?? ''));
            if ($recordId === '') {
                continue;
            }

            $delete = $this->deleteDnsRecordById($zoneId, $recordId);
            if (!($delete['success'] ?? false)) {
                return $delete;
            }
        }

        return [
            'success' => true,
        ];
    }

    /**
     * @return array<int, array<string,mixed>>
     */
    private function findDnsRecordsByName(string $zoneId, string $hostname): array
    {
        $response = $this->saasClient()->get("zones/{$zoneId}/dns_records", [
            'name' => $hostname,
            'per_page' => 100,
            'page' => 1,
        ]);

        if (!($response->successful() && (bool) $response->json('success', false))) {
            return [];
        }

        $result = $response->json('result');
        if (!is_array($result)) {
            return [];
        }

        $normalizedHost = trim(mb_strtolower($hostname), '.');

        return array_values(array_filter($result, static function (mixed $record) use ($normalizedHost): bool {
            if (!is_array($record)) {
                return false;
            }

            return trim(mb_strtolower((string) ($record['name'] ?? '')), '.') === $normalizedHost;
        }));
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function deleteDnsRecordById(string $zoneId, string $recordId): array
    {
        $response = $this->saasClient()->delete("zones/{$zoneId}/dns_records/{$recordId}");
        if (!($response->successful() && (bool) $response->json('success', false))) {
            return [
                'success' => false,
                'message' => $this->responseErrorMessage($response, 'Cloudflare DNS delete failed.', false),
            ];
        }

        return [
            'success' => true,
        ];
    }

    private function resolveAccountId(string $zoneId): ?string
    {
        $configuredAccountId = $this->runtimeAccountId();
        if ($configuredAccountId !== '') {
            return $configuredAccountId;
        }

        return $this->resolveAccountIdFromZone($zoneId);
    }

    private function resolveAccountIdFromZone(string $zoneId): ?string
    {
        $response = $this->saasClient()->get("zones/{$zoneId}");
        if (!($response->successful() && (bool) $response->json('success', false))) {
            return null;
        }

        $accountId = trim((string) $response->json('result.account.id', ''));

        return $accountId !== '' ? $accountId : null;
    }

    private function buildTunnelHostname(string $subdomain, string $baseDomain): string
    {
        $normalizedSubdomain = preg_replace('/[^a-z0-9-]+/', '-', mb_strtolower($subdomain)) ?? '';
        $normalizedSubdomain = preg_replace('/-+/', '-', $normalizedSubdomain) ?? '';
        $normalizedSubdomain = trim($normalizedSubdomain, '-');
        if ($normalizedSubdomain === '') {
            $normalizedSubdomain = 'gym';
        }

        $label = 'bio-' . $normalizedSubdomain;
        $label = substr($label, 0, 63);
        $label = rtrim($label, '-');
        if ($label === '') {
            $label = 'bio-gym';
        }

        return $label . '.' . $baseDomain;
    }

    /**
     * Whether another gym's subdomain is this hostname's label under the platform domain.
     */
    private function hostnameBelongsToAnotherGym(string $hostname, Gym $gym): bool
    {
        $hostname = trim(mb_strtolower($hostname), '.');
        $suffix = '.' . trim(mb_strtolower($this->cloudflareSaas->baseDomain()), '.');
        if ($suffix === '.' || !str_ends_with($hostname, $suffix)) {
            return false;
        }

        $label = substr($hostname, 0, -strlen($suffix));
        if ($label === '') {
            return false;
        }

        return Gym::query()
            ->whereKeyNot($gym->getKey())
            ->where('subdomain', $label)
            ->exists();
    }

    private function buildTunnelName(Gym $gym): string
    {
        $seed = $gym->slug ?: $gym->name ?: (string) $gym->id;
        $slug = Str::of((string) $seed)
            ->lower()
            ->replaceMatches('/[^a-z0-9-]+/', '-')
            ->replaceMatches('/-+/', '-')
            ->trim('-')
            ->value();

        if ($slug === '') {
            $slug = 'gym';
        }

        $idPart = is_numeric($gym->id) ? (string) ((int) $gym->id) : mb_substr((string) ($gym->uuid ?? ''), 0, 8);
        $label = 'gym-' . $idPart . '-biometric-' . $slug;

        return mb_substr($label, 0, 64);
    }

    private function localServiceUrl(): string
    {
        $configured = trim((string) config('services.biometric.local_service_url', 'http://127.0.0.1:8766'));

        return $configured !== '' ? $configured : 'http://127.0.0.1:8766';
    }

    private function buildInstallCommand(string $tunnelToken): string
    {
        return 'cloudflared service install ' . $tunnelToken;
    }

    private function buildDockerCommand(string $tunnelToken): string
    {
        return 'docker run cloudflare/cloudflared:latest tunnel --no-autoupdate run --token ' . $tunnelToken;
    }

    private function saasClient(): PendingRequest
    {
        $token = $this->runtimeApiToken();
        return $this->buildClient($token);
    }

    private function tunnelClient(): PendingRequest
    {
        $token = $this->runtimeTunnelApiToken();
        return $this->buildClient($token);
    }

    private function buildClient(string $token): PendingRequest
    {
        return Http::baseUrl('https://api.cloudflare.com/client/v4/')
            ->withToken($token)
            ->acceptJson()
            ->timeout(15);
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

    private function runtimeTunnelApiToken(): string
    {
        return $this->runtimeTunnelTokenResolution()['token'];
    }

    private function runtimeAccountId(): string
    {
        $fromSetting = $this->safeSetting('cluster.cloudflare.account_id');
        if ($fromSetting !== null) {
            return trim((string) $fromSetting);
        }

        return trim((string) config('cluster.cloudflare.account_id', ''));
    }

    private function safeSetting(string $key): mixed
    {
        try {
            return Setting::get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    private function responseErrorMessage(Response $response, string $fallback, bool $isTunnelApi, ?string $accountId = null): string
    {
        $errors = $response->json('errors');
        $message = '';
        if (is_array($errors) && isset($errors[0]) && is_array($errors[0])) {
            $message = trim((string) ($errors[0]['message'] ?? ''));
        }

        if ($message === '') {
            $message = $fallback;
        }

        if ($isTunnelApi) {
            return $this->withTunnelAuthHint($message, $accountId);
        }

        return $message;
    }

    private function withTunnelAuthHint(string $message, ?string $accountId = null): string
    {
        $trimmed = trim($message);
        $lower = mb_strtolower($trimmed);

        if (!str_contains($lower, 'authentication error') && !str_contains($lower, 'permission')) {
            return $trimmed;
        }

        $tokenResolution = $this->runtimeTunnelTokenResolution();
        $tokenSourceHint = match ($tokenResolution['source']) {
            'setting_tunnel' => 'dedicated tunnel token from runtime setting `cluster.cloudflare.tunnel_api_token`',
            'config_tunnel' => 'dedicated tunnel token from `CLOUDFLARE_TUNNEL_API_TOKEN`',
            'setting_saas' => 'SaaS token fallback from runtime setting `cluster.cloudflare.api_token`',
            'config_saas' => 'SaaS token fallback from `CLOUDFLARE_SAAS_API_TOKEN`',
            default => 'no tunnel-capable token was resolved',
        };

        $accountHint = trim((string) ($accountId ?? ''));
        $accountSuffix = $accountHint !== '' ? " Target account id: {$accountHint}." : '';

        return $trimmed
            . ' The Cloudflare token used for tunnel provisioning must include account-level Tunnel permissions '
            . '(Cloudflare Tunnel write/read). You can keep your SaaS zone token and set a dedicated tunnel token '
            . 'in Admin Settings (Cloudflare SaaS Custom Hostnames) or runtime setting `cluster.cloudflare.tunnel_api_token`.'
            . ' Current token source: ' . $tokenSourceHint . '.'
            . $accountSuffix;
    }

    private function isAuthenticationLikeMessage(string $message): bool
    {
        $normalized = mb_strtolower(trim($message));
        if ($normalized === '') {
            return false;
        }

        return str_contains($normalized, 'authentication error')
            || str_contains($normalized, 'permission')
            || str_contains($normalized, 'unauthorized');
    }

    /**
     * @return array{success: bool, not_found?: bool, message?: string}
     */
    private function deleteTunnel(string $accountId, string $tunnelId): array
    {
        // Cloudflare will not delete a tunnel that still has cloudflared connected to it.
        $this->tunnelClient()->delete("accounts/{$accountId}/cfd_tunnel/{$tunnelId}/connections");

        $response = $this->tunnelClient()->delete("accounts/{$accountId}/cfd_tunnel/{$tunnelId}");
        if ($response->successful() && (bool) $response->json('success', false)) {
            return [
                'success' => true,
            ];
        }

        if ($this->isNotFoundResponse($response)) {
            return [
                'success' => false,
                'not_found' => true,
            ];
        }

        return [
            'success' => false,
            'message' => $this->responseErrorMessage($response, 'Cloudflare tunnel delete failed.', true, $accountId),
        ];
    }

    private function findTunnelIdByName(string $accountId, string $name): ?string
    {
        $response = $this->tunnelClient()->get("accounts/{$accountId}/cfd_tunnel", [
            'name' => $name,
            'is_deleted' => 'false',
        ]);

        if (!($response->successful() && (bool) $response->json('success', false))) {
            return null;
        }

        foreach ((array) $response->json('result', []) as $tunnel) {
            if (!is_array($tunnel) || ($tunnel['name'] ?? null) !== $name || !empty($tunnel['deleted_at'])) {
                continue;
            }

            $id = trim((string) ($tunnel['id'] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }

        return null;
    }

    private function isDuplicateNameMessage(string $message): bool
    {
        $message = mb_strtolower($message);

        return str_contains($message, 'already have a tunnel with this name')
            || str_contains($message, 'tunnel with this name already exists');
    }

    private function isNotFoundResponse(Response $response): bool
    {
        if ($response->status() === 404) {
            return true;
        }

        $errors = $response->json('errors');
        if (!is_array($errors)) {
            return false;
        }

        foreach ($errors as $error) {
            if (!is_array($error)) {
                continue;
            }

            $message = mb_strtolower(trim((string) ($error['message'] ?? '')));
            if ($message !== '' && str_contains($message, 'not found')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{token: string, source: string}
     */
    private function runtimeTunnelTokenResolution(): array
    {
        $fromSetting = $this->safeSetting('cluster.cloudflare.tunnel_api_token');
        if ($fromSetting !== null) {
            $candidate = trim((string) $fromSetting);
            if ($candidate !== '') {
                return ['token' => $candidate, 'source' => 'setting_tunnel'];
            }
        }

        $fromConfig = trim((string) config('cluster.cloudflare.tunnel_api_token', ''));
        if ($fromConfig !== '') {
            return ['token' => $fromConfig, 'source' => 'config_tunnel'];
        }

        $saasSetting = $this->safeSetting('cluster.cloudflare.api_token');
        if ($saasSetting !== null) {
            $candidate = trim((string) $saasSetting);
            if ($candidate !== '') {
                return ['token' => $candidate, 'source' => 'setting_saas'];
            }
        }

        $saasConfig = trim((string) config('cluster.cloudflare.api_token', ''));
        if ($saasConfig !== '') {
            return ['token' => $saasConfig, 'source' => 'config_saas'];
        }

        return ['token' => '', 'source' => 'none'];
    }
}
