<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SettingsLocalizationPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_payload_carries_the_gyms_stored_values(): void
    {
        [, $owner] = $this->createGymAndOwner([
            'locale' => 'es',
            'timezone' => 'Europe/Madrid',
            'currency' => 'EUR',
            'settings' => [
                'general' => [
                    'preferences' => ['date_format' => 'd/m/Y', 'time_format' => '12', 'week_starts_on' => 'sunday'],
                ],
                'localization' => [
                    'languages' => ['es' => true, 'en' => true, 'fr' => false],
                    'numbers' => ['decimal_separator' => 'comma', 'thousands_separator' => 'dot'],
                ],
            ],
        ]);

        $payload = $this->payload($this->actingAs($owner)->get(route('settings.localization'))->assertOk());

        $this->assertTrue($payload['canEdit']);
        $this->assertSame('es', $payload['form']['locale']);
        $this->assertSame('Europe/Madrid', $payload['form']['timezone']);
        $this->assertSame('EUR', $payload['form']['currency']);
        $this->assertSame('d/m/Y', $payload['form']['preferences']['date_format']);
        $this->assertSame('comma', $payload['form']['numbers']['decimal_separator']);
        $this->assertSame('dot', $payload['form']['numbers']['thousands_separator']);

        // The default language leads the list; the disabled one keeps its state.
        $this->assertSame('es', $payload['form']['languages'][0]['code']);
        $languages = array_column($payload['form']['languages'], 'enabled', 'code');
        $this->assertTrue($languages['en']);
        $this->assertFalse($languages['fr']);

        $this->assertSame(route('settings.localization.update'), $payload['routes']['update']);
    }

    public function test_an_untouched_gym_offers_every_platform_language(): void
    {
        [, $owner] = $this->createGymAndOwner();

        $payload = $this->payload($this->actingAs($owner)->get(route('settings.localization'))->assertOk());

        $supported = config('localization.supported_locales', ['en']);
        $this->assertCount(count($supported), $payload['form']['languages']);

        foreach ($payload['form']['languages'] as $language) {
            $this->assertTrue($language['enabled']);
        }
    }

    public function test_a_legacy_locale_code_folds_onto_a_supported_language(): void
    {
        // Older gyms hold codes like en_GB, which the platform never shipped.
        [, $owner] = $this->createGymAndOwner(['locale' => 'en_GB']);

        $payload = $this->payload($this->actingAs($owner)->get(route('settings.localization'))->assertOk());

        $this->assertSame('en', $payload['form']['locale']);
    }

    public function test_every_tab_points_at_a_real_settings_page(): void
    {
        [, $owner] = $this->createGymAndOwner();

        $payload = $this->payload($this->actingAs($owner)->get(route('settings.localization'))->assertOk());
        $tabs = array_column($payload['tabs'], 'href', 'key');

        $this->assertSame(route('settings.index'), $tabs['overview']);
        $this->assertSame(route('settings.gym'), $tabs['general']);
        $this->assertSame(route('settings.payments'), $tabs['billing']);
        $this->assertSame(route('settings.notifications'), $tabs['notifications']);
        $this->assertSame(route('settings.access'), $tabs['access']);
        $this->assertSame(route('settings.localization'), $tabs['localization']);
        $this->assertSame(route('settings.integrations'), $tabs['system']);
        $this->assertSame(route('settings.database-cleanup'), $tabs['data']);

        $current = array_column($payload['tabs'], 'current', 'key');
        $this->assertTrue($current['localization']);
    }

    public function test_saving_stores_columns_shared_preferences_and_localization_settings(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        $response = $this->actingAs($owner)
            ->putJson(route('settings.localization.update'), $this->validForm([
                'locale' => 'fr',
                'timezone' => 'Europe/Paris',
                'currency' => 'EUR',
                'preferences' => ['date_format' => 'Y-m-d', 'time_format' => '12', 'week_starts_on' => 'sunday'],
                'numbers' => ['decimal_separator' => 'comma', 'thousands_separator' => 'space'],
                'languages' => [
                    // The default arrives disabled; the server must correct it.
                    ['code' => 'fr', 'enabled' => false],
                    ['code' => 'en', 'enabled' => true],
                    ['code' => 'de', 'enabled' => false],
                ],
            ]));

        $response->assertOk();
        $response->assertJsonPath('settings.form.locale', 'fr');

        $gym = $gym->fresh();

        $this->assertSame('fr', $gym->locale);
        $this->assertSame('Europe/Paris', $gym->timezone);
        $this->assertSame('EUR', $gym->currency);

        $this->assertSame('Y-m-d', data_get($gym->settings, 'general.preferences.date_format'));
        $this->assertSame('sunday', data_get($gym->settings, 'general.preferences.week_starts_on'));

        $languages = data_get($gym->settings, 'localization.languages');
        $this->assertTrue($languages['fr']);
        $this->assertTrue($languages['en']);
        $this->assertFalse($languages['de']);

        $this->assertSame('comma', data_get($gym->settings, 'localization.numbers.decimal_separator'));
        $this->assertSame('space', data_get($gym->settings, 'localization.numbers.thousands_separator'));
    }

    public function test_saving_rejects_matching_decimal_and_thousands_separators(): void
    {
        [, $owner] = $this->createGymAndOwner();

        $this->actingAs($owner)
            ->putJson(route('settings.localization.update'), $this->validForm([
                'numbers' => ['decimal_separator' => 'dot', 'thousands_separator' => 'dot'],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('numbers.thousands_separator');
    }

    public function test_saving_rejects_a_language_the_platform_does_not_ship(): void
    {
        [, $owner] = $this->createGymAndOwner();

        $this->actingAs($owner)
            ->putJson(route('settings.localization.update'), $this->validForm([
                'languages' => [['code' => 'xx', 'enabled' => true]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('languages.0.code');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validForm(array $overrides = []): array
    {
        return array_merge([
            'locale' => 'en',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'preferences' => ['date_format' => 'j M Y', 'time_format' => '24', 'week_starts_on' => 'monday'],
            'numbers' => ['decimal_separator' => 'dot', 'thousands_separator' => 'comma'],
            'languages' => [['code' => 'en', 'enabled' => true]],
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(TestResponse $response): array
    {
        $html = $response->getContent();

        $this->assertMatchesRegularExpression(
            '/id="settings-localization-props"[^>]*>(.*?)<\/script>/s',
            (string) $html
        );

        preg_match('/id="settings-localization-props"[^>]*>(.*?)<\/script>/s', (string) $html, $matches);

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
