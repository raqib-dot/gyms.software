<?php

namespace Tests\Feature;

use App\Mail\MembershipActivatedMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use App\Services\TenantMigrationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class OwnerOnboardingStripeSubscriptionProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_onboarding_complete_provisions_stripe_subscription_once_for_signup_checkout_owner(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        $package = GymPackage::query()->create([
            'code' => 'growth',
            'name' => 'Growth',
            'description' => 'Growth package',
            'display_order' => 2,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 59.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth_5999',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_signup_123',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'selected_package_id' => $package->id,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
            'stripe_payment_method_id' => 'pm_signup_123',
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_signup',
            'secret' => 'sk_test_signup',
            'webhook_secret' => 'whsec_test_signup',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $trialEndsAt = now()->addDays(14)->timestamp;

        $this->expectPaymentMethodPreparedForSubscription('pm_signup_123', 'cus_signup_123');

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload) use ($package): bool {
                $itemPrice = data_get($payload, 'items.0.price');

                return ($payload['customer'] ?? null) === 'cus_signup_123'
                    && ($payload['default_payment_method'] ?? null) === 'pm_signup_123'
                    && (int) ($payload['trial_period_days'] ?? 0) === 14
                    && $itemPrice === $package->stripe_price_id;
            }))
            ->andReturn((object) [
                'id' => 'sub_signup_123',
                'status' => 'trialing',
                'current_period_end' => $trialEndsAt,
            ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::type(Gym::class));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('dashboard'));

        $gym->refresh();
        $owner->refresh();

        $this->assertSame('sub_signup_123', (string) $gym->stripe_subscription_id);
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE_TRIAL, (string) $owner->account_status);
        $this->assertNotNull($owner->onboarding_completed_at);
    }

    public function test_onboarding_complete_preserves_existing_trial_end_date_and_current_plan_access(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        $package = GymPackage::query()->create([
            'code' => 'private-growth',
            'name' => 'Private Growth',
            'description' => 'Private trial package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 99.00,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_private_growth_9900',
            'features' => [],
            'limits' => [],
        ]);
        $billingStartsAt = Carbon::parse('2026-11-14 10:00:00');

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_private_trial_complete',
            'stripe_subscription_id' => 'sub_private_trial_complete',
            'subscription_status' => 'trial',
            'trial_ends_at' => $billingStartsAt,
            'subscription_ends_at' => $billingStartsAt,
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::type(Gym::class));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('success', 'Onboarding complete. Your trial is now active until November 14, 2026.');

        $gym->refresh();
        $owner->refresh();

        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE_TRIAL, (string) $gym->subscription_status);
        $this->assertSame($billingStartsAt->toDateString(), $gym->trial_ends_at->toDateString());
        $this->assertSame($gym->trial_ends_at->toDateTimeString(), $gym->subscription_ends_at->toDateTimeString());
        $this->assertFalse($gym->isNoCurrentPlan());
        $this->assertNotNull($owner->onboarding_completed_at);

        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('No active paid plan');
    }

    public function test_onboarding_complete_enables_selected_registration_addons_after_subscription_is_created(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        $package = GymPackage::query()->create([
            'code' => 'starter',
            'name' => 'Starter',
            'description' => 'Starter package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 149.00,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_starter_14900',
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 2,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_signup_addons_123',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'selected_package_id' => $package->id,
                    'selected_addons' => [
                        [
                            'key' => PackageAddonConfigService::EXTRA_KIOSK,
                            'quantity' => 3,
                        ],
                        [
                            'key' => PackageAddonConfigService::POS,
                            'quantity' => 1,
                        ],
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
            'stripe_payment_method_id' => 'pm_signup_addons_123',
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_signup',
            'secret' => 'sk_test_signup',
            'webhook_secret' => 'whsec_test_signup',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $trialEndsAt = now()->addDays(14)->timestamp;

        $this->expectPaymentMethodPreparedForSubscription('pm_signup_addons_123', 'cus_signup_addons_123');

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('create')
            ->once()
            ->andReturn((object) [
                'id' => 'sub_signup_addons_123',
                'status' => 'trialing',
                'current_period_end' => $trialEndsAt,
            ]);

        $addonBilling = Mockery::mock(PackageAddonBillingService::class);
        $addonBilling->shouldReceive('enable')
            ->once()
            ->with(Mockery::type(Gym::class), PackageAddonConfigService::EXTRA_KIOSK, 3)
            ->andReturn(new GymPackageAddon);
        $addonBilling->shouldReceive('enable')
            ->once()
            ->with(Mockery::type(Gym::class), PackageAddonConfigService::POS, 1)
            ->andReturn(new GymPackageAddon);
        $this->app->instance(PackageAddonBillingService::class, $addonBilling);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::type(Gym::class));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('dashboard'));
    }

    public function test_onboarding_complete_reconciles_active_signup_addons_when_entitlement_rows_are_missing(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        // Not Starter: Starter includes QR access, and a signup pick the plan
        // already includes is never switched on as a paid add-on.
        $package = GymPackage::query()->create([
            'code' => 'signup-addons-basic',
            'name' => 'Basic',
            'description' => 'Package without QR access',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 149.00,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_starter_14900',
            'features' => [
                'kiosk' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_existing_signup_addons',
            'stripe_subscription_id' => 'sub_existing_signup_addons',
            'subscription_status' => 'trial',
            'subscription_ends_at' => now()->addDays(12),
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'selected_package_id' => $package->id,
                    'selected_addons' => [
                        [
                            'key' => PackageAddonConfigService::EXTRA_KIOSK,
                            'quantity' => 2,
                        ],
                        [
                            'key' => PackageAddonConfigService::QR_ACCESS,
                            'quantity' => 1,
                        ],
                        [
                            'key' => PackageAddonConfigService::FINGERPRINT_ACCESS,
                            'quantity' => 1,
                        ],
                    ],
                    'package_addons' => [
                        'status' => 'active',
                        'activated_at' => now()->subMinute()->toIso8601String(),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
            'stripe_payment_method_id' => 'pm_existing_signup_addons',
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::type(Gym::class));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'unit_amount_pence' => 1900,
        ]);
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::QR_ACCESS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 1600,
        ]);
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::FINGERPRINT_ACCESS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 1600,
        ]);
    }

    public function test_onboarding_complete_keeps_a_plan_stripe_already_charges_for(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        $package = $this->paidPackage('late-finish-growth');

        // The trial ran out while the wizard sat unfinished and Stripe took
        // the first payment, so the webhook already stored an active plan.
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_late_finish',
            'stripe_subscription_id' => 'sub_late_finish',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'subscription_ends_at' => now()->addDays(20),
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);
        // Read as a Unix time: the request switches the connection to the
        // gym's timezone, which shifts how a TIMESTAMP column reads back.
        $storedPeriodEnd = fn (): int => (int) DB::table('gyms')->where('id', $gym->id)
            ->selectRaw('UNIX_TIMESTAMP(subscription_ends_at) as ends_at')->value('ends_at');
        $periodEndsAt = $storedPeriodEnd();
        $owner = $this->onboardingOwner($gym);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::on(
            fn (Gym $synced): bool => (string) $synced->subscription_status === 'active'
        ));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('success', 'Onboarding complete.');

        $gym->refresh();
        $owner->refresh();

        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertNull($gym->trial_ends_at);
        $this->assertSame($periodEndsAt, $storedPeriodEnd());
        $this->assertNotNull($owner->onboarding_completed_at);

        Mail::assertSent(MembershipActivatedMail::class, function (MembershipActivatedMail $mail) use ($owner): bool {
            if (! $mail->hasTo($owner->email)) {
                return false;
            }

            $html = $mail->render();

            return ! str_contains(strtolower($mail->build()->subject), 'trial')
                && ! str_contains(strtolower($html), 'trial');
        });
    }

    public function test_onboarding_complete_sends_a_gym_with_an_unpaid_or_ended_plan_to_billing(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        $package = $this->paidPackage('blocked-finish-growth');

        // Payment failed for good: Stripe marked the subscription unpaid.
        $unpaidGym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_unpaid_finish',
            'stripe_subscription_id' => 'sub_unpaid_finish',
            'subscription_status' => 'unpaid',
            'trial_ends_at' => null,
            'subscription_ends_at' => now()->addDays(20),
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);
        // Stripe cancelled it: the webhook cleared the plan and subscription.
        $cancelledGym = Gym::factory()->create([
            'gym_package_id' => null,
            'stripe_customer_id' => 'cus_cancelled_finish',
            'stripe_subscription_id' => null,
            'subscription_status' => 'cancelled',
            'trial_ends_at' => null,
            'subscription_ends_at' => now()->subDay(),
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldNotReceive('syncToAdmin');
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        foreach ([[$unpaidGym, 'unpaid'], [$cancelledGym, 'cancelled']] as [$gym, $status]) {
            $owner = $this->onboardingOwner($gym);

            $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

            $response->assertRedirect(route('settings.billing'));
            $response->assertSessionHas('error');

            $gym->refresh();
            $owner->refresh();

            $this->assertSame($status, (string) $gym->subscription_status, $status);
            $this->assertNull($gym->trial_ends_at, $status);
            $this->assertFalse($gym->hasCurrentPlan(), $status);
            $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, (string) $owner->account_status, $status);
            $this->assertNull($owner->onboarding_completed_at, $status);
        }

        // Billing opens for an owner who is still in the wizard and says why.
        $this->actingAs($owner)
            ->followingRedirects()
            ->post(route('owner.onboarding.complete'))
            ->assertOk()
            ->assertSee('Your plan has ended, so setup cannot be finished yet.');

        Mail::assertNothingSent();
    }

    private function paidPackage(string $code): GymPackage
    {
        return GymPackage::query()->create([
            'code' => $code,
            'name' => 'Growth',
            'description' => 'Growth package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 59.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_'.str_replace('-', '_', $code),
            'features' => [],
            'limits' => [],
        ]);
    }

    private function onboardingOwner(Gym $gym): User
    {
        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now()->subDays(24),
        ]);
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function completedWizardState(): array
    {
        return [
            'address' => ['completed' => true],
            'server' => ['completed' => true],
            'plans' => ['completed' => true],
            'pos' => ['completed' => true],
            'domain_email' => ['completed' => true],
        ];
    }

    private function expectPaymentMethodPreparedForSubscription(string $paymentMethodId, string $customerId): void
    {
        $retrievedPaymentMethod = Mockery::mock();
        $retrievedPaymentMethod->customer = null;
        $retrievedPaymentMethod->shouldReceive('attach')
            ->once()
            ->with(['customer' => $customerId])
            ->andReturn((object) [
                'id' => $paymentMethodId,
                'customer' => $customerId,
            ]);

        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('retrieve')
            ->once()
            ->with($paymentMethodId)
            ->andReturn($retrievedPaymentMethod);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('update')
            ->once()
            ->with($customerId, [
                'invoice_settings' => [
                    'default_payment_method' => $paymentMethodId,
                ],
            ])
            ->andReturn((object) ['id' => $customerId]);
    }
}
