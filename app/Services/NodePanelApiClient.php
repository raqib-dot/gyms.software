<?php

namespace App\Services;

use App\Exceptions\NodePanelOperationFailedException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Client for the NodePanel public API v1.
 *
 * All provisioning mutations return an Operation (202) that must be polled to
 * a terminal state via waitForOperation(). Create-style POSTs require a
 * deterministic Idempotency-Key so queue-level job retries replay the original
 * result instead of provisioning duplicates.
 */
class NodePanelApiClient
{
    public const OPERATION_TERMINAL_STATUSES = ['succeeded', 'failed', 'cancelled'];

    /**
     * @return array<string, mixed>
     */
    public function testConnection(string $baseUrl, string $apiToken): array
    {
        $response = $this->client($baseUrl, $apiToken)->get('/me');
        $this->throwIfFailed($response, 'Failed to verify NodePanel API credential.');

        return $this->data($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function createServer(
        string $baseUrl,
        string $apiToken,
        string $name,
        string $publicIp,
        string $idempotencyKey,
    ): array {
        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)->post('/servers', [
            'name' => $name,
            'publicIp' => $publicIp,
            'provider' => 'vultr',
        ]);
        $this->throwIfFailed($response, 'Failed to create NodePanel server.');

        return $this->data($response);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listServers(string $baseUrl, string $apiToken): array
    {
        return $this->paginate($baseUrl, $apiToken, '/servers', 'Failed to list NodePanel servers.');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findServerByPublicIp(string $baseUrl, string $apiToken, string $publicIp): ?array
    {
        $needle = trim($publicIp);
        if ($needle === '') {
            return null;
        }

        foreach ($this->listServers($baseUrl, $apiToken) as $server) {
            if (trim((string) ($server['publicIp'] ?? '')) === $needle) {
                return $server;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getServer(string $baseUrl, string $apiToken, string $serverId): array
    {
        $response = $this->client($baseUrl, $apiToken)->get('/servers/' . rawurlencode($serverId));
        $this->throwIfFailed($response, 'Failed to fetch NodePanel server.');

        return $this->data($response);
    }

    /**
     * Mint a fresh installer run. The install command is returned exactly once
     * and is never repeated in later reads; re-call to mint a new one.
     *
     * @return array{run: array<string, mixed>, command: string, installUrl: string}
     */
    public function createInstallerRun(string $baseUrl, string $apiToken, string $serverId): array
    {
        $response = $this->client($baseUrl, $apiToken)->post('/servers/' . rawurlencode($serverId) . '/installer-runs');
        $this->throwIfFailed($response, 'Failed to create NodePanel installer run.');

        $data = $this->data($response);
        $command = trim((string) ($data['command'] ?? ''));
        if ($command === '') {
            throw new \RuntimeException('NodePanel installer run did not include an install command.');
        }

        return [
            'run' => is_array($data['run'] ?? null) ? $data['run'] : [],
            'command' => $command,
            'installUrl' => trim((string) ($data['installUrl'] ?? '')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getInstallerRun(string $baseUrl, string $apiToken, string $serverId, string $runId): array
    {
        $response = $this->client($baseUrl, $apiToken)
            ->get('/servers/' . rawurlencode($serverId) . '/installer-runs/' . rawurlencode($runId));
        $this->throwIfFailed($response, 'Failed to fetch NodePanel installer run.');

        return $this->data($response);
    }

    /**
     * @return array<string, mixed> the resulting Operation
     */
    public function createDatabase(
        string $baseUrl,
        string $apiToken,
        string $serverId,
        string $databaseName,
        string $engine,
        string $idempotencyKey,
        ?string $siteId = null,
    ): array {
        $payload = [
            'name' => $databaseName,
            'serverId' => $serverId,
            'engine' => $engine,
        ];
        if (is_string($siteId) && trim($siteId) !== '') {
            $payload['siteId'] = $siteId;
        }

        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)->post('/databases', $payload);
        $this->throwIfFailed($response, 'Failed to create NodePanel database.');

        return $this->data($response);
    }

    /**
     * Grants are implicit: the user is created against this database with full
     * CRUD/DDL privileges applied by the agent.
     *
     * @return array<string, mixed> the resulting Operation
     */
    public function createDatabaseUser(
        string $baseUrl,
        string $apiToken,
        string $databaseId,
        string $username,
        string $password,
        string $idempotencyKey,
        string $host = 'localhost',
    ): array {
        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)
            ->post('/databases/' . rawurlencode($databaseId) . '/users', [
                'username' => $username,
                'password' => $password,
                'host' => $host,
            ]);
        $this->throwIfFailed($response, 'Failed to create NodePanel database user.');

        return $this->data($response);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> the resulting Operation
     */
    public function createSite(string $baseUrl, string $apiToken, array $payload, string $idempotencyKey): array
    {
        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)->post('/sites', $payload);
        $this->throwIfFailed($response, 'Failed to create NodePanel site.');

        return $this->data($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSite(string $baseUrl, string $apiToken, string $siteId): array
    {
        $response = $this->client($baseUrl, $apiToken)->get('/sites/' . rawurlencode($siteId));
        $this->throwIfFailed($response, 'Failed to fetch NodePanel site.');

        return $this->data($response);
    }

    /**
     * One site's domains, or with no site every domain in the team. Each row
     * names the site it is attached to (siteId).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listDomains(string $baseUrl, string $apiToken, ?string $siteId = null): array
    {
        return $this->paginate(
            $baseUrl,
            $apiToken,
            $siteId === null ? '/domains' : '/domains?siteId=' . rawurlencode($siteId),
            'Failed to list NodePanel domains.'
        );
    }

    /**
     * @return array<string, mixed> the resulting Operation
     */
    public function attachDomain(
        string $baseUrl,
        string $apiToken,
        string $siteId,
        string $domain,
        string $idempotencyKey,
        string $type = 'addon',
    ): array {
        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)
            ->post('/sites/' . rawurlencode($siteId) . '/domains', [
                'domain' => $domain,
                'type' => $type,
            ]);
        $this->throwIfFailed($response, "Failed to attach NodePanel domain '{$domain}'.");

        return $this->data($response);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listSslCertificates(string $baseUrl, string $apiToken, string $siteId): array
    {
        return $this->paginate(
            $baseUrl,
            $apiToken,
            '/ssl-certificates?siteId=' . rawurlencode($siteId),
            'Failed to list NodePanel SSL certificates.'
        );
    }

    /**
     * Issue a Let's Encrypt certificate. Omit $domainId for a site-level cert.
     *
     * @return array<string, mixed> the resulting Operation
     */
    public function createSslCertificate(
        string $baseUrl,
        string $apiToken,
        string $siteId,
        string $idempotencyKey,
        ?string $domainId = null,
    ): array {
        $payload = [];
        if (is_string($domainId) && trim($domainId) !== '') {
            $payload['domainId'] = $domainId;
        }

        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)
            ->post('/sites/' . rawurlencode($siteId) . '/ssl-certificates', (object) $payload);
        $this->throwIfFailed($response, 'Failed to request NodePanel SSL certificate.');

        return $this->data($response);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> the git binding, including deployKeyPublic and webhook details
     */
    public function createGitBinding(string $baseUrl, string $apiToken, string $siteId, array $payload, string $idempotencyKey): array
    {
        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)
            ->post('/sites/' . rawurlencode($siteId) . '/git-binding', $payload);

        // 409 conflict: binding already exists (e.g. from a prior attempt) — read it back.
        if ($response->status() === 409) {
            return $this->getGitBinding($baseUrl, $apiToken, $siteId);
        }

        $this->throwIfFailed($response, 'Failed to create NodePanel git binding.');

        return $this->data($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function getGitBinding(string $baseUrl, string $apiToken, string $siteId): array
    {
        $response = $this->client($baseUrl, $apiToken)->get('/sites/' . rawurlencode($siteId) . '/git-binding');
        $this->throwIfFailed($response, 'Failed to fetch NodePanel git binding.');

        return $this->data($response);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updateGitBinding(string $baseUrl, string $apiToken, string $siteId, array $payload): array
    {
        $response = $this->client($baseUrl, $apiToken)->patch('/sites/' . rawurlencode($siteId) . '/git-binding', $payload);
        $this->throwIfFailed($response, 'Failed to update NodePanel git binding.');

        return $this->data($response);
    }

    /**
     * @return array<string, mixed> the resulting Deployment
     */
    public function triggerDeployment(string $baseUrl, string $apiToken, string $siteId, string $idempotencyKey): array
    {
        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)
            ->post('/sites/' . rawurlencode($siteId) . '/git-binding/actions/deploy');
        $this->throwIfFailed($response, 'Failed to trigger NodePanel deployment.');

        return $this->data($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDeployment(string $baseUrl, string $apiToken, string $deploymentId): array
    {
        $response = $this->client($baseUrl, $apiToken)->get('/deployments/' . rawurlencode($deploymentId));
        $this->throwIfFailed($response, 'Failed to fetch NodePanel deployment.');

        return $this->data($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOperation(string $baseUrl, string $apiToken, string $operationId): array
    {
        $response = $this->client($baseUrl, $apiToken)->get('/operations/' . rawurlencode($operationId));
        $this->throwIfFailed($response, 'Failed to fetch NodePanel operation.');

        return $this->data($response);
    }

    /**
     * Poll an operation until it reaches a terminal state. Throws when the
     * operation fails or is cancelled; returns the terminal operation payload.
     *
     * @throws NodePanelOperationFailedException when the operation ended as failed or cancelled
     * @param array<string, mixed> $operation a fresh Operation payload from a 202 response
     * @return array<string, mixed>
     */
    public function waitForOperation(
        string $baseUrl,
        string $apiToken,
        array $operation,
        int $timeoutSeconds = 600,
        int $pollIntervalSeconds = 5,
    ): array {
        $operationId = trim((string) ($operation['id'] ?? ''));
        if ($operationId === '') {
            throw new \RuntimeException('NodePanel operation payload is missing an operation id.');
        }

        $deadline = time() + max(1, $timeoutSeconds);
        $current = $operation;

        while (true) {
            $status = strtolower(trim((string) ($current['status'] ?? '')));
            if (in_array($status, self::OPERATION_TERMINAL_STATUSES, true)) {
                break;
            }

            if (time() >= $deadline) {
                throw new \RuntimeException(sprintf(
                    "Timed out waiting for NodePanel operation '%s' (%s) to complete (last status: %s).",
                    $operationId,
                    (string) ($current['type'] ?? 'unknown'),
                    $status !== '' ? $status : 'unknown'
                ));
            }

            sleep(max(1, $pollIntervalSeconds));
            $current = $this->getOperation($baseUrl, $apiToken, $operationId);
        }

        $status = strtolower(trim((string) ($current['status'] ?? '')));
        if ($status !== 'succeeded') {
            $error = is_array($current['error'] ?? null) ? $current['error'] : [];
            throw new NodePanelOperationFailedException(sprintf(
                "NodePanel operation '%s' (%s) ended as %s: %s",
                $operationId,
                (string) ($current['type'] ?? 'unknown'),
                $status,
                trim((string) ($error['message'] ?? 'No error details were returned.'))
            ));
        }

        return $current;
    }

    /**
     * @param array<string, mixed> $operation
     */
    public function operationResourceId(array $operation, string $expectedType): string
    {
        $resource = is_array($operation['resource'] ?? null) ? $operation['resource'] : [];
        $type = trim((string) ($resource['type'] ?? ''));
        $id = trim((string) ($resource['id'] ?? ''));

        if ($id === '' || ($expectedType !== '' && $type !== $expectedType)) {
            throw new \RuntimeException(sprintf(
                "NodePanel operation did not reference a %s resource (got type '%s', id '%s').",
                $expectedType,
                $type,
                $id
            ));
        }

        return $id;
    }

    /**
     * @return array{siteId: string, name: string, dependencies: array<string, mixed>, confirmationToken: string}
     */
    public function createSiteDeletionPlan(string $baseUrl, string $apiToken, string $siteId): array
    {
        $response = $this->client($baseUrl, $apiToken)->post('/sites/' . rawurlencode($siteId) . '/deletion-plans');
        $this->throwIfFailed($response, 'Failed to create NodePanel site deletion plan.');

        $data = $this->data($response);

        return [
            'siteId' => trim((string) ($data['siteId'] ?? $siteId)),
            'name' => trim((string) ($data['name'] ?? '')),
            'dependencies' => is_array($data['dependencies'] ?? null) ? $data['dependencies'] : [],
            'confirmationToken' => trim((string) ($data['confirmationToken'] ?? '')),
        ];
    }

    /**
     * @return array<string, mixed>|null the Operation for agent teardown, or null on immediate 204 removal
     */
    public function deleteSite(
        string $baseUrl,
        string $apiToken,
        string $siteId,
        string $confirmationToken,
        string $idempotencyKey,
    ): ?array {
        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)
            ->post('/sites/' . rawurlencode($siteId) . '/actions/delete', [
                'confirmationToken' => $confirmationToken,
            ]);

        if ($response->status() === 404 || $response->status() === 204) {
            return null;
        }

        $this->throwIfFailed($response, 'Failed to delete NodePanel site.');

        $data = $this->data($response);
        return $data !== [] ? $data : null;
    }

    /**
     * @return array{serverId: string, modes: array<int, string>, dependencies: array<string, mixed>, confirmationToken: string}
     */
    public function createServerDecommissionPlan(string $baseUrl, string $apiToken, string $serverId): array
    {
        $response = $this->client($baseUrl, $apiToken)->post('/servers/' . rawurlencode($serverId) . '/decommission-plans');
        $this->throwIfFailed($response, 'Failed to create NodePanel server decommission plan.');

        $data = $this->data($response);

        return [
            'serverId' => trim((string) ($data['serverId'] ?? $serverId)),
            'modes' => array_values(array_filter(array_map(
                static fn ($mode): string => trim((string) $mode),
                is_array($data['modes'] ?? null) ? $data['modes'] : []
            ))),
            'dependencies' => is_array($data['dependencies'] ?? null) ? $data['dependencies'] : [],
            'confirmationToken' => trim((string) ($data['confirmationToken'] ?? '')),
        ];
    }

    /**
     * @return array<string, mixed>|null the Operation for agent uninstall, or null on immediate 204 removal
     */
    public function decommissionServer(
        string $baseUrl,
        string $apiToken,
        string $serverId,
        string $mode,
        string $confirmationToken,
        string $idempotencyKey,
    ): ?array {
        $response = $this->client($baseUrl, $apiToken, $idempotencyKey)
            ->post('/servers/' . rawurlencode($serverId) . '/actions/decommission', [
                'mode' => $mode,
                'confirmationToken' => $confirmationToken,
            ]);

        if ($response->status() === 404 || $response->status() === 204) {
            return null;
        }

        $this->throwIfFailed($response, 'Failed to decommission NodePanel server.');

        $data = $this->data($response);
        return $data !== [] ? $data : null;
    }

    public function normalizeBaseUrl(string $baseUrl): string
    {
        $resolved = rtrim(trim($baseUrl), '/');
        if ($resolved === '') {
            throw new \RuntimeException('NodePanel base URL is not configured.');
        }

        if (!str_starts_with($resolved, 'https://') && !str_starts_with($resolved, 'http://')) {
            $resolved = 'https://' . $resolved;
        }

        return $resolved;
    }

    private function client(string $baseUrl, string $apiToken, ?string $idempotencyKey = null): PendingRequest
    {
        $request = Http::baseUrl($this->normalizeBaseUrl($baseUrl) . '/v1')
            ->withToken($apiToken)
            ->acceptJson()
            ->timeout(45)
            ->connectTimeout(10);

        if (is_string($idempotencyKey) && trim($idempotencyKey) !== '') {
            $request = $request->withHeaders(['Idempotency-Key' => $this->normalizeIdempotencyKey($idempotencyKey)]);
        }

        return $request;
    }

    /**
     * NodePanel accepts 16-128 chars of [A-Za-z0-9_.-].
     */
    private function normalizeIdempotencyKey(string $key): string
    {
        $sanitized = preg_replace('/[^A-Za-z0-9_.\-]/', '-', trim($key)) ?? '';
        if (mb_strlen($sanitized) < 16) {
            $sanitized = str_pad($sanitized, 16, '0');
        }

        return mb_substr($sanitized, 0, 128);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(Response $response): array
    {
        $data = $response->json('data');

        return is_array($data) ? $data : [];
    }

    /**
     * Walk pageToken pagination and return the concatenated data rows.
     *
     * @return array<int, array<string, mixed>>
     */
    private function paginate(string $baseUrl, string $apiToken, string $path, string $errorPrefix): array
    {
        $rows = [];
        $pageToken = null;
        $separator = str_contains($path, '?') ? '&' : '?';

        for ($page = 0; $page < 50; $page++) {
            $url = $path . $separator . 'pageSize=100'
                . ($pageToken !== null ? '&pageToken=' . rawurlencode($pageToken) : '');

            $response = $this->client($baseUrl, $apiToken)->get($url);
            $this->throwIfFailed($response, $errorPrefix);

            $data = $response->json('data');
            if (is_array($data) && array_is_list($data)) {
                foreach ($data as $row) {
                    if (is_array($row)) {
                        $rows[] = $row;
                    }
                }
            }

            $next = $response->json('meta.nextPageToken');
            if (!is_string($next) || trim($next) === '') {
                break;
            }

            $pageToken = $next;
        }

        return $rows;
    }

    private function throwIfFailed(Response $response, string $prefix): void
    {
        if ($response->successful()) {
            return;
        }

        throw new \RuntimeException($prefix . ' ' . $this->describeProblem($response));
    }

    /**
     * NodePanel errors are RFC 9457 problem+json documents.
     */
    private function describeProblem(Response $response): string
    {
        $code = trim((string) ($response->json('code') ?? ''));
        $detail = trim((string) ($response->json('detail') ?? ''));
        $title = trim((string) ($response->json('title') ?? ''));
        $requestId = trim((string) ($response->json('requestId') ?? ''));

        $message = $detail !== '' ? $detail : $title;
        if ($message === '') {
            $message = trim((string) $response->body());
        }
        if ($message === '') {
            $message = 'Unknown API error.';
        }

        return sprintf(
            'HTTP %d%s: %s%s',
            $response->status(),
            $code !== '' ? ' [' . $code . ']' : '',
            mb_substr($message, 0, 500),
            $requestId !== '' ? ' (requestId: ' . $requestId . ')' : ''
        );
    }
}
