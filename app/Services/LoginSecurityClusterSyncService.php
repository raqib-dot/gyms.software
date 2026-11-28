<?php

namespace App\Services;

use App\Models\LoginIpBlock;
use App\Models\LoginIpWhitelist;
use App\Models\ServerNode;
use Illuminate\Support\Facades\Log;

class LoginSecurityClusterSyncService
{
    public function __construct(
        private readonly ClusterSyncJobService $syncJobs,
    ) {
    }

    /**
     * @return array{
     *   attempted:int,
     *   successful:int,
     *   failed:int,
     *   failed_nodes:array<int,string>,
     *   message:?string
     * }
     */
    public function syncIpBlockUpsert(LoginIpBlock $block, bool $terminateSessions = false, ?string $sessionRole = null): array
    {
        $payload = [
            'action' => 'block_upsert',
            'ip_address' => (string) $block->ip_address,
            'blocked_until' => $block->blocked_until?->toIso8601String(),
            'reason' => $block->reason,
            'context' => array_merge(
                is_array($block->context) ? $block->context : [],
                [
                    'synced_from' => 'admin_node',
                    'synced_at' => now()->toIso8601String(),
                    'source_ip_block_id' => $block->id,
                ],
            ),
            'terminate_sessions' => $terminateSessions,
            'session_role' => $sessionRole,
        ];

        return $this->dispatchToClientNodes($payload, 'ip block upsert');
    }

    /**
     * @return array{
     *   attempted:int,
     *   successful:int,
     *   failed:int,
     *   failed_nodes:array<int,string>,
     *   message:?string
     * }
     */
    public function syncIpBlockRemoval(string $ipAddress): array
    {
        $payload = [
            'action' => 'block_remove',
            'ip_address' => $ipAddress,
        ];

        return $this->dispatchToClientNodes($payload, 'ip block removal');
    }

    /**
     * @return array{
     *   attempted:int,
     *   successful:int,
     *   failed:int,
     *   failed_nodes:array<int,string>,
     *   message:?string
     * }
     */
    public function syncWhitelistUpsert(LoginIpWhitelist $whitelist): array
    {
        $payload = [
            'action' => 'whitelist_upsert',
            'cidr' => (string) $whitelist->cidr,
            'label' => $whitelist->label,
            'expires_at' => $whitelist->expires_at?->toIso8601String(),
            'context' => array_merge(
                is_array($whitelist->context) ? $whitelist->context : [],
                [
                    'synced_from' => 'admin_node',
                    'synced_at' => now()->toIso8601String(),
                    'source_whitelist_id' => $whitelist->id,
                ],
            ),
        ];

        return $this->dispatchToClientNodes($payload, 'whitelist upsert');
    }

    /**
     * @return array{
     *   attempted:int,
     *   successful:int,
     *   failed:int,
     *   failed_nodes:array<int,string>,
     *   message:?string
     * }
     */
    public function syncWhitelistRemoval(string $cidr): array
    {
        $payload = [
            'action' => 'whitelist_remove',
            'cidr' => $cidr,
        ];

        return $this->dispatchToClientNodes($payload, 'whitelist removal');
    }

    /**
     * Admin → every client node: a Security tab emergency action
     * (revoke_sessions, clear_remembered_logins, force_password_reset), an
     * emergency mode (lockdown, read_only) or the login lockout settings
     * (login_settings). Staff and members of gyms on those servers sign in
     * there, so an action taken only on the admin node does nothing for them.
     *
     * @param array<string,mixed> $data
     * @return array{
     *   attempted:int,
     *   successful:int,
     *   failed:int,
     *   failed_nodes:array<int,string>,
     *   message:?string
     * }
     */
    public function syncSecurityAction(string $action, array $data = []): array
    {
        $payload = array_merge($data, [
            'action' => $action,
            // Lets a node ignore a delayed retry of older settings.
            'issued_at' => now()->toIso8601String(),
        ]);

        return $this->dispatchToClientNodes(
            $payload,
            'security '.$action,
            '/api/internal/security/emergency',
            'security_emergency_'.$action,
        );
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{
     *   attempted:int,
     *   successful:int,
     *   failed:int,
     *   failed_nodes:array<int,string>,
     *   message:?string
     * }
     */
    private function dispatchToClientNodes(
        array $payload,
        string $operation,
        string $endpoint = '/api/internal/security/ip-rules/sync',
        ?string $eventType = null,
    ): array {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return [
                'attempted' => 0,
                'successful' => 0,
                'failed' => 0,
                'failed_nodes' => [],
                'message' => null,
            ];
        }

        $clientNodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->get();

        if ($clientNodes->isEmpty()) {
            return [
                'attempted' => 0,
                'successful' => 0,
                'failed' => 0,
                'failed_nodes' => [],
                'message' => null,
            ];
        }

        $failedNodes = [];
        $queuedNodes = [];
        $successful = 0;
        if ($eventType === null) {
            $eventAction = is_string($payload['action'] ?? null) ? trim((string) $payload['action']) : 'sync';
            $eventType = 'security_ip_rules_' . ($eventAction !== '' ? $eventAction : 'sync');
        }

        foreach ($clientNodes as $node) {
            $dispatch = $this->syncJobs->dispatchToNodeOrQueue(
                node: $node,
                eventType: $eventType,
                endpoint: $endpoint,
                payload: $payload,
                direction: 'admin_to_client',
                timeoutSeconds: 15,
            );

            if (($dispatch['success'] ?? false) && !(bool) ($dispatch['queued'] ?? false)) {
                $successful++;
                continue;
            }

            $nodeLabel = $this->labelNode($node);
            $failedNodes[] = $nodeLabel;

            if ((bool) ($dispatch['queued'] ?? false)) {
                $queuedNodes[] = $nodeLabel;
                Log::warning('Cluster IP security rule sync queued for retry', [
                    'operation' => $operation,
                    'node_id' => $node->id,
                    'node_uuid' => $node->uuid,
                    'node_url' => $node->url,
                    'job_id' => $dispatch['job_id'] ?? null,
                    'message' => $dispatch['message'] ?? null,
                ]);
                continue;
            }

            Log::warning('Cluster IP security rule sync failed without queue', [
                'operation' => $operation,
                'node_id' => $node->id,
                'node_uuid' => $node->uuid,
                'node_url' => $node->url,
                'message' => $dispatch['message'] ?? null,
            ]);
        }

        $failedNodes = array_values(array_unique($failedNodes));
        $queuedNodes = array_values(array_unique($queuedNodes));
        $attempted = $clientNodes->count();
        $failed = count($failedNodes);
        $message = null;

        if ($failed > 0) {
            if ($queuedNodes !== []) {
                $message = sprintf(
                    'Security rule sync partially queued (%d/%d nodes succeeded immediately). Queued nodes: %s',
                    $successful,
                    $attempted,
                    implode(', ', $queuedNodes)
                );
            } else {
                $message = sprintf(
                    'Security rule sync incomplete (%d/%d nodes succeeded). Failed nodes: %s',
                    $successful,
                    $attempted,
                    implode(', ', $failedNodes)
                );
            }
        }

        return [
            'attempted' => $attempted,
            'successful' => $successful,
            'failed' => $failed,
            'failed_nodes' => $failedNodes,
            'queued' => count($queuedNodes),
            'queued_nodes' => $queuedNodes,
            'message' => $message,
        ];
    }

    private function labelNode(ServerNode $node): string
    {
        $name = trim((string) $node->name);
        if ($name !== '') {
            return $name;
        }

        $url = trim((string) $node->url);
        if ($url !== '') {
            return $url;
        }

        return (string) ($node->uuid ?: ('node#' . $node->id));
    }
}
