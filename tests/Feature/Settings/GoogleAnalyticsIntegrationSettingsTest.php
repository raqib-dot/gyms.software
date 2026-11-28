<?php

namespace Tests\Feature\Settings;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use App\Support\GoogleAnalyticsTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoogleAnalyticsIntegrationSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_saves_an_upper_cased_measurement_id(): void
    {
        $owner = $this->createOwner();

        $this->actingAs($owner)
            ->put(route('settings.integrations.google-analytics.update'), [
                'google_analytics_measurement_id' => ' g-ab12cd34ef ',
            ])
            ->assertRedirect(route('settings.integrations'))
            ->assertSessionHas('success', 'Google Analytics settings saved.');

        $this->assertSame('G-AB12CD34EF', $this->gymOf($owner)->getSetting(GoogleAnalyticsTag::GYM_MEASUREMENT_ID_SETTING));
    }

    public function test_ids_that_are_not_measurement_ids_are_rejected(): void
    {
        $owner = $this->createOwner();

        foreach (['UA-12345-1', 'GTM-ABC123', 'G-12"34'] as $invalid) {
            $this->actingAs($owner)
                ->from(route('settings.integrations'))
                ->put(route('settings.integrations.google-analytics.update'), [
                    'google_analytics_measurement_id' => $invalid,
                ])
                ->assertRedirect(route('settings.integrations'))
                ->assertSessionHasErrors('google_analytics_measurement_id');
        }

        $this->assertNull($this->gymOf($owner)->getSetting(GoogleAnalyticsTag::GYM_MEASUREMENT_ID_SETTING));
    }

    public function test_saving_an_empty_id_removes_the_tag(): void
    {
        $owner = $this->createOwner([
            'integrations' => ['google_analytics' => ['measurement_id' => 'G-AB12CD34EF']],
        ]);

        $this->actingAs($owner)
            ->put(route('settings.integrations.google-analytics.update'), [
                'google_analytics_measurement_id' => '',
            ])
            ->assertRedirect(route('settings.integrations'))
            ->assertSessionHas('success', 'The Google Analytics tag is removed from your website.');

        $this->assertNull($this->gymOf($owner)->getSetting(GoogleAnalyticsTag::GYM_MEASUREMENT_ID_SETTING));
    }

    public function test_staff_who_cannot_manage_the_gym_cannot_change_the_tag(): void
    {
        $owner = $this->createOwner();
        $frontDesk = User::factory()->frontDesk()->create([
            'gym_id' => $owner->gym_id,
            'approved_at' => now(),
        ]);

        $this->actingAs($frontDesk)
            ->put(route('settings.integrations.google-analytics.update'), [
                'google_analytics_measurement_id' => 'G-AB12CD34EF',
            ])
            ->assertForbidden();

        $this->assertNull($this->gymOf($owner)->getSetting(GoogleAnalyticsTag::GYM_MEASUREMENT_ID_SETTING));
    }

    public function test_integrations_page_says_whether_the_tag_is_loading(): void
    {
        $unset = $this->createOwner();
        $this->assertCardStatus($unset, 'Not set up', '');

        $unpublished = $this->createOwner([
            'integrations' => ['google_analytics' => ['measurement_id' => 'G-AB12CD34EF']],
            'website' => ['status' => 'draft'],
        ]);
        $card = $this->assertCardStatus($unpublished, 'Not loading', "Your website isn't published yet. The tag starts loading when you publish it.");
        $this->assertSame(route('settings.website'), $card['websiteUrl']);
        $this->assertSame('G-AB12CD34EF', $card['form']['measurementId']);

        $published = $this->createOwner([
            'integrations' => ['google_analytics' => ['measurement_id' => 'G-AB12CD34EF']],
            'website' => ['status' => 'published'],
        ]);
        $this->assertCardStatus($published, 'On your website', '');

        $noWebsite = $this->createOwner([
            'integrations' => ['google_analytics' => ['measurement_id' => 'G-AB12CD34EF']],
            'website' => ['status' => 'published'],
        ], websiteFeature: false);
        $this->assertCardStatus($noWebsite, 'Not loading', "Your package doesn't include the website module, so there are no pages for the tag to load on.");
    }

    /**
     * @return array<string, mixed>
     */
    private function assertCardStatus(User $owner, string $statusLabel, string $notice): array
    {
        $response = $this->actingAs($owner)->get(route('settings.integrations'));
        $response->assertOk();

        $this->assertSame(1, preg_match(
            '/<script[^>]*id="settings-integrations-props"[^>]*>(.*?)<\/script>/s',
            (string) $response->getContent(),
            $matches
        ));
        $card = json_decode(trim($matches[1]), true)['googleAnalytics'] ?? null;

        $this->assertIsArray($card);
        $this->assertSame($statusLabel, $card['statusLabel']);
        $this->assertSame($notice, $card['notice']);
        $this->assertSame(route('settings.integrations.google-analytics.update'), $card['form']['action']);

        return $card;
    }

    private function gymOf(User $owner): Gym
    {
        return Gym::query()->findOrFail($owner->gym_id);
    }

    /**
     * @param  array<string, mixed>  $gymSettings
     */
    private function createOwner(array $gymSettings = [], bool $websiteFeature = true): User
    {
        $package = GymPackage::query()->create([
            'code' => 'ga-settings-'.fake()->unique()->bothify('??##??'),
            'name' => 'Analytics Settings Package',
            'description' => 'Analytics Settings Package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => $websiteFeature],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => array_replace_recursive([
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ], $gymSettings),
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
