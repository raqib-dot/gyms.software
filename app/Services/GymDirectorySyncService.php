<?php

namespace App\Services;

use App\Models\Gym;
use Illuminate\Support\Facades\Log;

class GymDirectorySyncService
{
    public function __construct(
        private readonly ClusterSyncJobService $syncJobs,
    ) {}

    public function syncToAdmin(Gym $gym): void
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return;
        }

        if (! is_string($gym->uuid) || $gym->uuid === '') {
            Log::warning('Skipping gym directory sync to admin because gym UUID is missing', [
                'gym_id' => $gym->id,
            ]);

            return;
        }

        $payload = [
            'gym_uuid' => (string) $gym->uuid,
            'name' => (string) $gym->name,
            'slug' => $gym->slug ?: null,
            'subdomain' => $gym->subdomain ?: null,
            'cloudflare_hostname_id' => $gym->cloudflare_hostname_id ?: null,
            'custom_domain' => $gym->custom_domain ?: null,
            'custom_domain_hostname_id' => $gym->custom_domain_hostname_id ?: null,
            'email' => $gym->email ?: null,
            'phone' => $gym->phone ?: null,
            // The owner edits this here; without it the admin's next gym
            // push would put its own old copy back.
            'website' => $gym->website ?: null,
            'address_line_1' => $gym->address_line_1 ?: null,
            'address_line_2' => $gym->address_line_2 ?: null,
            'city' => $gym->city ?: null,
            'county' => $gym->county ?: null,
            'postcode' => $gym->postcode ?: null,
            'country' => $gym->country ?: null,
            'timezone' => $gym->timezone ?: null,
            'currency' => $gym->currency ?: null,
            'locale' => $gym->locale ?: null,
            'subscription_status' => $gym->subscription_status ?: null,
            'trial_ends_at' => $this->normalizeDate($gym->trial_ends_at),
            'subscription_ends_at' => $this->normalizeDate($gym->subscription_ends_at),
            'is_active' => (bool) $gym->is_active,
            'tenant_database' => $gym->tenant_database ?: null,
        ];

        $dispatch = $this->syncJobs->dispatchToAdminOrQueue(
            eventType: 'gym_directory_sync',
            endpoint: '/api/internal/gyms/sync',
            payload: $payload,
            direction: 'client_to_admin',
            timeoutSeconds: 15,
        );

        if (($dispatch['success'] ?? false) && ! (bool) ($dispatch['queued'] ?? false)) {
            return;
        }

        if ((bool) ($dispatch['queued'] ?? false)) {
            Log::warning('Gym directory sync to admin queued for retry', [
                'gym_uuid' => $gym->uuid,
                'job_id' => $dispatch['job_id'] ?? null,
                'message' => $dispatch['message'] ?? null,
            ]);

            return;
        }

        Log::warning('Gym directory sync to admin failed without queue', [
            'gym_uuid' => $gym->uuid,
            'message' => $dispatch['message'] ?? null,
        ]);
    }

    private function normalizeDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if ($value === null) {
            return null;
        }

        $stringValue = trim((string) $value);

        return $stringValue === '' ? null : $stringValue;
    }
}
