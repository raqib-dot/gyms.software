<?php

namespace Tests\Concerns;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\User;

/**
 * A connected gym, its owner, and one member on a GoCardless mandate, for
 * the staff GoCardless member console tests.
 */
trait CreatesGoCardlessMemberProfiles
{
    /**
     * @param array<string, mixed> $profileOverrides
     * @return array{0: User, 1: MemberBillingProfile}
     */
    protected function createGoCardlessMember(array $profileOverrides = []): array
    {
        $package = GymPackage::query()->create([
            'code' => 'gocardless-member-'.strtolower(fake()->unique()->bothify('????##')),
            'name' => 'GoCardless Console Package',
            'description' => 'Billing-enabled package for console tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 79,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'is_active' => true,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Olivia Owner',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'name' => 'Jordan Rivers',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $profile = MemberBillingProfile::query()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_'.$member->id,
            'provider_mandate_id' => 'MD_'.$member->id,
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'action_required' => false,
        ], $profileOverrides));

        return [$owner, $profile];
    }
}
