<?php

namespace App\Services;

use App\Models\ServerNodeLaunch;
use App\Models\User;

/**
 * Everything the React Node Launch page (/admin/servers/launches/{launch})
 * needs for its first paint. The live part of the page (`status`) is the same
 * shape the polling endpoint returns, so the client swaps it in wholesale.
 */
class NodeLaunchShowPayload
{
    public function __construct(private readonly ServerNodeLaunchService $launchService)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(ServerNodeLaunch $launch): array
    {
        $launch->loadMissing(['serverNode', 'requestedBy', 'gym']);

        $request = is_array($launch->request_payload) ? $launch->request_payload : [];
        $isAuto = $launch->gym_id !== null || ($request['source'] ?? null) === 'gym_auto_launch';

        return [
            'generatedAt' => now()->toIso8601String(),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'meta' => [
                'title' => 'Node Launch',
                'subtitle' => 'Track provisioning progress and external resource IDs.',
            ],
            'launch' => [
                'id' => (int) $launch->id,
                'uuid' => (string) $launch->uuid,
                'source' => $isAuto ? 'auto' : 'manual',
                'createdAt' => $launch->created_at?->toIso8601String(),
                'node' => [
                    'name' => $this->trimOrNull($request['name'] ?? null),
                    'subdomain' => $this->trimOrNull($request['node_subdomain'] ?? null),
                    'region' => $this->trimOrNull($request['region'] ?? null),
                    'vultrRegion' => $this->trimOrNull($request['vultr_region'] ?? null),
                    'vultrPlan' => $this->trimOrNull($request['vultr_plan'] ?? null),
                    'vultrOsId' => $this->trimOrNull($request['vultr_os_id'] ?? null),
                    'repo' => $this->repoLabel($request),
                ],
                'hardwareRequired' => (bool) ($request['hardware_required'] ?? false)
                    || $this->trimOrNull($request['hardware_requirements'] ?? null) !== null,
                'hardwareRequirements' => $this->trimOrNull($request['hardware_requirements'] ?? null),
            ],
            'gym' => $launch->gym !== null ? [
                'id' => (int) $launch->gym->id,
                'name' => (string) $launch->gym->name,
                'url' => route('admin.gyms.show', $launch->gym),
            ] : null,
            'requestedBy' => $this->userSummary($launch->requestedBy),
            'status' => $this->launchService->sanitizedStatusPayload($launch),
            'stepLabels' => ServerNodeLaunchService::STEP_LABELS,
            'urls' => [
                'self' => route('admin.servers.launches.show', $launch),
                'status' => route('admin.servers.launches.status', $launch),
                'retry' => route('admin.servers.launches.retry', $launch),
                'cleanup' => route('admin.servers.launches.cleanup', $launch),
                'servers' => route('admin.servers.index'),
                'launches' => route('admin.servers.launches.index'),
            ],
            'polling' => [
                'activeMs' => 2000,
                'retryMs' => 15000,
            ],
            'queueCommand' => 'php artisan queue:work --queue=launches,default --tries=5',
            'csrf' => csrf_token(),
        ];
    }

    /**
     * @param array<string, mixed> $request
     */
    private function repoLabel(array $request): ?string
    {
        $owner = $this->trimOrNull($request['repo_owner'] ?? null);
        $name = $this->trimOrNull($request['repo_name'] ?? null);
        $branch = $this->trimOrNull($request['repo_branch'] ?? null);
        if ($owner === null && $name === null) {
            return null;
        }

        $label = trim(($owner ?? '').'/'.($name ?? ''), '/');

        return $branch !== null ? $label.'@'.$branch : $label;
    }

    /**
     * @return array{id: int, name: string, email: string}|null
     */
    private function userSummary(?User $user): ?array
    {
        if (!$user) {
            return null;
        }

        return [
            'id' => (int) $user->id,
            'name' => (string) ($user->name ?: $user->email),
            'email' => (string) $user->email,
        ];
    }

    private function trimOrNull(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
