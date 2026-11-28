<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ServerNode;

class AdminGymOwnerClusterService
{
    public function __construct(
        private readonly ServerConnector $serverConnector,
        private readonly ClusterSyncJobService $syncJobs,
    ) {
    }

    /**
     * @return array{success: bool, message?: string, owner?: array<string,mixed>}
     */
    public function fetchOwnerProfile(
        Gym $gym,
        ?string $ownerUuid = null,
        ?string $ownerEmail = null,
    ): array {
        $node = $this->resolveRemoteHostingNode($gym);
        if (!$node) {
            return [
                'success' => false,
                'message' => 'Gym is not hosted on a remote client node.',
            ];
        }

        $payload = [
            'gym_uuid' => (string) $gym->uuid,
        ];

        if (is_string($ownerUuid) && trim($ownerUuid) !== '') {
            $payload['owner_uuid'] = trim($ownerUuid);
        }

        if (is_string($ownerEmail) && trim($ownerEmail) !== '') {
            $payload['owner_email'] = mb_strtolower(trim($ownerEmail));
        }

        try {
            $response = $this->serverConnector->postToNode($node, '/api/internal/admin/gym-owner/profile', $payload);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Could not reach hosting node: ' . mb_substr($e->getMessage(), 0, 220),
            ];
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            return [
                'success' => false,
                'message' => (string) ($response->json('message') ?? 'Remote owner profile lookup failed.'),
            ];
        }

        $owner = $response->json('owner');
        if (!is_array($owner)) {
            return [
                'success' => false,
                'message' => 'Remote owner profile response was invalid.',
            ];
        }

        return [
            'success' => true,
            'owner' => $owner,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{success: bool, queued?: bool, queued_job_id?: int, idempotency_key?: string, message?: string, owner?: array<string,mixed>, deleted?: bool}
     */
    public function performAction(Gym $gym, string $action, array $payload = []): array
    {
        $node = $this->resolveRemoteHostingNode($gym);
        if (!$node) {
            return [
                'success' => false,
                'message' => 'Gym is not hosted on a remote client node.',
            ];
        }

        $requestPayload = array_merge($payload, [
            'gym_uuid' => (string) $gym->uuid,
            'action' => $action,
        ]);

        if (!is_string($requestPayload['idempotency_key'] ?? null) || trim((string) $requestPayload['idempotency_key']) === '') {
            $requestPayload['idempotency_key'] = (string) \Illuminate\Support\Str::uuid();
        }

        $hasPlainPassword = is_string($requestPayload['password'] ?? null)
            && trim((string) $requestPayload['password']) !== '';

        // Never queue plaintext password changes.
        if ($hasPlainPassword) {
            $auditPayload = $requestPayload;
            if (array_key_exists('password', $auditPayload)) {
                $auditPayload['password'] = '[REDACTED]';
            }

            try {
                $dispatch = $this->syncJobs->dispatchToNodeOrQueue(
                    node: $node,
                    eventType: 'gym_owner_action_' . $action,
                    endpoint: '/api/internal/admin/gym-owner/action',
                    payload: $requestPayload,
                    direction: 'admin_to_client',
                    timeoutSeconds: 30,
                    queueOnFailure: false,
                    auditPayload: $auditPayload,
                );
            } catch (\Throwable $e) {
                return [
                    'success' => false,
                    'message' => 'Could not reach hosting node for password update. Retry when node is reachable.',
                ];
            }

            if (!($dispatch['success'] ?? false)) {
                $responsePayload = is_array($dispatch['response_json'] ?? null)
                    ? $dispatch['response_json']
                    : [];

                $message = (string) ($responsePayload['message'] ?? ($dispatch['message'] ?? 'Remote owner action failed.'));
                if (str_starts_with($message, 'Connection error:')) {
                    $message = 'Could not reach hosting node for password update. Retry when node is reachable.';
                }

                return [
                    'success' => false,
                    'message' => $message,
                ];
            }

            $responsePayload = is_array($dispatch['response_json'] ?? null)
                ? $dispatch['response_json']
                : [];

            $result = [
                'success' => true,
                'queued' => false,
                'idempotency_key' => is_string($dispatch['idempotency_key'] ?? null)
                    ? $dispatch['idempotency_key']
                    : (string) $requestPayload['idempotency_key'],
            ];

            $owner = $responsePayload['owner'] ?? null;
            if (is_array($owner)) {
                $result['owner'] = $owner;
            }

            if (($responsePayload['deleted'] ?? null) !== null) {
                $result['deleted'] = (bool) $responsePayload['deleted'];
            }

            return $result;
        }

        try {
            $dispatch = $this->syncJobs->dispatchToNodeOrQueue(
                node: $node,
                eventType: 'gym_owner_action_' . $action,
                endpoint: '/api/internal/admin/gym-owner/action',
                payload: $requestPayload,
                direction: 'admin_to_client',
                timeoutSeconds: 30,
            );
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Could not queue remote owner action: ' . mb_substr($e->getMessage(), 0, 220),
            ];
        }

        if (($dispatch['queued'] ?? false) === true) {
            return [
                'success' => true,
                'queued' => true,
                'queued_job_id' => is_numeric($dispatch['job_id'] ?? null) ? (int) $dispatch['job_id'] : null,
                'idempotency_key' => is_string($dispatch['idempotency_key'] ?? null) ? $dispatch['idempotency_key'] : null,
                'message' => 'Hosting node is unavailable; action queued and will retry automatically.',
            ];
        }

        $responsePayload = is_array($dispatch['response_json'] ?? null)
            ? $dispatch['response_json']
            : [];

        if (!(bool) ($responsePayload['success'] ?? false)) {
            return [
                'success' => false,
                'message' => (string) ($responsePayload['message'] ?? 'Remote owner action failed.'),
            ];
        }

        $result = [
            'success' => true,
            'queued' => false,
            'idempotency_key' => is_string($dispatch['idempotency_key'] ?? null) ? $dispatch['idempotency_key'] : null,
        ];

        $owner = $responsePayload['owner'] ?? null;
        if (is_array($owner)) {
            $result['owner'] = $owner;
        }

        if (($responsePayload['deleted'] ?? null) !== null) {
            $result['deleted'] = (bool) $responsePayload['deleted'];
        }

        return $result;
    }

    public function isRemoteHostedGym(Gym $gym): bool
    {
        return $this->resolveRemoteHostingNode($gym) !== null;
    }

    private function resolveRemoteHostingNode(Gym $gym): ?ServerNode
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return null;
        }

        $gym->loadMissing('serverNode');
        $node = $gym->serverNode;

        if (!$node || $node->is_admin_node) {
            return null;
        }

        return $node;
    }
}
