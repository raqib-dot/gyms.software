<?php

namespace App\Http\Requests\Settings;

use App\Support\Website\WebsiteImageSlotRegistry;
use App\Support\Website\WebsiteTemplateRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWebsiteSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->canManageGym();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $templateKeys = array_map(
            fn (array $template): string => (string) $template['key'],
            app(WebsiteTemplateRegistry::class)->all()
        );
        $slotIds = array_map(
            fn (array $slot): string => (string) $slot['id'],
            app(WebsiteImageSlotRegistry::class)->all()
        );

        return [
            'status' => ['required', 'string', Rule::in(['draft', 'published'])],
            'template_key' => ['required', 'string', Rule::in($templateKeys)],
            'brand' => ['nullable', 'array'],
            'brand.primary' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand.secondary' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand.accent' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'logo' => ['nullable', 'array'],
            'logo.strength' => ['nullable', 'array'],
            'logo.strength.width' => ['nullable', 'integer', 'min:24', 'max:180'],
            'logo.strength.height' => ['nullable', 'integer', 'min:24', 'max:150'],
            'pages' => ['nullable', 'array'],
            'pages.home' => ['nullable', 'array'],
            'pages.home.enabled' => ['nullable', 'boolean'],
            'pages.facilities' => ['nullable', 'array'],
            'pages.facilities.enabled' => ['nullable', 'boolean'],
            'pages.classes' => ['nullable', 'array'],
            'pages.classes.enabled' => ['nullable', 'boolean'],
            'pages.memberships' => ['nullable', 'array'],
            'pages.memberships.enabled' => ['nullable', 'boolean'],
            'pages.contact' => ['nullable', 'array'],
            'pages.contact.enabled' => ['nullable', 'boolean'],
            'overrides' => ['nullable', 'array'],
            'overrides.hero' => ['nullable', 'array'],
            'overrides.hero.heading' => ['nullable', 'string', 'max:120'],
            'overrides.hero.subheading' => ['nullable', 'string', 'max:400'],
            'overrides.hero.cta_label' => ['nullable', 'string', 'max:60'],
            'content' => ['nullable', 'array'],
            'content.home' => ['nullable', 'array'],
            'content.home.hero' => ['nullable', 'array'],
            'content.home.hero.heading' => ['nullable', 'string', 'max:160'],
            'content.home.hero.subheading' => ['nullable', 'string', 'max:400'],
            'content.home.hero.cta_label' => ['nullable', 'string', 'max:60'],
            'content.facilities' => ['nullable', 'array'],
            'content.facilities.hero' => ['nullable', 'array'],
            'content.facilities.hero.heading' => ['nullable', 'string', 'max:160'],
            'content.facilities.hero.subheading' => ['nullable', 'string', 'max:400'],
            'content.classes' => ['nullable', 'array'],
            'content.classes.hero' => ['nullable', 'array'],
            'content.classes.hero.heading' => ['nullable', 'string', 'max:160'],
            'content.classes.hero.subheading' => ['nullable', 'string', 'max:400'],
            'content.memberships' => ['nullable', 'array'],
            'content.memberships.hero' => ['nullable', 'array'],
            'content.memberships.hero.heading' => ['nullable', 'string', 'max:160'],
            'content.memberships.hero.subheading' => ['nullable', 'string', 'max:400'],
            'content.contact' => ['nullable', 'array'],
            'content.contact.hero' => ['nullable', 'array'],
            'content.contact.hero.heading' => ['nullable', 'string', 'max:160'],
            'content.contact.hero.subheading' => ['nullable', 'string', 'max:400'],
            'custom_sections' => ['nullable', 'array'],
            'custom_sections.home' => ['nullable', 'array'],
            'custom_sections.home.enabled' => ['nullable', 'boolean'],
            'custom_sections.home.html' => ['nullable', 'string', 'max:12000'],
            'custom_sections.facilities' => ['nullable', 'array'],
            'custom_sections.facilities.enabled' => ['nullable', 'boolean'],
            'custom_sections.facilities.html' => ['nullable', 'string', 'max:12000'],
            'custom_sections.classes' => ['nullable', 'array'],
            'custom_sections.classes.enabled' => ['nullable', 'boolean'],
            'custom_sections.classes.html' => ['nullable', 'string', 'max:12000'],
            'custom_sections.memberships' => ['nullable', 'array'],
            'custom_sections.memberships.enabled' => ['nullable', 'boolean'],
            'custom_sections.memberships.html' => ['nullable', 'string', 'max:12000'],
            'custom_sections.contact' => ['nullable', 'array'],
            'custom_sections.contact.enabled' => ['nullable', 'boolean'],
            'custom_sections.contact.html' => ['nullable', 'string', 'max:12000'],
            'page_overrides' => ['nullable', 'array'],
            'page_overrides.home' => ['nullable', 'array'],
            'page_overrides.home.enabled' => ['nullable', 'boolean'],
            'page_overrides.home.restore' => ['nullable', 'boolean'],
            'page_overrides.home.html' => ['nullable', 'string', 'max:250000'],
            'page_overrides.facilities' => ['nullable', 'array'],
            'page_overrides.facilities.enabled' => ['nullable', 'boolean'],
            'page_overrides.facilities.restore' => ['nullable', 'boolean'],
            'page_overrides.facilities.html' => ['nullable', 'string', 'max:250000'],
            'page_overrides.classes' => ['nullable', 'array'],
            'page_overrides.classes.enabled' => ['nullable', 'boolean'],
            'page_overrides.classes.restore' => ['nullable', 'boolean'],
            'page_overrides.classes.html' => ['nullable', 'string', 'max:250000'],
            'page_overrides.memberships' => ['nullable', 'array'],
            'page_overrides.memberships.enabled' => ['nullable', 'boolean'],
            'page_overrides.memberships.restore' => ['nullable', 'boolean'],
            'page_overrides.memberships.html' => ['nullable', 'string', 'max:250000'],
            'page_overrides.contact' => ['nullable', 'array'],
            'page_overrides.contact.enabled' => ['nullable', 'boolean'],
            'page_overrides.contact.restore' => ['nullable', 'boolean'],
            'page_overrides.contact.html' => ['nullable', 'string', 'max:250000'],
            'images' => ['nullable', 'array'],
            'images.home' => ['nullable', 'array'],
            'images.home.hero' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'images.facilities' => ['nullable', 'array'],
            'images.facilities.hero' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'images.classes' => ['nullable', 'array'],
            'images.classes.hero' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'images.memberships' => ['nullable', 'array'],
            'images.memberships.hero' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'images.contact' => ['nullable', 'array'],
            'images.contact.hero' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'media' => ['nullable', 'array'],
            'media.promote_tokens' => ['nullable', 'array'],
            'media.promote_tokens.*' => ['nullable', 'string', 'max:64'],
            'media.clear_legacy_slots' => ['nullable', 'array'],
            'media.clear_legacy_slots.*' => ['nullable', 'string', Rule::in($slotIds)],
            'media.assignments' => ['nullable', 'array'],
            'media.assignments.*' => ['nullable', 'array'],
            'media.assignments.*.source' => ['nullable', 'string', Rule::in(['default', 'catalog', 'library', 'staged'])],
            'media.assignments.*.asset_id' => ['nullable', 'string', 'max:120'],
            'media.assignments.*.token' => ['nullable', 'string', 'max:64'],
        ];
    }
}
