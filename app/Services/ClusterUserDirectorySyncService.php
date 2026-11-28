<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ClusterUserDirectorySyncService
{
    /**
     * @param array<string,mixed> $payload
     */
    public function upsertUserFromPayload(Gym $gym, array $payload): User
    {
        $uuid = trim((string) ($payload['user_uuid'] ?? ''));
        if ($uuid === '') {
            throw new \InvalidArgumentException('user_uuid is required.');
        }

        $email = mb_strtolower(trim((string) ($payload['email'] ?? '')));
        if ($email === '') {
            throw new \InvalidArgumentException('email is required.');
        }

        $user = $this->findExistingUser($gym, $uuid, $email);

        $data = [
            'gym_id' => (int) $gym->id,
            'uuid' => $uuid,
            'name' => (string) ($payload['name'] ?? $email),
            'first_name' => $this->nullableString($payload['first_name'] ?? null),
            'last_name' => $this->nullableString($payload['last_name'] ?? null),
            'email' => $email,
            'role' => (string) ($payload['role'] ?? 'member'),
            'phone' => $this->nullableString($payload['phone'] ?? null),
            'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
            'approved_by' => is_numeric($payload['approved_by'] ?? null) ? (int) $payload['approved_by'] : null,
            'account_status' => $this->nullableString($payload['account_status'] ?? null) ?? User::ACCOUNT_STATUS_ACTIVE,
            'must_change_password' => array_key_exists('must_change_password', $payload)
                ? (bool) $payload['must_change_password']
                : false,
        ];

        $approvedAt = $payload['approved_at'] ?? null;
        $data['approved_at'] = is_string($approvedAt) && trim($approvedAt) !== '' ? $approvedAt : null;

        $emailVerifiedAt = $payload['email_verified_at'] ?? null;
        $data['email_verified_at'] = is_string($emailVerifiedAt) && trim($emailVerifiedAt) !== '' ? $emailVerifiedAt : null;

        $preferences = $this->preferencesWithMarketingChoice($user, $payload);
        if ($preferences !== null) {
            $data['notification_preferences'] = $preferences;
        }

        if ($user) {
            ClusterUserSyncContext::withoutDispatch(function () use ($user, $data, $payload): void {
                if ($user->trashed()) {
                    $user->restore();
                }

                $user->fill($data)->save();

                $plainPassword = $this->nullableString($payload['password'] ?? null);
                if ($plainPassword !== null) {
                    $user->forceFill([
                        'password' => Hash::make($plainPassword),
                        'must_change_password' => false,
                    ])->save();
                }
            });

            $user->refresh();
        } else {
            $password = $this->nullableString($payload['password'] ?? null);
            if ($password === null) {
                $password = Str::random(32);
            }

            $data['password'] = Hash::make($password);

            $user = ClusterUserSyncContext::withoutDispatch(fn (): User => User::create($data));
        }

        $deletedAt = $payload['deleted_at'] ?? null;
        if (is_string($deletedAt) && trim($deletedAt) !== '') {
            ClusterUserSyncContext::withoutDispatch(function () use ($user): void {
                if (!$user->trashed()) {
                    $user->delete();
                }
            });
        } elseif ($user->trashed()) {
            ClusterUserSyncContext::withoutDispatch(fn () => $user->restore());
        }

        return $user->fresh() ?? $user;
    }

    /**
     * The row an upsert would overwrite: the account with this uuid anywhere,
     * or, for legacy rows without the uuid, the gym's account with this email.
     */
    public function findExistingUser(Gym $gym, string $uuid, string $email): ?User
    {
        $user = User::withTrashed()->where('uuid', $uuid)->first();

        if (!$user && $email !== '') {
            // Compatibility fallback for legacy rows that may not carry the expected UUID.
            $user = User::withTrashed()
                ->where('gym_id', (int) $gym->id)
                ->where('email', mb_strtolower(trim($email)))
                ->first();
        }

        return $user;
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function softDeleteUserFromPayload(Gym $gym, array $payload): ?User
    {
        $uuid = trim((string) ($payload['user_uuid'] ?? ''));
        if ($uuid === '') {
            throw new \InvalidArgumentException('user_uuid is required.');
        }

        $user = User::withTrashed()
            ->where('uuid', $uuid)
            ->where('gym_id', (int) $gym->id)
            ->first();

        if (!$user) {
            return null;
        }

        ClusterUserSyncContext::withoutDispatch(function () use ($user): void {
            if (!$user->trashed()) {
                $user->delete();
            }
        });

        return $user->fresh();
    }

    /**
     * @return array<string,mixed>
     */
    public function buildDirectoryPayload(User $user): array
    {
        $preferences = is_array($user->notification_preferences) ? $user->notification_preferences : [];

        return [
            'gym_uuid' => (string) ($user->gym?->uuid ?? ''),
            'user_uuid' => (string) ($user->uuid ?? ''),
            'name' => (string) ($user->name ?? ''),
            'first_name' => (string) ($user->first_name ?? ''),
            'last_name' => (string) ($user->last_name ?? ''),
            'email' => (string) ($user->email ?? ''),
            'role' => (string) ($user->role ?? ''),
            'phone' => $this->nullableString($user->phone),
            'is_active' => (bool) $user->is_active,
            'approved_at' => $user->approved_at?->toIso8601String(),
            'approved_by' => is_numeric($user->approved_by) ? (int) $user->approved_by : null,
            'account_status' => $this->nullableString($user->account_status),
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'must_change_password' => (bool) ($user->must_change_password ?? false),
            'deleted_at' => $user->deleted_at?->toIso8601String(),
            // The marketing email choice travels with the account. Platform
            // campaigns are queued on the admin node from its own copy of each
            // gym owner, so without this an owner who turned marketing off on
            // their gym's node kept getting platform marketing. Each value is
            // sent only in a shape the receiving side accepts, so an odd
            // stored value cannot make the whole account sync fail.
            'marketing_opt_in' => $this->recordedMarketingChoice($user),
            'email_consent_collected_at' => $this->parseTime($preferences['email_consent_collected_at'] ?? null)?->toIso8601String(),
            'email_consent_source' => $this->nullableString(
                mb_substr((string) (is_string($preferences['email_consent_source'] ?? null) ? $preferences['email_consent_source'] : ''), 0, 255)
            ),
        ];
    }

    /**
     * The marketing choice stored on the account: true or false when one was
     * recorded, null when the person was never asked.
     */
    private function recordedMarketingChoice(User $user): ?bool
    {
        $preferences = $user->notification_preferences;
        if (! is_array($preferences) || ! array_key_exists('marketing_opt_in', $preferences)) {
            return null;
        }

        return filter_var($preferences['marketing_opt_in'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    /**
     * The account's notification preferences with the sender's marketing
     * choice copied in, or null when there is nothing to change.
     *
     * Only marketing_opt_in (and when it was recorded) is copied; any other
     * preference on this copy of the account is kept as it is.
     *
     * - No marketing_opt_in key: the sending node runs older code, so leave
     *   our copy alone.
     * - marketing_opt_in null: the person never chose on the sending node,
     *   so there is nothing to copy.
     * - Otherwise the sending node's choice wins, because the gym's own node
     *   holds the account, unless our copy has a choice recorded later (for
     *   example support changed it here after the owner's last save there).
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>|null
     */
    private function preferencesWithMarketingChoice(?User $user, array $payload): ?array
    {
        if (! array_key_exists('marketing_opt_in', $payload) || $payload['marketing_opt_in'] === null) {
            return null;
        }

        $incoming = filter_var($payload['marketing_opt_in'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($incoming === null) {
            return null;
        }

        $existing = $user && is_array($user->notification_preferences) ? $user->notification_preferences : [];
        $incomingAt = $this->parseTime($payload['email_consent_collected_at'] ?? null);

        if (array_key_exists('marketing_opt_in', $existing)) {
            $existingAt = $this->parseTime($existing['email_consent_collected_at'] ?? null);
            if ($existingAt !== null && $incomingAt !== null && $existingAt->greaterThan($incomingAt)) {
                return null;
            }
        }

        $preferences = $existing;
        $preferences['marketing_opt_in'] = $incoming;

        if ($incomingAt !== null) {
            $preferences['email_consent_collected_at'] = trim((string) $payload['email_consent_collected_at']);

            $source = $this->nullableString($payload['email_consent_source'] ?? null);
            if ($source !== null) {
                $preferences['email_consent_source'] = $source;
            }
        }

        return $preferences === $existing ? null : $preferences;
    }

    private function parseTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($value));
        } catch (\Throwable) {
            return null;
        }
    }

    private function nullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        return $trimmed === '' ? null : $trimmed;
    }
}

