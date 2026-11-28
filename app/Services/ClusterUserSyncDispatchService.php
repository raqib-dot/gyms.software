<?php

namespace App\Services;

use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class ClusterUserSyncDispatchService
{
    public function __construct(
        private readonly ClusterSyncJobService $syncJobs,
        private readonly ClusterUserDirectorySyncService $directorySync,
    ) {
    }

    /**
     * Push a client-node user change to admin (queue-on-failure retry).
     *
     * @param bool $passwordChanged the save being sent changed the password on this node
     * @return array{success: bool, queued: bool, message: string, job_id?: int}
     */
    public function dispatchClientUserUpsert(User $user, bool $passwordChanged = false): array
    {
        $user->loadMissing('gym');
        $payload = $this->directorySync->buildDirectoryPayload($user);
        if (trim((string) ($payload['gym_uuid'] ?? '')) === '') {
            return [
                'success' => false,
                'queued' => false,
                'message' => 'User gym_uuid is missing; cannot sync to admin.',
            ];
        }

        // The main site's gym sign-in checks the admin node's copy of an
        // owner's password first. Without the hash, a password changed or
        // reset on this node left the old one working there. It is sent with
        // every owner sync, so a queued change that a later sync replaces is
        // not lost; password_changed tells the admin node to also end the
        // owner's sessions there.
        $passwordHash = $this->ownerPasswordHashForAdmin($user);
        if ($passwordHash !== null) {
            $payload['password_hash'] = $passwordHash;
            $payload['password_changed'] = $passwordChanged;
        }

        return $this->syncJobs->dispatchToAdminOrQueue(
            eventType: 'user_directory_upsert',
            endpoint: '/api/internal/users/directory/upsert',
            payload: $payload,
            direction: 'client_to_admin',
        );
    }

    /**
     * Push a client-node user delete to admin (queue-on-failure retry).
     *
     * @return array{success: bool, queued: bool, message: string, job_id?: int}
     */
    public function dispatchClientUserDelete(User $user): array
    {
        $user->loadMissing('gym');

        $payload = [
            'gym_uuid' => (string) ($user->gym?->uuid ?? ''),
            'user_uuid' => (string) ($user->uuid ?? ''),
            'deleted_at' => $user->deleted_at?->toIso8601String() ?? now()->toIso8601String(),
        ];

        if (trim((string) $payload['gym_uuid']) === '' || trim((string) $payload['user_uuid']) === '') {
            return [
                'success' => false,
                'queued' => false,
                'message' => 'Missing gym_uuid/user_uuid; cannot sync delete to admin.',
            ];
        }

        return $this->syncJobs->dispatchToAdminOrQueue(
            eventType: 'user_directory_delete',
            endpoint: '/api/internal/users/directory/delete',
            payload: $payload,
            direction: 'client_to_admin',
        );
    }

    /**
     * Push an admin-initiated user upsert to the owning client node (queue-on-failure retry).
     *
     * @return array{success: bool, queued: bool, message: string, job_id?: int}
     */
    public function dispatchAdminUserUpsert(User $user, ?string $plainPassword = null): array
    {
        $node = $this->resolveRemoteHostingNode($user);
        if (!$node) {
            return [
                'success' => false,
                'queued' => false,
                'message' => 'User is not hosted on a remote client node.',
            ];
        }

        $user->loadMissing('gym');
        $payload = $this->directorySync->buildDirectoryPayload($user);

        if ($plainPassword !== null && trim($plainPassword) !== '') {
            $payload['password'] = $plainPassword;
        }

        return $this->syncJobs->dispatchToNodeOrQueue(
            node: $node,
            eventType: 'user_upsert',
            endpoint: '/api/internal/admin/users/upsert',
            payload: $payload,
            direction: 'admin_to_client',
        );
    }

    /**
     * Push an admin-initiated user delete to the owning client node (queue-on-failure retry).
     *
     * @return array{success: bool, queued: bool, message: string, job_id?: int}
     */
    public function dispatchAdminUserDelete(User $user): array
    {
        $node = $this->resolveRemoteHostingNode($user);
        if (!$node) {
            return [
                'success' => false,
                'queued' => false,
                'message' => 'User is not hosted on a remote client node.',
            ];
        }

        $user->loadMissing('gym');

        $payload = [
            'gym_uuid' => (string) ($user->gym?->uuid ?? ''),
            'user_uuid' => (string) ($user->uuid ?? ''),
        ];

        if (trim((string) $payload['gym_uuid']) === '' || trim((string) $payload['user_uuid']) === '') {
            return [
                'success' => false,
                'queued' => false,
                'message' => 'Missing gym_uuid/user_uuid; cannot sync delete.',
            ];
        }

        return $this->syncJobs->dispatchToNodeOrQueue(
            node: $node,
            eventType: 'user_delete',
            endpoint: '/api/internal/admin/users/delete',
            payload: $payload,
            direction: 'admin_to_client',
        );
    }

    /**
     * The owner's password hash as stored here, or null when it must not go
     * to the admin node: only owners sign in on the main site, and under
     * cluster SSO this node's accounts hold placeholder passwords that would
     * overwrite the real one kept on the admin node.
     */
    private function ownerPasswordHashForAdmin(User $user): ?string
    {
        if ((string) $user->role !== User::ROLE_GYM_OWNER) {
            return null;
        }

        if ((string) config('cluster.auth_strategy', 'local') === 'legacy_sso') {
            return null;
        }

        $hash = $user->getAttributes()['password'] ?? null;

        return is_string($hash) && Hash::isHashed($hash) ? $hash : null;
    }

    private function resolveRemoteHostingNode(User $user): ?ServerNode
    {
        $user->loadMissing('gym.serverNode');
        $node = $user->gym?->serverNode;

        if (!$node || $node->is_admin_node) {
            return null;
        }

        return $node;
    }
}

