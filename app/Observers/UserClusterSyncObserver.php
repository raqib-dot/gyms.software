<?php

namespace App\Observers;

use App\Models\User;
use App\Services\ClusterUserSyncContext;
use App\Services\ClusterUserSyncDispatchService;
use Illuminate\Support\Facades\Log;

/**
 * On a client node, send changes to a gym owner's account to the admin node.
 *
 * Platform campaigns, the admin's gym list and owner support all read the
 * admin node's own copy of each gym owner. Without this, an owner who turned
 * marketing email off on their gym's node kept getting platform marketing,
 * and email changes, deactivations and deletions made there never reached
 * the admin copy.
 *
 * Only gym owners are sent. The admin node is a control plane and does not
 * keep copies of a gym's members; staff copies are sent when an invitation
 * is accepted.
 */
class UserClusterSyncObserver
{
    /**
     * The account fields the admin copy holds (ClusterUserDirectorySyncService
     * ::buildDirectoryPayload). A save that changes none of them, such as a
     * sign-in or a PIN change, sends nothing. deleted_at is left out: the
     * deleted and restored events send those. A changed password is sent as
     * well; updated() checks for it.
     */
    private const SYNCED_FIELDS = [
        'gym_id',
        'uuid',
        'name',
        'first_name',
        'last_name',
        'email',
        'role',
        'phone',
        'is_active',
        'approved_at',
        'approved_by',
        'account_status',
        'email_verified_at',
        'must_change_password',
    ];

    /** The parts of notification_preferences the admin copy holds. */
    private const SYNCED_PREFERENCES = [
        'marketing_opt_in',
        'email_consent_collected_at',
        'email_consent_source',
    ];

    public function __construct(
        private readonly ClusterUserSyncDispatchService $dispatchService,
    ) {
    }

    public function created(User $user): void
    {
        if (!$this->shouldDispatch($user)) {
            return;
        }

        $this->dispatchAfterCommit($user, fn () => $this->dispatchService->dispatchClientUserUpsert($user));
    }

    public function updated(User $user): void
    {
        if (!$this->shouldDispatch($user)) {
            return;
        }

        // A new password is sent too: the main site's gym sign-in checks the
        // admin copy, which otherwise keeps accepting the old one.
        $passwordChanged = $user->wasChanged('password');

        if (!$passwordChanged && !$this->hasMeaningfulChanges($user)) {
            return;
        }

        // A password the admin node sent here is not a change made here.
        $changedHere = $passwordChanged && !ClusterUserSyncContext::isSavingPasswordFromAdmin();

        $this->dispatchAfterCommit($user, fn () => $this->dispatchService->dispatchClientUserUpsert($user, $changedHere));
    }

    public function deleted(User $user): void
    {
        if (!$this->shouldDispatch($user)) {
            return;
        }

        $this->dispatchAfterCommit($user, fn () => $this->dispatchService->dispatchClientUserDelete($user));
    }

    public function restored(User $user): void
    {
        if (!$this->shouldDispatch($user)) {
            return;
        }

        $this->dispatchAfterCommit($user, fn () => $this->dispatchService->dispatchClientUserUpsert($user));
    }

    private function shouldDispatch(User $user): bool
    {
        if (app()->runningUnitTests() && !config('cluster.enable_user_sync_observer_in_tests', false)) {
            return false;
        }

        if ((string) config('cluster.node_role', 'admin') !== 'client') {
            return false;
        }

        // The PC in a gym runs this code too; it talks only to its own node.
        if ((string) config('offline.role', 'cloud') === 'hub') {
            return false;
        }

        if (ClusterUserSyncContext::isSuppressed()) {
            return false;
        }

        // An owner changed to another role is sent once more, so the admin
        // copy stops being treated as an owner.
        if ((string) $user->role !== User::ROLE_GYM_OWNER
            && (string) $user->getOriginal('role') !== User::ROLE_GYM_OWNER) {
            return false;
        }

        if ($user->isSoftwareAdmin()) {
            return false;
        }

        if (!is_numeric($user->gym_id)) {
            return false;
        }

        $user->loadMissing('gym');
        return $user->gym !== null && is_string($user->gym->uuid) && trim($user->gym->uuid) !== '';
    }

    private function hasMeaningfulChanges(User $user): bool
    {
        $changed = array_keys($user->getChanges());
        if ($changed === []) {
            return false;
        }

        if (array_intersect($changed, self::SYNCED_FIELDS) !== []) {
            return true;
        }

        if (!in_array('notification_preferences', $changed, true)) {
            return false;
        }

        // Staff notification switches live in the same column; only the
        // marketing choice is held on the admin copy.
        $before = $user->getOriginal('notification_preferences');
        $after = $user->notification_preferences;
        $before = is_array($before) ? $before : [];
        $after = is_array($after) ? $after : [];

        foreach (self::SYNCED_PREFERENCES as $key) {
            if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Send once the save is committed. The call to the admin node can take up
     * to 30 seconds, and a save inside a transaction would hold its row locks
     * for all of it; a transaction that then rolls back would already have
     * told the admin about a change that never happened. What to send is
     * decided here, while the model still knows what changed; the payload is
     * built after the commit from the saved account.
     *
     * @param callable():array{success: bool, queued: bool, message: string, job_id?: int} $callback
     */
    private function dispatchAfterCommit(User $user, callable $callback): void
    {
        $send = fn () => $this->safeDispatch($callback);

        try {
            // Runs straight away when no transaction is open, and is dropped
            // if the transaction rolls back.
            $user->getConnection()->afterCommit($send);
        } catch (\RuntimeException) {
            $send();
        }
    }

    /**
     * @param callable():array{success: bool, queued: bool, message: string, job_id?: int} $callback
     */
    private function safeDispatch(callable $callback): void
    {
        try {
            $result = $callback();

            if (!($result['success'] ?? false)) {
                Log::warning('Cluster user sync dispatch returned failure.', [
                    'message' => $result['message'] ?? 'unknown',
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Cluster user sync dispatch crashed.', [
                'message' => $e->getMessage(),
            ]);
        }
    }
}
