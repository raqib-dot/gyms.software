<?php

namespace App\Support\Website;

final class WebsiteImageSlotRegistry
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        $templateKeys = array_map(
            static fn (array $template): string => (string) $template['key'],
            app(WebsiteTemplateRegistry::class)->all()
        );

        return [
            $this->slot(
                id: 'home.hero.primary',
                page: 'home',
                label: 'Hero image',
                description: 'Primary full-bleed media for the homepage hero.',
                ratio: '16:9',
                templateKeys: $templateKeys,
                defaultAssetId: 'home-hero-primary-default',
                recommendedAssetIds: []
            ),
            $this->slot(
                id: 'home.story.secondary',
                page: 'home',
                label: 'Story image',
                description: 'Secondary supporting image used inside the homepage narrative sections.',
                ratio: '4:3',
                templateKeys: $templateKeys,
                defaultAssetId: 'home-story-secondary-default',
                recommendedAssetIds: []
            ),
            $this->slot(
                id: 'classes.hero.primary',
                page: 'classes',
                label: 'Classes hero image',
                description: 'Lead image for the classes page.',
                ratio: '16:9',
                templateKeys: $templateKeys,
                defaultAssetId: 'classes-hero-primary-default',
                recommendedAssetIds: []
            ),
            $this->slot(
                id: 'facilities.hero.primary',
                page: 'facilities',
                label: 'Facilities hero image',
                description: 'Lead image for the facilities page.',
                ratio: '16:9',
                templateKeys: ['strength', 'boutique'],
                defaultAssetId: 'facilities-hero-primary-default',
                recommendedAssetIds: []
            ),
            $this->slot(
                id: 'facilities.feature.secondary',
                page: 'facilities',
                label: 'Facilities feature image',
                description: 'Supporting media for the facilities detail section.',
                ratio: '4:3',
                templateKeys: ['strength', 'boutique'],
                defaultAssetId: 'facilities-feature-secondary-default',
                recommendedAssetIds: []
            ),
            $this->slot(
                id: 'classes.schedule.support',
                page: 'classes',
                label: 'Schedule support image',
                description: 'Supporting media near the schedule rail or class grid.',
                ratio: '4:3',
                templateKeys: $templateKeys,
                defaultAssetId: 'classes-schedule-support-default',
                recommendedAssetIds: []
            ),
            $this->slot(
                id: 'memberships.hero.primary',
                page: 'memberships',
                label: 'Memberships hero image',
                description: 'Lead image for the memberships page.',
                ratio: '16:9',
                templateKeys: $templateKeys,
                defaultAssetId: 'memberships-hero-primary-default',
                recommendedAssetIds: []
            ),
            $this->slot(
                id: 'memberships.feature.secondary',
                page: 'memberships',
                label: 'Membership feature image',
                description: 'Supporting media used alongside pricing and membership framing.',
                ratio: '4:3',
                templateKeys: $templateKeys,
                defaultAssetId: 'memberships-feature-secondary-default',
                recommendedAssetIds: []
            ),
            $this->slot(
                id: 'contact.hero.primary',
                page: 'contact',
                label: 'Contact hero image',
                description: 'Lead image for the contact page.',
                ratio: '16:9',
                templateKeys: $templateKeys,
                defaultAssetId: 'contact-hero-primary-default',
                recommendedAssetIds: []
            ),
            $this->slot(
                id: 'contact.visit.secondary',
                page: 'contact',
                label: 'Visit image',
                description: 'Supporting media for the visit or location section.',
                ratio: '4:3',
                templateKeys: $templateKeys,
                defaultAssetId: 'contact-visit-secondary-default',
                recommendedAssetIds: []
            ),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $slot) {
            if ($slot['id'] === $id) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forPage(string $page): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (array $slot): bool => $slot['page'] === $page
        ));
    }

    /**
     * @param  array<int, string>  $templateKeys
     * @param  array<int, string>  $recommendedAssetIds
     * @return array<string, mixed>
     */
    private function slot(
        string $id,
        string $page,
        string $label,
        string $description,
        string $ratio,
        array $templateKeys,
        string $defaultAssetId,
        array $recommendedAssetIds,
    ): array {
        return [
            'id' => $id,
            'page' => $page,
            'label' => $label,
            'description' => $description,
            'ratio' => $ratio,
            'template_keys' => $templateKeys,
            'default_asset_id' => $defaultAssetId,
            'recommended_asset_ids' => $recommendedAssetIds,
            'preview_context' => $page,
        ];
    }
}
