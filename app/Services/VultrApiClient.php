<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class VultrApiClient
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRegions(string $apiToken): array
    {
        $response = $this->client($apiToken)->get('/regions');
        $this->throwIfFailed($response, 'Failed to list Vultr regions.');

        $regions = $response->json('regions');
        return is_array($regions) ? array_values($regions) : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listPlans(string $apiToken): array
    {
        $response = $this->client($apiToken)->get('/plans');
        $this->throwIfFailed($response, 'Failed to list Vultr plans.');

        $plans = $response->json('plans');
        return is_array($plans) ? array_values($plans) : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listOperatingSystems(string $apiToken): array
    {
        $response = $this->client($apiToken)->get('/os');
        $this->throwIfFailed($response, 'Failed to list Vultr operating systems.');

        $osList = $response->json('os');
        return is_array($osList) ? array_values($osList) : [];
    }

    /**
     * @param array<int, string> $tags
     * @return array<string, mixed>
     */
    public function createInstance(
        string $apiToken,
        string $label,
        string $region,
        string $plan,
        string|int $osId,
        string|int|null $sshKeyId = null,
        array $tags = [],
    ): array {
        $payload = [
            'label' => $label,
            'region' => $region,
            'plan' => $plan,
            'os_id' => (int) $osId,
            'enable_ipv6' => false,
        ];

        if ($sshKeyId !== null && trim((string) $sshKeyId) !== '') {
            $payload['sshkey_id'] = [(string) $sshKeyId];
        }

        if ($tags !== []) {
            $payload['tags'] = array_values($tags);
        }

        $response = $this->client($apiToken)->post('/instances', $payload);
        $this->throwIfFailed($response, 'Failed to create Vultr instance.');

        $instance = $response->json('instance');
        if (!is_array($instance)) {
            throw new \RuntimeException('Vultr create-instance response missing instance payload.');
        }

        return $instance;
    }

    /**
     * @return array<string, mixed>
     */
    public function getInstance(string $apiToken, string $instanceId): array
    {
        $response = $this->client($apiToken)->get('/instances/' . urlencode($instanceId));
        $this->throwIfFailed($response, 'Failed to fetch Vultr instance.');

        $instance = $response->json('instance');
        if (!is_array($instance)) {
            throw new \RuntimeException('Vultr instance response missing instance payload.');
        }

        return $instance;
    }

    /**
     * Every instance on the account that carries the tag, oldest first.
     *
     * The whole account is listed and the tags compared here. The caller takes
     * a match over as its own server, so nothing rests on how the API filters.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listInstancesByTag(string $apiToken, string $tag): array
    {
        $matches = [];
        $cursor = '';

        for ($page = 0; $page < 20; $page++) {
            $query = ['per_page' => 500];
            if ($cursor !== '') {
                $query['cursor'] = $cursor;
            }

            $response = $this->client($apiToken)->get('/instances', $query);
            $this->throwIfFailed($response, 'Failed to list Vultr instances.');

            $instances = $response->json('instances');
            foreach (is_array($instances) ? $instances : [] as $instance) {
                if (is_array($instance) && in_array($tag, (array) ($instance['tags'] ?? []), true)) {
                    $matches[] = $instance;
                }
            }

            $cursor = trim((string) ($response->json('meta.links.next') ?? ''));
            if ($cursor === '') {
                break;
            }
        }

        usort($matches, static fn (array $a, array $b): int => strcmp(
            (string) ($a['date_created'] ?? ''),
            (string) ($b['date_created'] ?? '')
        ));

        return $matches;
    }

    public function deleteInstance(string $apiToken, string $instanceId): void
    {
        $response = $this->client($apiToken)->delete('/instances/' . urlencode($instanceId));
        if ($response->status() === 404) {
            return;
        }

        $this->throwIfFailed($response, 'Failed to delete Vultr instance.');
    }

    public function testAccount(string $apiToken): array
    {
        $response = $this->client($apiToken)->get('/account');
        $this->throwIfFailed($response, 'Failed to verify Vultr account.');

        $account = $response->json('account');
        return is_array($account) ? $account : [];
    }

    private function client(string $apiToken): PendingRequest
    {
        return Http::baseUrl('https://api.vultr.com/v2')
            ->withToken($apiToken)
            ->acceptJson()
            ->timeout(30)
            ->connectTimeout(10);
    }

    private function throwIfFailed(Response $response, string $prefix): void
    {
        if ($response->successful()) {
            return;
        }

        $message = trim((string) ($response->json('error') ?? $response->json('message') ?? ''));
        if ($message === '') {
            $message = trim((string) $response->body());
        }
        if ($message === '') {
            $message = 'Unknown API error.';
        }

        throw new \RuntimeException($prefix . ' HTTP ' . $response->status() . ': ' . mb_substr($message, 0, 500));
    }
}

