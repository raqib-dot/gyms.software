<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ClusterSessionLogoutService
{
    public function __construct(
        private readonly ClusterSyncJobService $syncJobs,
    ) {
    }

    /**
     * Propagate a logout event across the cluster.
     *
     * @return array{
     *   local_revoked:int,
     *   attempted:int,
     *   successful:int,
     *   failed:int,
     *   failed_nodes:array<int,string>,
     *   mode:string
     * }
     */
    public function propagateFor(User $user): array
    {
        $userUuid = is_string($user->uuid) && trim($user->uuid) !== '' ? trim($user->uuid) : null;
        $email = is_string($user->email) && trim($user->email) !== '' ? mb_strtolower(trim($user->email)) : null;
        $originNodeId = (string) (config('cluster.node_id') ?? '');
        $role = (string) config('cluster.node_role', 'admin');

        $localRevoked = $this->revokeLocalSessionsByIdentity($userUuid, $email);

        if ($role === 'admin') {
            $fanOut = $this->broadcastLogoutToClientNodes($userUuid, $email);

            return [
                'local_revoked' => $localRevoked,
                'attempted' => $fanOut['attempted'],
                'successful' => $fanOut['successful'],
                'failed' => $fanOut['failed'],
                'failed_nodes' => $fanOut['failed_nodes'],
                'mode' => 'admin_fanout',
            ];
        }

        $attempted = 1;
        $successful = 0;
        $failed = 0;
        $failedNodes = [];

        $dispatch = $this->syncJobs->dispatchToAdminOrQueue(
            eventType: 'auth_logout_sync',
            endpoint: '/api/internal/auth/logout-sync',
            payload: [
                'user_uuid' => $userUuid,
                'email' => $email,
                'origin_node_id' => $originNodeId !== '' ? $originNodeId : null,
            ],
            direction: 'client_to_admin',
            timeoutSeconds: 15,
        );

        if (($dispatch['success'] ?? false) && !(bool) ($dispatch['queued'] ?? false)) {
            $successful = 1;
        } else {
            $failed = 1;
            $failedNodes[] = 'admin';

            if ((bool) ($dispatch['queued'] ?? false)) {
                Log::warning('Cluster logout sync: queued for retry to admin', [
                    'job_id' => $dispatch['job_id'] ?? null,
                    'message' => $dispatch['message'] ?? null,
                ]);
            } else {
                Log::warning('Cluster logout sync: failed to reach admin without queue', [
                    'message' => $dispatch['message'] ?? null,
                ]);
            }
        }

        return [
            'local_revoked' => $localRevoked,
            'attempted' => $attempted,
            'successful' => $successful,
            'failed' => $failed,
            'failed_nodes' => $failedNodes,
            'mode' => 'client_to_admin',
        ];
    }

    /**
     * Revoke local sessions for a user identity.
     */
    public function revokeLocalSessionsByIdentity(?string $userUuid, ?string $email): int
    {
        return $this->revokeLocalSessionsForUserIds($this->resolveLocalUserIds($userUuid, $email));
    }

    /**
     * A client node reported a sign-out and asked the admin to pass it on.
     * Only accounts of gyms that node hosts are signed out. Platform accounts
     * and users of gyms on the admin or on another node are left alone, or one
     * node's token could keep everyone else signed out. The other nodes are
     * told by uuid, because an email can belong to a different account there,
     * and the calling node is skipped whatever origin the request names.
     *
     * @return array{
     *   local_revoked:int,
     *   attempted:int,
     *   successful:int,
     *   failed:int,
     *   failed_nodes:array<int,string>
     * }
     */
    public function propagateFromClientNode(ServerNode $callerNode, ?string $userUuid, ?string $email): array
    {
        $matchedIds = $this->resolveLocalUserIds($userUuid, $email);

        $users = $matchedIds === [] ? collect() : User::withoutGlobalScopes()
            ->withTrashed()
            ->whereIn('id', $matchedIds)
            ->where('role', '!=', User::ROLE_SOFTWARE_ADMIN)
            ->whereIn('gym_id', Gym::withTrashed()->where('server_node_id', $callerNode->id)->select('id'))
            ->get(['id', 'uuid', 'email']);

        if ($users->count() !== count($matchedIds)) {
            Log::warning('Cluster logout sync: left alone accounts the calling node does not host', [
                'caller_node_id' => $callerNode->id,
                'matched' => count($matchedIds),
                'signed_out' => $users->count(),
            ]);
        }

        $report = [
            'local_revoked' => $this->revokeLocalSessionsForUserIds(
                $users->map(fn (User $user): int => (int) $user->id)->all()
            ),
            'attempted' => 0,
            'successful' => 0,
            'failed' => 0,
            'failed_nodes' => [],
        ];

        foreach ($users as $user) {
            $uuid = is_string($user->uuid) && trim($user->uuid) !== '' ? trim($user->uuid) : null;
            $fanOut = $this->broadcastLogoutToClientNodes(
                $uuid,
                $uuid === null ? mb_strtolower(trim((string) $user->email)) : null,
                (string) $callerNode->uuid
            );

            $report['attempted'] += $fanOut['attempted'];
            $report['successful'] += $fanOut['successful'];
            $report['failed_nodes'] = array_values(array_unique(array_merge($report['failed_nodes'], $fanOut['failed_nodes'])));
        }
        $report['failed'] = count($report['failed_nodes']);

        return $report;
    }

    /**
     * @param  array<int,int>  $userIds
     */
    private function revokeLocalSessionsForUserIds(array $userIds): int
    {
        if ($userIds === []) {
            return 0;
        }

        // Deleting sessions alone does nothing to a "remember me" device: its
        // next request signs straight back in from the cookie. Every caller
        // (password set by an admin, deactivation, deletion, sign-out
        // everywhere) means the person must sign in again, so the cookie
        // has to stop working too.
        $this->rotateRememberTokens($userIds);

        if (!$this->canRevokeDatabaseSessions()) {
            return 0;
        }

        $table = $this->sessionTable();
        return (int) DB::table($table)
            ->whereIn('user_id', $userIds)
            ->delete();
    }

    /**
     * After someone changes their own password, sign them out on every other
     * device, remembered devices included, so whoever else had the old
     * password is out. The device they changed it on stays signed in.
     */
    public function signOutOtherDevices(Request $request, User $user): int
    {
        $guard = Auth::guard();
        $rememberedHere = $guard instanceof SessionGuard
            && $request->cookies->has($guard->getRecallerName());

        $token = Str::random(60);
        DB::table($user->getTable())->where('id', $user->id)->update(['remember_token' => $token]);
        $user->setRememberToken($token);

        $removed = 0;
        if ($this->canRevokeDatabaseSessions()) {
            $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;
            $removed = (int) DB::table($this->sessionTable())
                ->where('user_id', $user->id)
                ->when($currentSessionId !== null, fn ($query) => $query->where('id', '!=', $currentSessionId))
                ->delete();
        }

        // Keep "remember me" on this device by giving it the new token.
        if ($rememberedHere && $guard->user() instanceof User && $guard->user()->is($user)) {
            $guard->login($user, true);
        }

        return $removed;
    }

    /**
     * Sign one account out everywhere on this node (after a password reset).
     */
    public function signOutEverywhere(User $user): int
    {
        $this->rotateRememberTokens([(int) $user->id]);

        if (!$this->canRevokeDatabaseSessions()) {
            return 0;
        }

        return (int) DB::table($this->sessionTable())
            ->where('user_id', $user->id)
            ->delete();
    }

    /**
     * Broadcast logout to all client nodes.
     *
     * @return array{
     *   attempted:int,
     *   successful:int,
     *   failed:int,
     *   failed_nodes:array<int,string>
     * }
     */
    public function broadcastLogoutToClientNodes(
        ?string $userUuid,
        ?string $email,
        ?string $excludeNodeUuid = null
    ): array {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return [
                'attempted' => 0,
                'successful' => 0,
                'failed' => 0,
                'failed_nodes' => [],
            ];
        }

        $clientNodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->get();

        if ($excludeNodeUuid !== null && trim($excludeNodeUuid) !== '') {
            $excludeNodeUuid = trim($excludeNodeUuid);
            $clientNodes = $clientNodes->reject(
                fn (ServerNode $node): bool => (string) $node->uuid === $excludeNodeUuid
            )->values();
        }

        $attempted = $clientNodes->count();
        $successful = 0;
        $failedNodes = [];
        $queuedNodes = [];

        foreach ($clientNodes as $node) {
            $dispatch = $this->syncJobs->dispatchToNodeOrQueue(
                node: $node,
                eventType: 'auth_logout_user',
                endpoint: '/api/internal/auth/logout-user',
                payload: [
                    'user_uuid' => $userUuid,
                    'email' => $email,
                ],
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
                Log::warning('Cluster logout sync: client node queued for retry', [
                    'node_id' => $node->id,
                    'node_uuid' => $node->uuid,
                    'node_url' => $node->url,
                    'job_id' => $dispatch['job_id'] ?? null,
                    'message' => $dispatch['message'] ?? null,
                ]);

                continue;
            }

            Log::warning('Cluster logout sync: client node request failed without queue', [
                'node_id' => $node->id,
                'node_uuid' => $node->uuid,
                'node_url' => $node->url,
                'message' => $dispatch['message'] ?? null,
            ]);
        }

        $failedNodes = array_values(array_unique($failedNodes));
        $queuedNodes = array_values(array_unique($queuedNodes));

        return [
            'attempted' => $attempted,
            'successful' => $successful,
            'failed' => count($failedNodes),
            'failed_nodes' => $failedNodes,
            'queued' => count($queuedNodes),
            'queued_nodes' => $queuedNodes,
        ];
    }

    /**
     * @return array<int,int>
     */
    private function resolveLocalUserIds(?string $userUuid, ?string $email): array
    {
        $query = User::withoutGlobalScopes()->withTrashed();

        $hasUuid = is_string($userUuid) && trim($userUuid) !== '';
        $hasEmail = is_string($email) && trim($email) !== '';

        if (!$hasUuid && !$hasEmail) {
            return [];
        }

        $query->where(function ($innerQuery) use ($hasUuid, $hasEmail, $userUuid, $email) {
            if ($hasUuid) {
                $innerQuery->where('uuid', trim((string) $userUuid));
            }

            if ($hasEmail) {
                if ($hasUuid) {
                    $innerQuery->orWhere('email', mb_strtolower(trim((string) $email)));
                } else {
                    $innerQuery->where('email', mb_strtolower(trim((string) $email)));
                }
            }
        });

        return $query->pluck('id')
            ->filter(fn ($id): bool => is_numeric($id))
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * A new remember-me token makes every "remember me" cookie issued before
     * it useless. Each account gets its own token, written straight to the
     * table so no model events or sync jobs fire.
     *
     * @param  array<int,int>  $userIds
     */
    private function rotateRememberTokens(array $userIds): void
    {
        $table = (new User)->getTable();

        foreach (array_unique($userIds) as $userId) {
            DB::table($table)
                ->where('id', $userId)
                ->update(['remember_token' => Str::random(60)]);
        }
    }

    private function canRevokeDatabaseSessions(): bool
    {
        if ((string) config('session.driver') !== 'database') {
            return false;
        }

        return Schema::hasTable($this->sessionTable());
    }

    private function sessionTable(): string
    {
        return (string) config('session.table', 'sessions');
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
