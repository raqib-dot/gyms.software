<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class GitHubDeployKeyService
{
    /**
     * @return array<string, mixed>
     */
    public function ensurePushWebhook(
        string $apiToken,
        string $owner,
        string $repo,
        string $url,
        ?string $secret = null
    ): array {
        $normalizedUrl = $this->normalizeWebhookUrl($url);
        if ($normalizedUrl === '') {
            throw new \RuntimeException('GitHub webhook URL is empty.');
        }

        $response = $this->client($apiToken)->post("/repos/{$owner}/{$repo}/hooks", [
            'name' => 'web',
            'active' => true,
            'events' => ['push'],
            'config' => $this->buildWebhookConfig($normalizedUrl, $secret),
        ]);

        if ($response->successful()) {
            $payload = $response->json();
            if (!is_array($payload)) {
                throw new \RuntimeException('GitHub webhook response is not an object.');
            }

            return $payload;
        }

        if ($response->status() === 422) {
            try {
                $conflict = $this->findRepositoryWebhookByUrl($apiToken, $owner, $repo, $normalizedUrl);
            } catch (\RuntimeException $e) {
                $message = $e->getMessage();
                if (
                    str_contains($message, 'Failed to list GitHub repository webhooks.')
                    && str_contains($message, 'HTTP 403')
                    && str_contains(mb_strtolower($message), 'resource not accessible by personal access token')
                ) {
                    // Token cannot list hooks. The create 422 usually means hook already exists.
                    // Return a synthetic payload so callers can continue without hard-failing.
                    return [
                        'id' => null,
                        'url' => $normalizedUrl,
                        'events' => ['push'],
                        'active' => true,
                        'status' => 'exists_unverified',
                    ];
                }

                throw $e;
            }

            if (is_array($conflict)) {
                $hookId = $conflict['id'] ?? null;
                if (is_int($hookId) || (is_string($hookId) && trim($hookId) !== '')) {
                    return $this->updateRepositoryWebhook(
                        apiToken: $apiToken,
                        owner: $owner,
                        repo: $repo,
                        hookId: (string) $hookId,
                        url: $normalizedUrl,
                        events: ['push'],
                        active: true,
                        secret: $secret,
                    );
                }

                return $conflict;
            }
        }

        try {
            $this->throwIfFailed($response, 'Failed to create GitHub webhook.');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            if (
                str_contains($message, 'HTTP 403')
                && str_contains(mb_strtolower($message), 'resource not accessible by personal access token')
            ) {
                throw new \RuntimeException(
                    $message
                    . ' Token needs repository webhook permission. '
                    . 'For fine-grained PAT: Repository permissions -> Webhooks: Read and write.'
                );
            }

            throw $e;
        }

        // Unreachable, but keeps static analysis happy.
        return [];
    }

    public function deleteRepositoryWebhook(
        string $apiToken,
        string $owner,
        string $repo,
        int|string $hookId
    ): void {
        $response = $this->client($apiToken)->delete("/repos/{$owner}/{$repo}/hooks/{$hookId}");
        if ($response->status() === 404) {
            return;
        }

        $this->throwIfFailed($response, 'Failed to delete GitHub webhook.');
    }

    /**
     * @return array<string, mixed>
     */
    public function createDeployKey(
        string $apiToken,
        string $owner,
        string $repo,
        string $title,
        string $publicKey,
        bool $readOnly = true
    ): array {
        $response = $this->client($apiToken)->post("/repos/{$owner}/{$repo}/keys", [
            'title' => $title,
            'key' => $publicKey,
            'read_only' => $readOnly,
        ]);

        if ($response->status() === 422) {
            $existing = $this->findExistingDeployKey($apiToken, $owner, $repo, $publicKey, $title);
            if ($existing !== null) {
                return $existing;
            }
        }

        try {
            $this->throwIfFailed($response, 'Failed to create GitHub deploy key.');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            if (
                str_contains($message, 'HTTP 403')
                && str_contains(mb_strtolower($message), 'resource not accessible by personal access token')
            ) {
                throw new \RuntimeException(
                    $message
                    . ' Token needs repository admin permission. '
                    . 'For fine-grained PAT: Repository access must include this repo and '
                    . 'Repository permissions -> Administration: Read and write.'
                );
            }

            throw $e;
        }

        $payload = $response->json();
        if (!is_array($payload)) {
            throw new \RuntimeException('GitHub deploy-key response is not an object.');
        }

        return $payload;
    }

    public function deleteDeployKey(string $apiToken, string $owner, string $repo, int|string $keyId): void
    {
        $response = $this->client($apiToken)->delete("/repos/{$owner}/{$repo}/keys/{$keyId}");
        if ($response->status() === 404) {
            return;
        }

        $this->throwIfFailed($response, 'Failed to delete GitHub deploy key.');
    }

    /**
     * @return array<string, mixed>
     */
    public function testRepositoryAccess(string $apiToken, string $owner, string $repo): array
    {
        $response = $this->client($apiToken)->get("/repos/{$owner}/{$repo}");
        $this->throwIfFailed($response, 'Failed to verify GitHub repository access.');

        $payload = $response->json();
        return is_array($payload) ? $payload : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function testDeployKeyAccess(string $apiToken, string $owner, string $repo): array
    {
        return $this->listDeployKeys($apiToken, $owner, $repo, 'Failed to verify GitHub deploy-key admin access.');
    }

    private function client(string $apiToken): PendingRequest
    {
        return Http::baseUrl('https://api.github.com')
            ->withToken($apiToken)
            ->withHeaders([
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
            ])
            ->timeout(20)
            ->connectTimeout(10);
    }

    private function throwIfFailed(Response $response, string $prefix): void
    {
        if ($response->successful()) {
            return;
        }

        $validationErrors = [];
        $errors = $response->json('errors');
        if (is_array($errors)) {
            foreach ($errors as $error) {
                if (!is_array($error)) {
                    continue;
                }

                $detail = trim((string) ($error['message'] ?? $error['code'] ?? ''));
                if ($detail !== '') {
                    $validationErrors[] = $detail;
                }
            }
        }

        $message = trim((string) (
            $response->json('message')
            ?? $response->json('error')
            ?? $response->body()
        ));

        if ($validationErrors !== []) {
            $message .= ' (' . implode('; ', array_slice($validationErrors, 0, 3)) . ')';
        }

        if ($message === '') {
            $message = 'Unknown API error.';
        }

        throw new \RuntimeException($prefix . ' HTTP ' . $response->status() . ': ' . mb_substr($message, 0, 500));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listDeployKeys(string $apiToken, string $owner, string $repo, string $errorPrefix): array
    {
        $response = $this->client($apiToken)->get("/repos/{$owner}/{$repo}/keys");
        $this->throwIfFailed($response, $errorPrefix);

        $payload = $response->json();
        if (!is_array($payload) || !array_is_list($payload)) {
            return [];
        }

        return array_values(array_filter($payload, 'is_array'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listRepositoryWebhooks(string $apiToken, string $owner, string $repo): array
    {
        $response = $this->client($apiToken)->get("/repos/{$owner}/{$repo}/hooks");
        $this->throwIfFailed($response, 'Failed to list GitHub repository webhooks.');

        $payload = $response->json();
        if (!is_array($payload) || !array_is_list($payload)) {
            return [];
        }

        return array_values(array_filter($payload, 'is_array'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findRepositoryWebhookByUrl(
        string $apiToken,
        string $owner,
        string $repo,
        string $url
    ): ?array {
        $normalizedNeedle = $this->normalizeWebhookUrl($url);
        if ($normalizedNeedle === '') {
            return null;
        }

        foreach ($this->listRepositoryWebhooks($apiToken, $owner, $repo) as $hook) {
            $config = is_array($hook['config'] ?? null) ? $hook['config'] : [];
            $candidate = $this->normalizeWebhookUrl((string) ($config['url'] ?? ''));
            if ($candidate === '' || $candidate !== $normalizedNeedle) {
                continue;
            }

            return $hook;
        }

        return null;
    }

    /**
     * @param array<int, string> $events
     * @return array<string, mixed>
     */
    private function updateRepositoryWebhook(
        string $apiToken,
        string $owner,
        string $repo,
        int|string $hookId,
        string $url,
        array $events,
        bool $active,
        ?string $secret = null
    ): array {
        $response = $this->client($apiToken)->patch("/repos/{$owner}/{$repo}/hooks/{$hookId}", [
            'active' => $active,
            'events' => $events,
            'config' => $this->buildWebhookConfig($url, $secret),
        ]);

        $this->throwIfFailed($response, 'Failed to update GitHub webhook.');
        $payload = $response->json();

        if (!is_array($payload)) {
            throw new \RuntimeException('GitHub webhook update response is not an object.');
        }

        return $payload;
    }

    /**
     * @return array<string, string>
     */
    private function buildWebhookConfig(string $url, ?string $secret): array
    {
        $config = [
            'url' => $url,
            'content_type' => 'json',
            'insecure_ssl' => '0',
        ];

        if (is_string($secret) && trim($secret) !== '') {
            $config['secret'] = trim($secret);
        }

        return $config;
    }

    private function normalizeWebhookUrl(string $url): string
    {
        $candidate = trim($url);
        if ($candidate === '') {
            return '';
        }

        return rtrim($candidate, '/');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findExistingDeployKey(
        string $apiToken,
        string $owner,
        string $repo,
        string $publicKey,
        string $title
    ): ?array {
        $targetKey = $this->normalizePublicKey($publicKey);
        $targetTitle = trim($title);
        $keys = $this->listDeployKeys($apiToken, $owner, $repo, 'Failed to inspect existing GitHub deploy keys.');

        foreach ($keys as $existing) {
            $existingKey = $this->normalizePublicKey((string) ($existing['key'] ?? ''));
            if ($targetKey !== '' && $existingKey !== '' && $targetKey === $existingKey) {
                return $existing;
            }
        }

        if ($targetTitle !== '') {
            foreach ($keys as $existing) {
                $existingTitle = trim((string) ($existing['title'] ?? ''));
                if ($existingTitle === $targetTitle) {
                    return $existing;
                }
            }
        }

        return null;
    }

    private function normalizePublicKey(string $key): string
    {
        $trimmed = trim($key);
        if ($trimmed === '') {
            return '';
        }

        $parts = preg_split('/\s+/', $trimmed) ?: [];
        if (count($parts) < 2) {
            return $trimmed;
        }

        // Ignore comment segment; compare algorithm + key material.
        return $parts[0] . ' ' . $parts[1];
    }
}
