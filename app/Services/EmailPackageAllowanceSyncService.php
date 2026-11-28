<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Support\Billing\EmailPackageAllowance;

/**
 * Sends a gym's email-package allowance to the client node that hosts it.
 *
 * Email packages are assigned on the admin node, but the gym sends its mail
 * from its own node and the limit is enforced there. Only the allowance is
 * sent, not the whole gym, so billing fields the node keeps for itself are
 * left alone. A node that cannot be reached gets it from the retry queue.
 */
class EmailPackageAllowanceSyncService
{
    public const ENDPOINT = '/api/internal/tenants/email-package';

    public const STATUS_NOT_NEEDED = 'not_needed';

    public const STATUS_SENT = 'sent';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_FAILED = 'failed';

    public function __construct(
        private readonly ClusterSyncJobService $syncJobs,
    ) {}

    /**
     * The client node the allowance has to go to, or null when the gym is
     * hosted here (or this is not the admin node).
     */
    public function hostingClientNode(Gym $gym): ?ServerNode
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return null;
        }

        $gym->loadMissing('serverNode');
        $node = $gym->serverNode;

        return $node instanceof ServerNode && ! $node->is_admin_node ? $node : null;
    }

    /**
     * @return array{status: string, node?: string, message?: string}
     */
    public function pushForGym(Gym $gym): array
    {
        $node = $this->hostingClientNode($gym);
        if ($node === null) {
            return ['status' => self::STATUS_NOT_NEEDED];
        }

        $snapshot = EmailPackageAllowance::snapshotForGym($gym);
        if ($snapshot === null) {
            return [
                'status' => self::STATUS_FAILED,
                'node' => (string) $node->name,
                'message' => 'The email package assignment could not be read on this server.',
            ];
        }

        try {
            $dispatch = $this->syncJobs->dispatchToNodeOrQueue(
                node: $node,
                eventType: 'email_package_allowance',
                endpoint: self::ENDPOINT,
                payload: [
                    'gym_uuid' => (string) $gym->uuid,
                    'email_package' => $snapshot,
                ],
                direction: 'admin_to_client',
            );
        } catch (\Throwable $e) {
            return [
                'status' => self::STATUS_FAILED,
                'node' => (string) $node->name,
                'message' => mb_substr($e->getMessage(), 0, 300),
            ];
        }

        if (($dispatch['queued'] ?? false) === true) {
            return ['status' => self::STATUS_QUEUED, 'node' => (string) $node->name];
        }

        if (($dispatch['success'] ?? false) === true) {
            return ['status' => self::STATUS_SENT, 'node' => (string) $node->name];
        }

        return [
            'status' => self::STATUS_FAILED,
            'node' => (string) $node->name,
            'message' => (string) ($dispatch['message'] ?? 'unknown error'),
        ];
    }
}
