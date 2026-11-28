<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MinimumAgeForMembershipTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function kiosk_member_registration_rejects_underage_date_of_birth(): void
    {
        $minAgeYears = (int) config('kiosk.min_member_age_years', 16);

        $package = GymPackage::query()->create([
            'code' => 'test',
            'name' => 'Test package',
            'description' => 'Test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'features' => [
                'kiosk' => true,
                // Keep fingerprint off so kiosk registration doesn’t require fingerprint_data.
                'fingerprint' => false,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            // Free plan so MembershipService doesn't attempt direct-debit setup.
            'price' => 0,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        $underageDob = now()->subYears($minAgeYears - 1)->toDateString();

        $payload = [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane.doe@example.com',
            'phone' => '+447700900000',
            'date_of_birth' => $underageDob,
            'emergency_contact_name' => 'John Doe',
            'emergency_contact_phone' => '+447700900001',
            'marketing_consent' => false,
            'waiver_accepted' => true,
            'membership_plan_id' => $plan->id,
            'photo_data' => 'data:image/jpeg;base64,' . base64_encode('fake-image-bytes'),
        ];

        $resp = $this->postJson("/api/kiosk/{$token}/register/member", $payload, ['X-Kiosk-Secret' => $secret]);

        $resp->assertStatus(422);
        $resp->assertJsonValidationErrors(['date_of_birth']);
        $resp->assertJsonFragment([
            'Minimum age to use the gym is ' . $minAgeYears . '.',
        ]);
    }

    #[Test]
    public function pos_membership_sale_rejects_underage_member_before_payment(): void
    {
        $minAgeYears = (int) config('kiosk.min_member_age_years', 16);

        $package = GymPackage::query()->create([
            'code' => 'underage-pos-' . uniqid(),
            'name' => 'Underage POS package',
            'description' => 'Underage POS package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'features' => [
                'kiosk' => true,
                'epos' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'date_of_birth' => now()->subYears($minAgeYears - 1)->toDateString(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 50,
            'is_active' => true,
            'is_visible' => true,
        ]);
        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $staff->id,
        ]);

        $this->actingAs($staff);

        $response = $this->postJson('/api/kiosk/' . (string) $posLink->token() . '/pos/transactions', [
            'customer_id' => $member->id,
            'items' => [
                [
                    'name' => 'Membership - ' . $plan->name,
                    'item_type' => 'membership',
                    'membership_plan_id' => $plan->id,
                    'quantity' => 1,
                    'unit_price' => 50.00,
                    'tax_rate' => 0,
                ],
            ],
            'payment_method' => 'cash',
            'amount_tendered' => 50.00,
        ], [
            'X-Kiosk-Secret' => (string) $posLink->secret(),
        ]);

        $response->assertStatus(400);
        $response->assertJson([
            'success' => false,
        ]);
        $response->assertJsonFragment([
            'message' => "Minimum age to use the gym is {$minAgeYears}. Membership cannot be created for under-{$minAgeYears}s.",
        ]);

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('memberships', 0);
    }

    #[Test]
    public function staff_membership_creation_rejects_underage_member_before_redirecting_to_pos(): void
    {
        $minAgeYears = (int) config('kiosk.min_member_age_years', 16);

        $package = GymPackage::query()->create([
            'code' => 'underage-create-' . uniqid(),
            'name' => 'Underage create package',
            'description' => 'Underage create package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'features' => [
                'kiosk' => true,
                'epos' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'date_of_birth' => now()->subYears($minAgeYears - 1)->toDateString(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner);

        $resp = $this->from(route('memberships.create'))->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'card',
        ]);

        $resp->assertRedirect(route('memberships.create'));
        $resp->assertSessionHas('error', "Minimum age to use the gym is {$minAgeYears}. Membership cannot be created for under-{$minAgeYears}s.");

        $this->assertDatabaseCount('memberships', 0);
    }

    #[Test]
    public function kiosk_card_reader_refuses_a_member_one_day_short_of_the_minimum_age_before_any_payment(): void
    {
        $minAgeYears = (int) config('kiosk.min_member_age_years', 16);
        [$token, $secret, $plan] = $this->paidRegistrationKiosk();

        $resp = $this->postJson("/api/kiosk/{$token}/card-reader/payments", [
            'purpose' => 'registration',
            'membership_plan_id' => $plan->id,
            'name' => 'Jane Doe',
            'email' => 'jane.doe@example.com',
        ] + $this->registrationDetails([
            // Sixteen later this year: the year alone looks old enough.
            'date_of_birth' => now()->subYears($minAgeYears)->addDay()->toDateString(),
        ]), ['X-Kiosk-Secret' => $secret]);

        $resp->assertStatus(422);
        $resp->assertJsonValidationErrors(['date_of_birth']);
        $resp->assertJsonFragment(["Minimum age to use the gym is {$minAgeYears}."]);
    }

    #[Test]
    public function kiosk_card_payment_session_refuses_details_the_registration_would_reject(): void
    {
        $minAgeYears = (int) config('kiosk.min_member_age_years', 16);
        [$token, $secret, $plan] = $this->paidRegistrationKiosk();

        $resp = $this->postJson("/api/kiosk/{$token}/register/member/payment-session", [
            'provider' => 'card_present',
            'membership_plan_id' => $plan->id,
            'email' => 'jane.doe@example.com',
        ] + $this->registrationDetails([
            'date_of_birth' => now()->subYears($minAgeYears)->addDay()->toDateString(),
            'phone' => str_repeat('7', 21),
        ]), ['X-Kiosk-Secret' => $secret]);

        $resp->assertStatus(422);
        $resp->assertJsonValidationErrors(['date_of_birth', 'phone']);
        $resp->assertJsonFragment(["Minimum age to use the gym is {$minAgeYears}."]);
    }

    #[Test]
    public function kiosk_payment_start_accepts_a_sixteenth_birthday_today_and_requests_without_details(): void
    {
        $minAgeYears = (int) config('kiosk.min_member_age_years', 16);
        [$token, $secret, $plan] = $this->paidRegistrationKiosk();

        // No reader and no card provider at this gym, so both stop further on,
        // but not on the member's details.
        $onBirthday = $this->postJson("/api/kiosk/{$token}/card-reader/payments", [
            'purpose' => 'registration',
            'membership_plan_id' => $plan->id,
        ] + $this->registrationDetails([
            'date_of_birth' => now()->subYears($minAgeYears)->toDateString(),
        ]), ['X-Kiosk-Secret' => $secret]);
        $onBirthday->assertStatus(422);
        $onBirthday->assertJsonMissingPath('errors');

        // A screen loaded before this check existed sends none of the details.
        $olderScreen = $this->postJson("/api/kiosk/{$token}/register/member/payment-session", [
            'provider' => 'card_present',
            'membership_plan_id' => $plan->id,
        ], ['X-Kiosk-Secret' => $secret]);
        $olderScreen->assertStatus(422);
        $olderScreen->assertJsonMissingPath('errors');
    }

    /**
     * @return array{0: string, 1: string, 2: MembershipPlan}
     */
    private function paidRegistrationKiosk(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'underage-pay-' . uniqid(),
            'name' => 'Underage payment package',
            'description' => 'Underage payment package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'features' => [
                'kiosk' => true,
                'fingerprint' => false,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 25,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
        ]);

        return [$link->token(), (string) $link->secret(), $plan];
    }

    private function registrationDetails(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'address_line_1' => '',
            'address_line_2' => '',
            'city' => '',
            'county' => '',
            'postcode' => '',
            'country' => 'United Kingdom',
            'emergency_contact_name' => 'John Doe',
            'emergency_contact_phone' => '+447700900001',
        ], $overrides);
    }
}
