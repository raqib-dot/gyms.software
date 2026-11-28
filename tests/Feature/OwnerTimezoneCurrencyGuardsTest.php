<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The owner's General and Localization pages edit the same time zone and
 * currency columns as the admin gym form. Both must refuse made-up values,
 * and neither may force an owner to change an older odd value just to save.
 */
class OwnerTimezoneCurrencyGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_made_up_currencies_and_time_zones_are_refused_on_both_pages(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        foreach ([
            [route('settings.gym.update'), $this->generalForm(...)],
            [route('settings.localization.update'), $this->localizationForm(...)],
        ] as [$url, $form]) {
            foreach ([['currency' => 'ZZZ'], ['currency' => '123'], ['timezone' => 'Mars/Olympus']] as $bad) {
                $this->actingAs($owner)
                    ->putJson($url, $form($bad))
                    ->assertStatus(422)
                    ->assertJsonValidationErrors(array_keys($bad));
            }
        }

        $gym->refresh();
        $this->assertSame('GBP', $gym->currency);
        $this->assertSame('Europe/London', $gym->timezone);

        $this->actingAs($owner)
            ->putJson(route('settings.localization.update'), $this->localizationForm([
                'currency' => 'EUR',
                'timezone' => 'Europe/Paris',
            ]))
            ->assertOk();

        $gym->refresh();
        $this->assertSame('EUR', $gym->currency);
        $this->assertSame('Europe/Paris', $gym->timezone);
    }

    public function test_a_gym_already_holding_odd_values_can_still_save_both_pages(): void
    {
        // Rows written before the check keep working, so an owner is never
        // pushed into changing currency just to fix an address.
        [$gym, $owner] = $this->createGymAndOwner([
            'currency' => 'ZZZ',
            'timezone' => 'Mars/Olympus',
        ]);

        $this->actingAs($owner)
            ->putJson(route('settings.gym.update'), $this->generalForm([
                'currency' => 'ZZZ',
                'timezone' => 'Mars/Olympus',
                'city' => 'Leeds',
            ]))
            ->assertOk();

        $this->actingAs($owner)
            ->putJson(route('settings.localization.update'), $this->localizationForm([
                'currency' => 'ZZZ',
                'timezone' => 'Mars/Olympus',
            ]))
            ->assertOk();

        $gym->refresh();
        $this->assertSame('Leeds', $gym->city);
        $this->assertSame('ZZZ', $gym->currency);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function generalForm(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Iron Paradise Fitness',
            'email' => 'info@ironparadise.gym',
            'phone' => '+44 7700 900123',
            'address_line_1' => '123 Paradise Street',
            'city' => 'Birmingham',
            'postcode' => 'B11 1AA',
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'locale' => 'en',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function localizationForm(array $overrides = []): array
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
