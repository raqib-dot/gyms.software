<?php

namespace App\Services;

use App\Models\User;

class ClusterAlertRecipientResolver
{
    /**
     * Resolve unique email recipients for cluster operational alerts.
     *
     * @return array<int, string>
     */
    public function resolve(): array
    {
        $recipients = [];

        $configured = (string) config('cluster.heartbeat_alert_recipients', '');
        foreach (preg_split('/[\s,;]+/', $configured) ?: [] as $value) {
            $email = mb_strtolower(trim((string) $value));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipients[] = $email;
            }
        }

        $softwareAdmins = User::query()
            ->withoutGlobalScopes()
            ->where('role', 'software_admin')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->pluck('email')
            ->map(fn (mixed $email): string => mb_strtolower(trim((string) $email)))
            ->filter(fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL))
            ->values()
            ->all();

        return array_values(array_unique(array_merge($softwareAdmins, $recipients)));
    }
}
