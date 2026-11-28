<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SettingsGeneralPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_payload_carries_the_gyms_own_details_and_stored_preferences(): void
    {
        [$gym, $owner] = $this->createGymAndOwner([
            'name' => 'Iron Paradise Fitness',
            'email' => 'info@ironparadise.gym',
            'phone' => '+44 7700 900123',
            'city' => 'Birmingham',
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'opening_hours' => [
                'monday' => ['open' => '05:30', 'close' => '23:00', 'closed' => false],
                'sunday' => ['open' => '09:00', 'close' => '16:00', 'closed' => true],
            ],
            'settings' => [
                'general' => [
                    'open_24_hours' => true,
                    'social' => ['instagram' => 'instagram.com/ironparadisefitness'],
                    'preferences' => ['date_format' => 'd/m/Y', 'time_format' => '12', 'week_starts_on' => 'sunday'],
                    'member_ids' => ['auto_generate' => true, 'prefix' => 'IPF', 'next_number' => 10256],
                ],
            ],
        ]);

        $payload = $this->payload($this->actingAs($owner)->get(route('settings.gym'))->assertOk());

        $this->assertTrue($payload['canEdit']);
        $this->assertSame('Iron Paradise Fitness', $payload['form']['name']);
        $this->assertSame('info@ironparadise.gym', $payload['form']['email']);
        $this->assertSame('Birmingham', $payload['form']['city']);
        $this->assertSame('GB', $payload['form']['country']);

        $this->assertSame('05:30', $payload['form']['opening_hours']['monday']['open']);
        $this->assertTrue($payload['form']['opening_hours']['sunday']['closed']);
        // A day the gym never filled in still comes back with a usable default.
        $this->assertSame('06:00', $payload['form']['opening_hours']['wednesday']['open']);

        $this->assertTrue($payload['form']['open_24_hours']);
        $this->assertSame('instagram.com/ironparadisefitness', $payload['form']['social']['instagram']);
        $this->assertSame('', $payload['form']['social']['tiktok']);
        $this->assertSame('d/m/Y', $payload['form']['preferences']['date_format']);
        $this->assertSame('12', $payload['form']['preferences']['time_format']);
        $this->assertSame('sunday', $payload['form']['preferences']['week_starts_on']);
        $this->assertSame(10256, $payload['form']['member_ids']['next_number']);

        $this->assertSame($gym->id, $payload['gym']['id']);
        $this->assertSame(route('settings.gym.update'), $payload['routes']['update']);
        $this->assertSame(route('settings.gym.reset'), $payload['routes']['reset']);
    }

    public function test_an_older_regional_locale_loads_as_a_language_the_picker_offers(): void
    {
        // `gyms.locale` defaults to en_GB, which is not a shipped locale. The
        // picker showed "English" while the form still posted en_GB, so every
        // save failed with "The selected locale is invalid."
        [, $owner] = $this->createGymAndOwner(['locale' => 'en_GB']);

        $payload = $this->payload($this->actingAs($owner)->get(route('settings.gym'))->assertOk());

        $this->assertSame('en', $payload['form']['locale']);
        $this->assertContains('en', array_column($payload['options']['locales'], 'value'));

        $this->actingAs($owner)
            ->putJson(route('settings.gym.update'), $this->validForm(['locale' => $payload['form']['locale']]))
            ->assertOk();
    }

    public function test_the_sidebar_carries_the_light_logo_for_dark_mode_only_when_the_gym_has_one(): void
    {
        [$gym, $owner] = $this->createGymAndOwner(['logo_path' => 'gyms/1/club-dark.png']);

        $html = (string) $this->actingAs($owner)->get(route('settings.gym'))->assertOk()->getContent();

        // The class names also appear in the layout's CSS, so look for the image markup.
        $this->assertStringContainsString(route('gyms.logo', $gym), $html);
        $this->assertStringNotContainsString('sidebar-gym-logo sidebar-gym-logo-for-dark', $html);
        $this->assertStringNotContainsString(route('gyms.logo.light', $gym), $html);

        $gym->forceFill(['logo_light_path' => "gyms/{$gym->id}/club-light.png"])->save();

        // A fresh owner, as a real request has: the old one still holds the gym it loaded above.
        $html = (string) $this->actingAs($owner->fresh())->get(route('settings.gym'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/class="[^"]*sidebar-gym-logo-for-light[^"]*"/', $html);
        $this->assertStringContainsString('sidebar-gym-logo sidebar-gym-logo-for-dark', $html);
        $this->assertStringContainsString(route('gyms.logo.light', $gym), $html);
    }

    public function test_every_tab_points_at_a_real_settings_page(): void
    {
        [, $owner] = $this->createGymAndOwner();

        $payload = $this->payload($this->actingAs($owner)->get(route('settings.gym'))->assertOk());
        $tabs = array_column($payload['tabs'], 'href', 'key');

        $this->assertSame(route('settings.index'), $tabs['overview']);
        $this->assertSame(route('settings.gym'), $tabs['general']);
        $this->assertSame(route('settings.payments'), $tabs['billing']);
        $this->assertSame(route('settings.notifications'), $tabs['notifications']);
        $this->assertSame(route('settings.access'), $tabs['access']);
        $this->assertSame(route('settings.localization'), $tabs['localization']);
        $this->assertSame(route('settings.integrations'), $tabs['system']);
        $this->assertSame(route('settings.database-cleanup'), $tabs['data']);
    }

    public function test_saving_stores_social_links_preferences_and_member_id_numbering(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        $response = $this->actingAs($owner)
            ->putJson(route('settings.gym.update'), $this->validForm([
                'open_24_hours' => '1',
                'social' => [
                    'facebook' => 'facebook.com/ironparadisefitness',
                    'instagram' => 'instagram.com/ironparadisefitness',
                ],
                'preferences' => [
                    'date_format' => 'Y-m-d',
                    'time_format' => '12',
                    'week_starts_on' => 'sunday',
                ],
                'member_ids' => [
                    'auto_generate' => '1',
                    'prefix' => 'ipf',
                    'next_number' => '10256',
                ],
            ]));

        $response->assertOk();
        $response->assertJsonPath('settings.form.member_ids.prefix', 'IPF');

        $general = data_get($gym->fresh()->settings, 'general');

        $this->assertTrue($general['open_24_hours']);
        $this->assertSame('facebook.com/ironparadisefitness', $general['social']['facebook']);
        $this->assertSame('', $general['social']['youtube']);
        $this->assertSame('Y-m-d', $general['preferences']['date_format']);
        $this->assertSame('sunday', $general['preferences']['week_starts_on']);
        $this->assertTrue($general['member_ids']['auto_generate']);
        $this->assertSame('IPF', $general['member_ids']['prefix']);
        $this->assertSame(10256, $general['member_ids']['next_number']);
    }

    public function test_saving_rejects_a_prefix_with_punctuation(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        $this->actingAs($owner)
            ->putJson(route('settings.gym.update'), $this->validForm([
                'member_ids' => ['auto_generate' => '1', 'prefix' => 'IPF/', 'next_number' => '5'],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('member_ids.prefix');

        $this->assertNull(data_get($gym->fresh()->settings, 'general.member_ids.prefix'));
    }

    public function test_a_partial_update_leaves_the_other_preference_groups_alone(): void
    {
        [$gym, $owner] = $this->createGymAndOwner([
            'settings' => [
                'general' => [
                    'social' => ['facebook' => 'facebook.com/ironparadisefitness'],
                    'member_ids' => ['auto_generate' => true, 'prefix' => 'IPF', 'next_number' => 42],
                ],
            ],
        ]);

        // The form on the logo-only path posts no social or member ID fields.
        $this->actingAs($owner)
            ->put(route('settings.gym.update'), $this->validForm())
            ->assertRedirect();

        $general = data_get($gym->fresh()->settings, 'general');

        $this->assertSame('facebook.com/ironparadisefitness', $general['social']['facebook']);
        $this->assertTrue($general['member_ids']['auto_generate']);
        $this->assertSame(42, $general['member_ids']['next_number']);
    }

    public function test_reset_restores_the_defaults_without_touching_the_gyms_details(): void
    {
        [$gym, $owner] = $this->createGymAndOwner([
            'name' => 'Iron Paradise Fitness',
            'opening_hours' => ['monday' => ['open' => '04:00', 'close' => '23:30', 'closed' => false]],
            'settings' => [
                'general' => [
                    'open_24_hours' => true,
                    'social' => ['facebook' => 'facebook.com/ironparadisefitness'],
                    'member_ids' => ['auto_generate' => true, 'prefix' => 'IPF', 'next_number' => 500],
                ],
            ],
        ]);

        $this->actingAs($owner)->postJson(route('settings.gym.reset'))->assertOk();

        $gym = $gym->fresh();
        $general = data_get($gym->settings, 'general');

        $this->assertSame('Iron Paradise Fitness', $gym->name);
        $this->assertFalse($general['open_24_hours']);
        $this->assertSame('', $general['social']['facebook']);
        $this->assertFalse($general['member_ids']['auto_generate']);
        $this->assertSame(1, $general['member_ids']['next_number']);
        $this->assertSame('06:00', $gym->opening_hours['monday']['open']);
    }

    public function test_a_member_gets_the_next_number_in_the_gyms_sequence(): void
    {
        [$gym] = $this->createGymAndOwner([
            'settings' => [
                'general' => [
                    'member_ids' => ['auto_generate' => true, 'prefix' => 'IPF', 'next_number' => 10256],
                ],
            ],
        ]);

        $first = User::factory()->create(['gym_id' => $gym->id, 'role' => User::ROLE_MEMBER]);
        $second = User::factory()->create(['gym_id' => $gym->id, 'role' => User::ROLE_MEMBER]);

        $this->assertSame('IPF10256', $first->member_number);
        $this->assertSame('IPF10257', $second->member_number);
        $this->assertSame(10258, data_get($gym->fresh()->settings, 'general.member_ids.next_number'));
    }

    public function test_a_member_keeps_the_random_number_when_numbering_is_off(): void
    {
        [$gym] = $this->createGymAndOwner();

        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => User::ROLE_MEMBER]);

        $this->assertMatchesRegularExpression('/^MEM\d{6}[A-Z0-9]{4}$/', (string) $member->member_number);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validForm(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Iron Paradise Fitness',
            'email' => 'info@ironparadise.gym',
            'phone' => '+44 7700 900123',
            'website' => 'https://www.ironparadise.gym',
            'address_line_1' => '123 Paradise Street',
            'address_line_2' => '',
            'city' => 'Birmingham',
            'postcode' => 'B11 1AA',
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'locale' => 'en',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(TestResponse $response): array
    {
        $html = $response->getContent();

        $this->assertMatchesRegularExpression(
            '/id="settings-general-props"[^>]*>(.*?)<\/script>/s',
            (string) $html
        );

        preg_match('/id="settings-general-props"[^>]*>(.*?)<\/script>/s', (string) $html, $matches);

        return json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: Gym, 1: User}
     */
    private function createGymAndOwner(array $attributes = []): array
    {
        $gym = Gym::factory()->create(array_merge([
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'locale' => 'en',
            'country' => 'GB',
        ], $attributes));

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        return [$gym, $owner];
    }
}
