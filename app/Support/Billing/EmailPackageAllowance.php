<?php

namespace App\Support\Billing;

use App\Models\EmailPackage;
use App\Models\EmailPackageAssignment;
use App\Models\Gym;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Carries a gym's email-package allowance from the admin node to the node
 * that hosts the gym.
 *
 * Admins assign email packages on the admin node, and the assignment is only
 * stored there. A gym on a client node sends its mail from that node, where
 * GymEmailLimitService looked for an assignment in its own empty table, so the
 * gym stayed on its package's limit while the admin was told it was assigned.
 * The allowance now travels with the gym sync under settings.email_package.
 */
class EmailPackageAllowance
{
    public const SETTINGS_KEY = 'email_package';

    /** Microseconds, so two changes in the same second keep their order. */
    private const SYNCED_AT_FORMAT = 'Y-m-d\TH:i:s.uP';

    /**
     * The gym's allowance as the admin node has it, for the gym sync. Every key
     * is always present so a changed or ended assignment replaces the old one
     * on the node. Null when it cannot be read: the node then keeps what it has
     * rather than being told the gym has no package.
     *
     * @return array<string, mixed>|null
     */
    public static function snapshotForGym(Gym $gym): ?array
    {
        try {
            if (! Schema::hasTable('email_package_assignments')) {
                return null;
            }

            $assignment = EmailPackageAssignment::query()
                ->with('emailPackage')
                ->where('gym_id', $gym->id)
                ->first();
        } catch (\Throwable $e) {
            Log::warning('Could not read the email package assignment for the gym sync', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        $package = $assignment?->emailPackage;
        $assigned = $assignment instanceof EmailPackageAssignment
            && $assignment->isCurrent()
            && $package instanceof EmailPackage
            && $package->isEnforceable();

        return [
            'managed_by' => 'admin',
            'assigned' => $assigned,
            'package_name' => $assigned ? (string) $package->name : null,
            'package_status' => $assigned ? (string) $package->status : null,
            'monthly_email_limit' => $assigned && $package->monthly_email_limit !== null ? (int) $package->monthly_email_limit : null,
            'assignment_status' => $assigned ? (string) $assignment->status : null,
            'trial_ends_at' => $assigned ? $assignment->trial_ends_at?->toIso8601String() : null,
            // When the admin node read it. A node keeps the newest one it has
            // been sent, so a retry that arrives late cannot undo a later change.
            'synced_at' => now()->format(self::SYNCED_AT_FORMAT),
        ];
    }

    /**
     * On a client node: store the allowance the admin node sent, unless the
     * node already holds a newer one. Returns false when it was older and
     * left alone.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public static function applyOnNode(Gym $gym, array $snapshot): bool
    {
        return DB::transaction(function () use ($gym, $snapshot): bool {
            $locked = Gym::query()->whereKey($gym->getKey())->lockForUpdate()->first() ?? $gym;
            $settings = is_array($locked->settings) ? $locked->settings : [];

            $stored = data_get($settings, self::SETTINGS_KEY);
            if (is_array($stored) && self::isOlder($snapshot['synced_at'] ?? null, $stored['synced_at'] ?? null)) {
                return false;
            }

            $settings[self::SETTINGS_KEY] = [
                'managed_by' => 'admin',
                'assigned' => ($snapshot['assigned'] ?? false) === true,
                'package_name' => $snapshot['package_name'] ?? null,
                'package_status' => $snapshot['package_status'] ?? null,
                'monthly_email_limit' => $snapshot['monthly_email_limit'] ?? null,
                'assignment_status' => $snapshot['assignment_status'] ?? null,
                'trial_ends_at' => $snapshot['trial_ends_at'] ?? null,
                'synced_at' => $snapshot['synced_at'] ?? null,
            ];

            $locked->forceFill(['settings' => $settings])->save();

            return true;
        });
    }

    /**
     * True when the incoming allowance was read before the stored one. One
     * without a time (sent before times were added) never replaces one with.
     */
    private static function isOlder(mixed $incoming, mixed $stored): bool
    {
        $storedAt = self::parseSyncedAt($stored);
        if ($storedAt === null) {
            return false;
        }

        $incomingAt = self::parseSyncedAt($incoming);

        return $incomingAt === null || $incomingAt->lessThan($storedAt);
    }

    private static function parseSyncedAt(mixed $value): ?Carbon
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * On a client node: the package the admin assigned to this gym, as an
     * unsaved model GymEmailLimitService can read the limit from. Null when
     * none is assigned, a trial has run out, or this is the admin node (its
     * own table is the record there).
     */
    public static function packageFromAdminNode(Gym $gym): ?EmailPackage
    {
        if ((string) config('cluster.node_role', 'admin') !== 'client') {
            return null;
        }

        $snapshot = data_get(is_array($gym->settings) ? $gym->settings : [], self::SETTINGS_KEY);
        if (! is_array($snapshot) || ($snapshot['assigned'] ?? false) !== true) {
            return null;
        }

        // A missing or unreadable limit must not read as "unlimited".
        $limit = $snapshot['monthly_email_limit'] ?? null;
        if (! array_key_exists('monthly_email_limit', $snapshot) || ($limit !== null && ! is_numeric($limit))) {
            return null;
        }

        // The node ends a trial on time by itself, without waiting for a sync.
        if (($snapshot['assignment_status'] ?? null) === EmailPackageAssignment::STATUS_TRIAL) {
            $trialEndsAt = trim((string) ($snapshot['trial_ends_at'] ?? ''));
            if ($trialEndsAt === '') {
                return null;
            }

            try {
                if (! Carbon::parse($trialEndsAt)->isFuture()) {
                    return null;
                }
            } catch (\Throwable) {
                return null;
            }
        }

        $package = new EmailPackage;
        $package->forceFill([
            'name' => (string) ($snapshot['package_name'] ?? ''),
            'status' => (string) ($snapshot['package_status'] ?? ''),
            'monthly_email_limit' => $limit !== null ? (int) $limit : null,
        ]);

        return $package->isEnforceable() ? $package : null;
    }
}
