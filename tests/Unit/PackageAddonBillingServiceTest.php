<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Models\GymPackageAddon;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Every test here aliases Stripe\SubscriptionItem. An alias mock replaces the
 * class for the rest of the PHP process, so each test runs in its own process
 * — otherwise later tests that build real Stripe objects (e.g.
 * StripeSubscriptionPeriodTest) see the fake and blow up on OBJECT_NAME.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class PackageAddonBillingServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_enabling_pos_creates_one_stripe_subscription_item_with_quantity_one(): void
    {
        $gym = $this->gymWithStripeSubscription();
        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->once()
            ->with([
                'subscription' => 'sub_123',
                'price' => 'price_pos',
                'quantity' => 1,
                'proration_behavior' => 'always_invoice',
                'payment_behavior' => 'error_if_incomplete',
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'addon' => PackageAddonConfigService::POS,
                ],
            ], $this->expectedCreateOptions($gym, PackageAddonConfigService::POS))
            ->andReturn((object) ['id' => 'si_pos']);

        $addon = $this->service([
            PackageAddonConfigService::POS => [
                'stripe_price_id' => 'price_pos',
                'unit_amount_pence' => 9900,
            ],
        ])->enable($gym, PackageAddonConfigService::POS, 3);

        $this->assertSame('active', $addon->status);
        $this->assertSame(1, (int) $addon->quantity);
        $this->assertSame('price_pos', $addon->stripe_price_id);
        $this->assertSame('si_pos', $addon->stripe_subscription_item_id);
        $this->assertNull($addon->last_error);
    }

    public function test_enabling_extra_kiosk_creates_one_stripe_subscription_item_with_requested_quantity(): void
    {
        $gym = $this->gymWithStripeSubscription();
        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->once()
            ->with([
                'subscription' => 'sub_123',
                'price' => 'price_extra_kiosk',
                'quantity' => 2,
                'proration_behavior' => 'always_invoice',
                'payment_behavior' => 'error_if_incomplete',
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'addon' => 'extra_kiosk',
                ],
            ], $this->expectedCreateOptions($gym, PackageAddonConfigService::EXTRA_KIOSK))
            ->andReturn((object) ['id' => 'si_extra_kiosk']);

        $addon = $this->service([
            PackageAddonConfigService::EXTRA_KIOSK => [
                'stripe_price_id' => 'price_extra_kiosk',
                'unit_amount_pence' => 2900,
            ],
        ])->enable($gym, PackageAddonConfigService::EXTRA_KIOSK, 2);

        $this->assertSame('active', $addon->status);
        $this->assertSame(2, (int) $addon->quantity);
        $this->assertSame(2900, (int) $addon->unit_amount_pence);
        $this->assertSame(PlatformCurrency::DEFAULT, $addon->currency);
        $this->assertSame('price_extra_kiosk', $addon->stripe_price_id);
        $this->assertSame('si_extra_kiosk', $addon->stripe_subscription_item_id);
        $this->assertNotNull($addon->activated_at);
        $this->assertNull($addon->cancelled_at);
    }

    public function test_enabling_branded_app_creates_one_stripe_subscription_item_with_quantity_one(): void
    {
        $gym = $this->gymWithStripeSubscription();
        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->once()
            ->with([
                'subscription' => 'sub_123',
                'price' => 'price_branded_app',
                'quantity' => 1,
                'proration_behavior' => 'always_invoice',
                'payment_behavior' => 'error_if_incomplete',
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'addon' => PackageAddonConfigService::BRANDED_APP,
                ],
            ], $this->expectedCreateOptions($gym, PackageAddonConfigService::BRANDED_APP))
            ->andReturn((object) ['id' => 'si_branded_app']);

        $addon = $this->service([
            PackageAddonConfigService::BRANDED_APP => [
                'stripe_price_id' => 'price_branded_app',
                'unit_amount_pence' => 14900,
            ],
        ])->enable($gym, PackageAddonConfigService::BRANDED_APP, 5);

        $this->assertSame(1, (int) $addon->quantity);
        $this->assertSame(14900, (int) $addon->unit_amount_pence);
        $this->assertSame('si_branded_app', $addon->stripe_subscription_item_id);
    }

    public function test_enabling_rfid_access_invoices_proration_on_the_existing_subscription_cycle(): void
    {
        $gym = $this->gymWithStripeSubscription();
        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->once()
            ->with([
                'subscription' => 'sub_123',
                'price' => 'price_rfid_access',
                'quantity' => 1,
                'proration_behavior' => 'always_invoice',
                'payment_behavior' => 'error_if_incomplete',
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'addon' => PackageAddonConfigService::RFID_ACCESS,
                ],
            ], $this->expectedCreateOptions($gym, PackageAddonConfigService::RFID_ACCESS))
            ->andReturn((object) ['id' => 'si_rfid_access']);

        $addon = $this->service([
            PackageAddonConfigService::RFID_ACCESS => [
                'stripe_price_id' => 'price_rfid_access',
                'unit_amount_pence' => 4900,
            ],
        ])->enable($gym, PackageAddonConfigService::RFID_ACCESS);

        $this->assertSame('active', $addon->status);
        $this->assertSame(1, (int) $addon->quantity);
        $this->assertSame(4900, (int) $addon->unit_amount_pence);
        $this->assertSame('price_rfid_access', $addon->stripe_price_id);
        $this->assertSame('si_rfid_access', $addon->stripe_subscription_item_id);
    }

    public function test_updating_extra_kiosk_quantity_updates_the_existing_stripe_subscription_item(): void
    {
        $gym = $this->gymWithStripeSubscription();
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 2900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_extra_kiosk',
            'stripe_subscription_item_id' => 'si_existing',
            'activated_at' => now()->subDay(),
        ]);

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('update')
            ->once()
            ->with('si_existing', [
                'price' => 'price_extra_kiosk',
                'quantity' => 3,
                'proration_behavior' => 'always_invoice',
                'payment_behavior' => 'error_if_incomplete',
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'addon' => PackageAddonConfigService::EXTRA_KIOSK,
                ],
            ])
            ->andReturn((object) ['id' => 'si_existing']);

        $addon = $this->service([
            PackageAddonConfigService::EXTRA_KIOSK => [
                'stripe_price_id' => 'price_extra_kiosk',
                'unit_amount_pence' => 2900,
            ],
        ])->updateQuantity($gym, PackageAddonConfigService::EXTRA_KIOSK, 3);

        $this->assertSame('active', $addon->status);
        $this->assertSame(3, (int) $addon->quantity);
        $this->assertSame('si_existing', $addon->stripe_subscription_item_id);
        $this->assertNull($addon->last_error);
    }

    public function test_updating_existing_subscription_item_sends_current_configured_price(): void
    {
        $gym = $this->gymWithStripeSubscription();
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 2900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_old_extra_kiosk',
            'stripe_subscription_item_id' => 'si_existing',
            'activated_at' => now()->subDay(),
        ]);

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('update')
            ->once()
            ->with('si_existing', Mockery::on(function (array $payload) use ($gym): bool {
                return ($payload['price'] ?? null) === 'price_new_extra_kiosk'
                    && ($payload['quantity'] ?? null) === 4
                    && ($payload['proration_behavior'] ?? null) === 'always_invoice'
                    && ($payload['payment_behavior'] ?? null) === 'error_if_incomplete'
                    && ($payload['metadata']['gym_id'] ?? null) === (string) $gym->id
                    && ($payload['metadata']['addon'] ?? null) === PackageAddonConfigService::EXTRA_KIOSK;
            }))
            ->andReturn((object) ['id' => 'si_existing']);

        $addon = $this->service([
            PackageAddonConfigService::EXTRA_KIOSK => [
                'stripe_price_id' => 'price_new_extra_kiosk',
                'unit_amount_pence' => 3900,
            ],
        ])->updateQuantity($gym, PackageAddonConfigService::EXTRA_KIOSK, 4);

        $this->assertSame('price_new_extra_kiosk', $addon->stripe_price_id);
        $this->assertSame(3900, (int) $addon->unit_amount_pence);
    }

    public function test_enabling_addon_reuses_existing_inactive_local_row(): void
    {
        $gym = $this->gymWithStripeSubscription();
        $existingAddon = GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'inactive',
            'quantity' => 0,
            'unit_amount_pence' => 9900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_old_pos',
            'last_error' => 'Previous failure',
            'cancelled_at' => now()->subDay(),
        ]);

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->once()
            ->andReturn((object) ['id' => 'si_pos']);

        $addon = $this->service([
            PackageAddonConfigService::POS => [
                'stripe_price_id' => 'price_pos',
                'unit_amount_pence' => 9900,
            ],
        ])->enable($gym, PackageAddonConfigService::POS);

        $this->assertSame($existingAddon->id, $addon->id);
        $this->assertSame(1, GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', PackageAddonConfigService::POS)
            ->count());
        $this->assertSame('active', $addon->status);
        $this->assertSame('si_pos', $addon->stripe_subscription_item_id);
    }

    public function test_create_failure_reserves_row_stores_last_error_and_does_not_grant_access(): void
    {
        $gym = $this->gymWithStripeSubscription();
        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->once()
            ->andThrow(new \RuntimeException('Stripe create failed'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe create failed');

        try {
            $this->service([
                PackageAddonConfigService::POS => [
                    'stripe_price_id' => 'price_pos',
                    'unit_amount_pence' => 9900,
                ],
            ])->enable($gym, PackageAddonConfigService::POS);
        } finally {
            $addon = GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->where('key', PackageAddonConfigService::POS)
                ->first();

            $this->assertNotNull($addon);
            $this->assertSame('inactive', $addon->status);
            $this->assertSame(0, (int) $addon->quantity);
            $this->assertNull($addon->stripe_subscription_item_id);
            $this->assertSame('Stripe create failed', $addon->last_error);
        }
    }

    public function test_update_failure_stores_last_error_and_keeps_existing_access_unchanged(): void
    {
        $gym = $this->gymWithStripeSubscription();
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 2900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_old_extra_kiosk',
            'stripe_subscription_item_id' => 'si_existing',
            'activated_at' => now()->subDay(),
        ]);

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('update')
            ->once()
            ->andThrow(new \RuntimeException('Stripe update failed'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe update failed');

        try {
            $this->service([
                PackageAddonConfigService::EXTRA_KIOSK => [
                    'stripe_price_id' => 'price_new_extra_kiosk',
                    'unit_amount_pence' => 3900,
                ],
            ])->updateQuantity($gym, PackageAddonConfigService::EXTRA_KIOSK, 3);
        } finally {
            $addon = GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->where('key', PackageAddonConfigService::EXTRA_KIOSK)
                ->firstOrFail();

            $this->assertSame('active', $addon->status);
            $this->assertSame(1, (int) $addon->quantity);
            $this->assertSame('price_old_extra_kiosk', $addon->stripe_price_id);
            $this->assertSame('si_existing', $addon->stripe_subscription_item_id);
            $this->assertSame('Stripe update failed', $addon->last_error);
        }
    }

    public function test_delete_failure_stores_last_error_and_keeps_local_row_active(): void
    {
        $gym = $this->gymWithStripeSubscription();
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $subscriptionItem = Mockery::mock();
        $subscriptionItem
            ->shouldReceive('delete')
            ->once()
            ->andThrow(new \RuntimeException('Stripe delete failed'));

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('retrieve')
            ->once()
            ->with('si_pos')
            ->andReturn($subscriptionItem);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe delete failed');

        try {
            $this->service([
                PackageAddonConfigService::POS => [
                    'stripe_price_id' => 'price_pos',
                    'unit_amount_pence' => 9900,
                ],
            ])->disable($gym, PackageAddonConfigService::POS);
        } finally {
            $addon = GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->where('key', PackageAddonConfigService::POS)
                ->firstOrFail();

            $this->assertSame('active', $addon->status);
            $this->assertSame(1, (int) $addon->quantity);
            $this->assertSame('si_pos', $addon->stripe_subscription_item_id);
            $this->assertNull($addon->cancelled_at);
            $this->assertSame('Stripe delete failed', $addon->last_error);
        }
    }

    public function test_empty_stripe_item_id_does_not_activate_local_access(): void
    {
        $gym = $this->gymWithStripeSubscription();
        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->once()
            ->andReturn((object) ['id' => '']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe did not return a subscription item ID.');

        try {
            $this->service([
                PackageAddonConfigService::POS => [
                    'stripe_price_id' => 'price_pos',
                    'unit_amount_pence' => 9900,
                ],
            ])->enable($gym, PackageAddonConfigService::POS);
        } finally {
            $addon = GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->where('key', PackageAddonConfigService::POS)
                ->first();

            $this->assertNotNull($addon);
            $this->assertSame('inactive', $addon->status);
            $this->assertSame(0, (int) $addon->quantity);
            $this->assertNull($addon->stripe_subscription_item_id);
            $this->assertSame('Stripe did not return a subscription item ID.', $addon->last_error);
        }
    }

    public function test_separate_enable_cycles_use_different_create_idempotency_keys(): void
    {
        $gym = $this->gymWithStripeSubscription();
        $createOptions = [];

        $subscriptionItem = Mockery::mock();
        $subscriptionItem->shouldReceive('delete')->once();

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->twice()
            ->with(Mockery::type('array'), Mockery::on(function (array $options) use ($gym, &$createOptions): bool {
                $createOptions[] = $options;

                return $this->hasCreateIdempotencyAttempt($options, $gym, PackageAddonConfigService::POS);
            }))
            ->andReturn((object) ['id' => 'si_first'], (object) ['id' => 'si_second']);
        $stripeSubscriptionItem
            ->shouldReceive('retrieve')
            ->once()
            ->with('si_first')
            ->andReturn($subscriptionItem);

        $service = $this->service([
            PackageAddonConfigService::POS => [
                'stripe_price_id' => 'price_pos',
                'unit_amount_pence' => 9900,
            ],
        ]);

        $service->enable($gym, PackageAddonConfigService::POS);
        $service->disable($gym, PackageAddonConfigService::POS);
        $service->enable($gym, PackageAddonConfigService::POS);

        $this->assertCount(2, $createOptions);
        $this->assertNotSame($createOptions[0]['idempotency_key'], $createOptions[1]['idempotency_key']);
    }

    public function test_retry_after_create_failure_reuses_pending_create_idempotency_key(): void
    {
        $gym = $this->gymWithStripeSubscription();
        $createOptions = [];
        $attempts = 0;

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->twice()
            ->with(Mockery::type('array'), Mockery::on(function (array $options) use ($gym, &$createOptions): bool {
                $createOptions[] = $options;

                return $this->hasCreateIdempotencyAttempt($options, $gym, PackageAddonConfigService::POS);
            }))
            ->andReturnUsing(function () use (&$attempts): object {
                $attempts++;

                if ($attempts === 1) {
                    throw new \RuntimeException('Stripe create failed');
                }

                return (object) ['id' => 'si_retry_success'];
            });

        // The retry first looks for an item the failed try may have added.
        // Stripe answers, and there is none, so the create is sent again.
        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription
            ->shouldReceive('retrieve')
            ->with('sub_123')
            ->andReturn((object) ['items' => (object) ['data' => []]]);

        $service = $this->service([
            PackageAddonConfigService::POS => [
                'stripe_price_id' => 'price_pos',
                'unit_amount_pence' => 9900,
            ],
        ]);

        try {
            $service->enable($gym, PackageAddonConfigService::POS);
            $this->fail('Expected the first Stripe create attempt to fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Stripe create failed', $e->getMessage());
        }

        $pendingAddon = GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', PackageAddonConfigService::POS)
            ->firstOrFail();

        $this->assertSame('inactive', $pendingAddon->status);
        $this->assertNotEmpty($pendingAddon->metadata['activation_attempt_token'] ?? null);

        $addon = $service->enable($gym, PackageAddonConfigService::POS);

        $this->assertSame('active', $addon->status);
        $this->assertCount(2, $createOptions);
        $this->assertSame($createOptions[0]['idempotency_key'], $createOptions[1]['idempotency_key']);
        $this->assertArrayNotHasKey('activation_attempt_token', $addon->metadata ?? []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function failed_create_with_remote_stripe_side_effect_activates_matching_subscription_item(): void
    {
        $gym = $this->gymWithStripeSubscription();

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->once()
            ->andThrow(new \RuntimeException('Stripe connection dropped after creating item'));
        $stripeSubscriptionItem
            ->shouldReceive('update')
            ->once()
            ->with('si_remote_rfid_access', [
                'price' => 'price_rfid_access',
                'quantity' => 1,
                'proration_behavior' => 'always_invoice',
                'payment_behavior' => 'error_if_incomplete',
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'addon' => PackageAddonConfigService::RFID_ACCESS,
                ],
            ])
            ->andReturn((object) ['id' => 'si_remote_rfid_access']);

        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_123')
            ->andReturn((object) [
                'items' => (object) [
                    'data' => [
                        (object) [
                            'id' => 'si_remote_rfid_access',
                            'price' => (object) ['id' => 'price_rfid_access'],
                            'metadata' => (object) ['addon' => PackageAddonConfigService::RFID_ACCESS],
                        ],
                    ],
                ],
            ]);

        $addon = $this->service([
            PackageAddonConfigService::RFID_ACCESS => [
                'stripe_price_id' => 'price_rfid_access',
                'unit_amount_pence' => 4900,
            ],
        ])->enable($gym, PackageAddonConfigService::RFID_ACCESS);

        $this->assertSame('active', $addon->status);
        $this->assertSame(1, (int) $addon->quantity);
        $this->assertSame('si_remote_rfid_access', $addon->stripe_subscription_item_id);
        $this->assertNull($addon->last_error);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function pending_activation_retry_reuses_existing_stripe_subscription_item_before_creating_duplicate(): void
    {
        $gym = $this->gymWithStripeSubscription();
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'inactive',
            'quantity' => 0,
            'unit_amount_pence' => 2900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_extra_kiosk',
            'stripe_subscription_item_id' => null,
            'metadata' => ['activation_attempt_token' => 'pending-token'],
            'last_error' => 'Stripe connection dropped after creating item',
        ]);

        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_123')
            ->andReturn((object) [
                'items' => (object) [
                    'data' => [
                        (object) [
                            'id' => 'si_existing_pending_extra_kiosk',
                            'price' => (object) ['id' => 'price_extra_kiosk'],
                            'metadata' => (object) ['addon' => PackageAddonConfigService::EXTRA_KIOSK],
                        ],
                    ],
                ],
            ]);

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem->shouldNotReceive('create');
        $stripeSubscriptionItem
            ->shouldReceive('update')
            ->once()
            ->with('si_existing_pending_extra_kiosk', [
                'price' => 'price_extra_kiosk',
                'quantity' => 2,
                'proration_behavior' => 'always_invoice',
                'payment_behavior' => 'error_if_incomplete',
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'addon' => PackageAddonConfigService::EXTRA_KIOSK,
                ],
            ])
            ->andReturn((object) ['id' => 'si_existing_pending_extra_kiosk']);

        $addon = $this->service([
            PackageAddonConfigService::EXTRA_KIOSK => [
                'stripe_price_id' => 'price_extra_kiosk',
                'unit_amount_pence' => 2900,
            ],
        ])->enable($gym, PackageAddonConfigService::EXTRA_KIOSK, 2);

        $this->assertSame('active', $addon->status);
        $this->assertSame(2, (int) $addon->quantity);
        $this->assertSame('si_existing_pending_extra_kiosk', $addon->stripe_subscription_item_id);
        $this->assertNull($addon->last_error);
        $this->assertArrayNotHasKey('activation_attempt_token', $addon->metadata ?? []);
    }

    public function test_disabling_an_addon_deletes_the_stripe_subscription_item(): void
    {
        $gym = $this->gymWithStripeSubscription();
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $subscriptionItem = Mockery::mock();
        $subscriptionItem->shouldReceive('delete')->once();

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('retrieve')
            ->once()
            ->with('si_pos')
            ->andReturn($subscriptionItem);

        $this->service([
            PackageAddonConfigService::POS => [
                'stripe_price_id' => 'price_pos',
                'unit_amount_pence' => 9900,
            ],
        ])->disable($gym, PackageAddonConfigService::POS);

        $addon = GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', PackageAddonConfigService::POS)
            ->firstOrFail();

        $this->assertSame('inactive', $addon->status);
        $this->assertSame(0, (int) $addon->quantity);
        $this->assertNull($addon->stripe_subscription_item_id);
        $this->assertNotNull($addon->cancelled_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function test_reissuing_active_addon_without_local_item_reuses_matching_stripe_subscription_item(): void
    {
        $gym = $this->gymWithStripeSubscription();
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'unit_amount_pence' => 2900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_extra_kiosk',
            'stripe_subscription_item_id' => null,
            'activated_at' => now()->subDay(),
        ]);

        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_123')
            ->andReturn((object) [
                'items' => (object) [
                    'data' => [
                        (object) [
                            'id' => 'si_existing_extra_kiosk',
                            'price' => (object) ['id' => 'price_extra_kiosk'],
                            'metadata' => (object) ['addon' => PackageAddonConfigService::EXTRA_KIOSK],
                        ],
                    ],
                ],
            ]);

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('update')
            ->once()
            ->with('si_existing_extra_kiosk', [
                'price' => 'price_extra_kiosk',
                'quantity' => 2,
                'proration_behavior' => 'always_invoice',
                'payment_behavior' => 'error_if_incomplete',
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'addon' => PackageAddonConfigService::EXTRA_KIOSK,
                ],
            ])
            ->andReturn((object) ['id' => 'si_existing_extra_kiosk']);

        $addon = $this->service([
            PackageAddonConfigService::EXTRA_KIOSK => [
                'stripe_price_id' => 'price_extra_kiosk',
                'unit_amount_pence' => 2900,
            ],
        ])->enable($gym, PackageAddonConfigService::EXTRA_KIOSK, 2);

        $this->assertSame('active', $addon->status);
        $this->assertSame(2, (int) $addon->quantity);
        $this->assertSame('si_existing_extra_kiosk', $addon->stripe_subscription_item_id);
        $this->assertNull($addon->last_error);
    }

    public function test_missing_stripe_subscription_throws_a_clear_exception(): void
    {
        $gym = Gym::factory()->create([
            'stripe_subscription_id' => null,
            'billing_currency' => PlatformCurrency::DEFAULT,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Gym does not have an active Stripe subscription.');

        $this->service([
            PackageAddonConfigService::POS => [
                'stripe_price_id' => 'price_pos',
                'unit_amount_pence' => 9900,
            ],
        ])->enable($gym, PackageAddonConfigService::POS);
    }

    public function test_missing_stripe_price_id_throws_a_clear_exception(): void
    {
        $gym = $this->gymWithStripeSubscription();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Package add-on [pos] is not connected to Stripe.');

        $this->service([
            PackageAddonConfigService::POS => [
                'stripe_price_id' => '',
                'unit_amount_pence' => 9900,
            ],
        ])->enable($gym, PackageAddonConfigService::POS);
    }

    public function test_enabling_addon_on_yearly_billing_uses_the_annual_price(): void
    {
        $gym = $this->gymWithStripeSubscription([
            'settings' => ['billing' => ['billing_period' => 'yearly']],
        ]);

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('create')
            ->once()
            ->with(Mockery::on(fn (array $payload): bool => ($payload['price'] ?? null) === 'price_pos_annual'
                && ($payload['quantity'] ?? null) === 1
                && ($payload['subscription'] ?? null) === 'sub_123'), Mockery::type('array'))
            ->andReturn((object) ['id' => 'si_pos_annual']);

        $addon = $this->periodAwareService([
            PackageAddonConfigService::POS => [
                'monthly' => ['stripe_price_id' => 'price_pos', 'unit_amount_pence' => 9900],
                'yearly' => ['stripe_price_id' => 'price_pos_annual', 'unit_amount_pence' => 99000],
            ],
        ])->enable($gym, PackageAddonConfigService::POS);

        $this->assertSame('active', $addon->status);
        $this->assertSame(99000, (int) $addon->unit_amount_pence);
        $this->assertSame('price_pos_annual', $addon->stripe_price_id);
        $this->assertSame('si_pos_annual', $addon->stripe_subscription_item_id);
    }

    public function test_enabling_addon_on_yearly_billing_without_an_annual_price_fails_clearly(): void
    {
        $gym = $this->gymWithStripeSubscription([
            'settings' => ['billing' => ['billing_period' => 'yearly']],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Package add-on [pos] does not have an annual price in USD yet.');

        $this->periodAwareService([
            PackageAddonConfigService::POS => [
                'monthly' => ['stripe_price_id' => 'price_pos', 'unit_amount_pence' => 9900],
                'yearly' => null,
            ],
        ])->enable($gym, PackageAddonConfigService::POS);
    }

    public function test_period_switch_items_resolve_the_target_period_prices(): void
    {
        $gym = $this->gymWithStripeSubscription();
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $service = $this->periodAwareService([
            PackageAddonConfigService::POS => [
                'monthly' => ['stripe_price_id' => 'price_pos', 'unit_amount_pence' => 9900],
                'yearly' => ['stripe_price_id' => 'price_pos_annual', 'unit_amount_pence' => 99000],
            ],
        ]);

        $items = $service->periodSwitchItems($gym, 'yearly');

        $this->assertSame([
            ['key' => 'pos', 'item_id' => 'si_pos', 'price' => 'price_pos_annual', 'quantity' => 1],
        ], $items);

        $service->finalizePeriodSwitch($gym, $items, 'yearly');

        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'stripe_price_id' => 'price_pos_annual',
            'unit_amount_pence' => 99000,
        ]);
    }

    public function test_period_switch_items_refuse_an_addon_without_a_price_in_the_target_period(): void
    {
        $gym = $this->gymWithStripeSubscription();
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => PlatformCurrency::DEFAULT,
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('POS Terminal does not have an annual price in USD yet.');

        $this->periodAwareService([
            PackageAddonConfigService::POS => [
                'monthly' => ['stripe_price_id' => 'price_pos', 'unit_amount_pence' => 9900],
                'yearly' => null,
            ],
        ])->periodSwitchItems($gym, 'yearly');
    }

    /**
     * @param  array<string, array{stripe_price_id: string, unit_amount_pence: int, currency?: string}>  $addons
     */
    private function service(array $addons): PackageAddonBillingService
    {
        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_123',
            'secret' => 'sk_test_123',
            'webhook_secret' => 'whsec_123',
        ]);

        // Mirror PackageAddonConfigService::addon(): the projection always
        // carries the price's currency (base GBP unless a test overrides it),
        // which the billing service compares against the gym's billing currency.
        $addonConfig = Mockery::mock(PackageAddonConfigService::class);
        $addonConfig->shouldReceive('addon')
            ->andReturnUsing(fn (string $key): ?array => isset($addons[$key])
                ? $addons[$key] + ['currency' => PlatformCurrency::DEFAULT, 'is_base' => true, 'prices' => []]
                : null);

        // The billing service now resolves known keys and quantity behaviour
        // from the catalogue rather than its own constants.
        $addonConfig->shouldReceive('keys')
            ->andReturn(array_keys($addons));
        $addonConfig->shouldReceive('usesVariableQuantity')
            ->andReturnUsing(
                static fn (string $key): bool => $key === PackageAddonConfigService::EXTRA_KIOSK
            );

        return new PackageAddonBillingService($stripeConfig, $addonConfig);
    }

    /**
     * A service whose mocked catalogue answers addon() per billing period;
     * 'yearly' => null means the add-on has no annual price configured.
     *
     * @param  array<string, array{monthly: array{stripe_price_id: string, unit_amount_pence: int}|null, yearly: array{stripe_price_id: string, unit_amount_pence: int}|null}>  $addons
     */
    private function periodAwareService(array $addons): PackageAddonBillingService
    {
        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_123',
            'secret' => 'sk_test_123',
            'webhook_secret' => 'whsec_123',
        ]);

        $addonConfig = Mockery::mock(PackageAddonConfigService::class);
        $addonConfig->shouldReceive('addon')
            ->andReturnUsing(function (string $key, ?string $currency = null, string $period = 'monthly') use ($addons): ?array {
                $config = $addons[$key][PackageAddonConfigService::normalizePeriod($period)] ?? null;
                if ($config === null) {
                    return null;
                }

                return $config + ['currency' => PlatformCurrency::DEFAULT, 'is_base' => true, 'period' => PackageAddonConfigService::normalizePeriod($period), 'prices' => []];
            });
        $addonConfig->shouldReceive('keys')->andReturn(array_keys($addons));
        $addonConfig->shouldReceive('usesVariableQuantity')->andReturn(false);
        $addonConfig->shouldReceive('definition')
            ->andReturnUsing(fn (string $key): ?array => isset($addons[$key]) ? ['label' => 'POS Terminal'] : null);

        return new PackageAddonBillingService($stripeConfig, $addonConfig);
    }

    private function gymWithStripeSubscription(array $attributes = []): Gym
    {
        return Gym::factory()->create(array_merge([
            'stripe_customer_id' => 'cus_123',
            'stripe_subscription_id' => 'sub_123',
            'subscription_status' => 'active',
            // Platform billing currency, not the gym's member-facing one. Left
            // unset it would fall back to gyms.currency, and these tests are
            // about the billing mechanism rather than any one currency.
            'billing_currency' => PlatformCurrency::DEFAULT,
        ], $attributes));
    }

    private function expectedCreateOptions(Gym $gym, string $key): mixed
    {
        return Mockery::on(fn (array $options): bool => $this->hasCreateIdempotencyAttempt($options, $gym, $key));
    }

    private function hasCreateIdempotencyAttempt(array $options, Gym $gym, string $key): bool
    {
        $idempotencyKey = (string) ($options['idempotency_key'] ?? '');
        $prefix = "package_addon:{$gym->id}:{$key}:create:";

        return str_starts_with($idempotencyKey, $prefix)
            && strlen($idempotencyKey) > strlen($prefix);
    }
}
