<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;

/**
 * Everything the Settings → Notifications React page renders: the notification
 * catalog with the gym's saved preferences applied, the staff role options for
 * the "Send To" picker, and the shared settings tab strip.
 */
class NotificationSettingsPayload
{
    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, Gym $gym): array
    {
        return [
            'gym' => [
                'id' => (int) $gym->id,
                'name' => (string) $gym->name,
            ],
            'canEdit' => $viewer->canManageGym(),
            'notifications' => array_values(GymStaffNotificationSettings::effectiveFor($gym)),
            'categories' => $this->categories(),
            'staffRoles' => $this->staffRoles(),
            'tabs' => $this->tabs($viewer, $gym),
            'routes' => [
                'update' => route('settings.notifications.update'),
                'overview' => route('settings.index'),
            ],
        ];
    }

    /**
     * @return array<int, array{key: string, label: string}>
     */
    private function categories(): array
    {
        $categories = [];

        foreach (GymStaffNotificationSettings::CATEGORIES as $key => $label) {
            $categories[] = ['key' => $key, 'label' => $label];
        }

        return $categories;
    }

    /**
     * @return array<int, array{key: string, label: string}>
     */
    private function staffRoles(): array
    {
        $roles = [];

        foreach (GymStaffNotificationSettings::staffRoles() as $key => $label) {
            $roles[] = ['key' => $key, 'label' => $label];
        }

        return $roles;
    }

    /**
     * Same tab list as the other settings pages, with Notifications current.
     *
     * @return array<int, array<string, mixed>>
     */
    private function tabs(User $viewer, Gym $gym): array
    {
        $hasPlan = $gym->hasCurrentPlan();
        $planNote = 'Pick a plan in billing to open this.';

        $tabs = [
            ['key' => 'overview', 'label' => 'Overview', 'href' => route('settings.index')],
            ['key' => 'general', 'label' => 'General', 'href' => route('settings.gym')],
            ['key' => 'billing', 'label' => 'Member Payments', 'href' => route('settings.payments')],
            [
                'key' => 'notifications',
                'label' => 'Notifications',
                'href' => route('settings.notifications'),
                'current' => true,
                'locked' => ! $hasPlan,
                'lockedNote' => $planNote,
            ],
        ];

        if ($viewer->isGymOwner()) {
            $tabs[] = ['key' => 'access', 'label' => 'Access & Security', 'href' => route('settings.access')];
        }

        $tabs[] = ['key' => 'localization', 'label' => 'Localization', 'href' => route('settings.localization')];

        $tabs[] = [
            'key' => 'system',
            'label' => 'Integrations',
            'href' => route('settings.integrations'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];

        $tabs[] = [
            'key' => 'data',
            'label' => 'Data & Maintenance',
            'href' => route('settings.database-cleanup'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];

        return $tabs;
    }
}
