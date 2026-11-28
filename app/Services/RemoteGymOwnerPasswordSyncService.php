<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;

class RemoteGymOwnerPasswordSyncService
{
    /**
     * @return array{success: bool, skipped?: bool, message?: string}
     */
    public function syncFromAdminNode(User $user, string $plainPassword): array
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return [
                'success' => true,
                'skipped' => true,
            ];
        }

        if ((string) $user->role !== 'gym_owner' || !is_numeric($user->gym_id)) {
            return [
                'success' => true,
                'skipped' => true,
            ];
        }

        $gym = Gym::query()
            ->with('serverNode')
            ->find((int) $user->gym_id);
        $node = $gym?->serverNode;

        if (!$gym || !$node || $node->is_admin_node) {
            return [
                'success' => true,
                'skipped' => true,
            ];
        }

        $payload = [
            'password' => $plainPassword,
            'revoke_sessions' => true,
        ];

        $ownerUuid = is_string($user->uuid) ? trim($user->uuid) : '';
        if ($ownerUuid !== '') {
            $payload['owner_uuid'] = $ownerUuid;
        } else {
            $ownerEmail = mb_strtolower(trim((string) $user->email));
            if ($ownerEmail === '') {
                return [
                    'success' => false,
                    'message' => 'Owner identity is missing for remote password sync.',
                ];
            }
            $payload['owner_email'] = $ownerEmail;
        }

        $result = app(AdminGymOwnerClusterService::class)->performAction($gym, 'admin_update', $payload);
        if (!($result['success'] ?? false)) {
            return [
                'success' => false,
                'message' => (string) ($result['message'] ?? 'Could not sync password to the hosting node.'),
            ];
        }

        if (($result['queued'] ?? false) === true) {
            return [
                'success' => false,
                'message' => 'Password sync to the hosting node was queued. Please retry when the node is reachable.',
            ];
        }

        return [
            'success' => true,
        ];
    }
}
