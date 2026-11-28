<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Exceptions\CheckInException;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class KioskCheckInRenewalPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function expired_pin_check_in_failure_returns_renewal_payload(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 39.99,
            'currency' => 'GBP',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByPin')
            ->once()
            ->andThrow(CheckInException::membershipInvalid('membership_expired', $member->id));

        $this->app->instance(CheckInService::class, $checkInService);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '12345'],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'check-in-test-1',
            ]
        );

        $response->assertStatus(400)->assertJson([
            'success' => false,
            'failure_reason' => 'membership_expired',
            'requires_renewal' => true,
            'renewal' => [
                'membership' => [
                    'id' => $membership->id,
                    'status' => Membership::STATUS_EXPIRED,
                ],
            ],
        ]);
    }

    #[Test]
    public function awaiting_reception_qr_check_in_failure_returns_renewal_payload(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 45.00,
            'currency' => 'GBP',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByQrCode')
            ->once()
            ->andThrow(CheckInException::membershipInvalid('awaiting_reception_payment', $member->id));

        $this->app->instance(CheckInService::class, $checkInService);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/qr',
            ['qr_code' => 'manual-entry-123'],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'check-in-test-qr-1',
            ]
        );

        $response->assertStatus(400)->assertJson([
            'success' => false,
            'failure_reason' => 'awaiting_reception_payment',
            'requires_renewal' => true,
            'renewal' => [
                'membership' => [
                    'id' => $membership->id,
                    'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
                ],
            ],
        ]);
    }

    #[Test]
    public function renewal_payload_exposes_card_present_without_paypal_for_kiosk_surfaces(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage([
            'integrations' => [
                'stripe' => [
                    'enabled' => true,
                    'account_id' => 'acct_checkin_card',
                ],
                'paypal' => [
                    'enabled' => true,
                    'client_id' => 'paypal-client',
                    'secret' => 'paypal-secret',
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_checkin_card',
            'access_token' => 'sk_test_checkin_card',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => [
                    'currently_due' => [],
                    'disabled_reason' => null,
                ],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 39.99,
            'currency' => 'GBP',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['card_present', 'gocardless_handoff'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByPin')
            ->once()
            ->andThrow(CheckInException::membershipInvalid('membership_expired', $member->id));

        $this->app->instance(CheckInService::class, $checkInService);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '12345'],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'check-in-test-card-present',
            ]
        );

        $response->assertStatus(400)
            ->assertJsonPath('renewal.payment_options.card_present_enabled', true)
            ->assertJsonPath('renewal.payment_options.paypal_enabled', false)
            ->assertJsonPath('renewal.payment_options.pay_at_reception_enabled', true);
    }

    #[Test]
    public function unpaid_pin_check_in_failure_returns_renewal_payload(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 32.00,
            'currency' => 'GBP',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_PENDING,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByPin')
            ->once()
            ->andThrow(CheckInException::membershipInvalid('membership_unpaid', $member->id));

        $this->app->instance(CheckInService::class, $checkInService);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '12345'],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'check-in-test-unpaid-1',
            ]
        );

        $response->assertStatus(400)->assertJson([
            'success' => false,
            'failure_reason' => 'membership_unpaid',
            'requires_renewal' => true,
            'renewal' => [
                'membership' => [
                    'id' => $membership->id,
                    'status' => Membership::STATUS_PENDING,
                ],
            ],
        ]);
    }

    #[Test]
    public function pending_membership_pin_check_in_is_treated_as_unpaid_and_returns_renewal_payload(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 32.00,
            'currency' => 'GBP',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'pin_code' => Hash::make('12345'),
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_PENDING,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '12345'],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'check-in-test-unpaid-real-service',
            ]
        );

        $response->assertStatus(400)->assertJson([
            'success' => false,
            'failure_reason' => 'membership_unpaid',
            'requires_renewal' => true,
            'renewal' => [
                'membership' => [
                    'id' => $membership->id,
                    'status' => Membership::STATUS_PENDING,
                ],
            ],
        ]);
    }

    #[Test]
    public function kiosk_check_in_renewal_payment_session_rejects_paypal_for_customer_present_surface(): void
    {
        config([
            'services.paypal.base_url' => 'https://paypal.test',
        ]);

        Http::fake([
            'https://paypal.test/v1/oauth2/token' => Http::response([
                'access_token' => 'paypal-access-token',
            ]),
            'https://paypal.test/v2/checkout/orders' => Http::response([
                'id' => 'ORDER-KIOSK-RENEWAL-1',
                'links' => [
                    ['rel' => 'approve', 'href' => 'https://paypal.test/checkoutnow?token=ORDER-KIOSK-RENEWAL-1'],
                ],
            ]),
        ]);

        $gym = $this->createGymWithKioskCheckInPackage([
            'integrations' => [
                'paypal' => [
                    'enabled' => true,
                    'client_id' => 'paypal-client',
                    'secret' => 'paypal-secret',
                ],
            ],
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 49.99,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'auto_renew' => true,
            'end_date' => now()->subDay()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['paypal'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/renewal/payment-session',
            [
                'provider' => 'paypal',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'message' => 'PayPal is not offered on kiosk terminals.',
        ]);
    }

    #[Test]
    public function non_pos_kiosk_tokens_cannot_access_pos_api_routes(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $response = $this->getJson(
            '/api/kiosk/' . $checkInLink->token() . '/pos/pending-recalls?limit=1',
            ['X-Kiosk-Secret' => (string) $checkInLink->secret()]
        );

        $response->assertStatus(404)
            ->assertJson([
                'success' => false,
                'message' => 'Invalid kiosk link',
            ]);
    }

    #[Test]
    public function pay_at_reception_renewal_endpoint_creates_pending_recall_and_sets_membership_status(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 29.99,
            'currency' => 'GBP',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDays(2)->toDateString(),
            'expired_at' => now()->subDays(2),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['stripe', 'paypal'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/renewal/pay-at-reception',
            [
                'membership_id' => $membership->id,
                'renewal_token' => $this->renewalTokenFor($gym, $membership->id, $link),
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pending_recall.status', 'pending_recall');

        $membership->refresh();
        $this->assertSame(Membership::STATUS_AWAITING_RECEPTION_PAYMENT, $membership->status);

        $this->assertDatabaseHas('transactions', [
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'source' => 'kiosk_pending_recall',
            'status' => Transaction::STATUS_AWAITING_RECEPTION_PAYMENT,
            'payment_status' => 'pending',
        ]);
    }

    #[Test]
    public function pos_recall_finalization_renews_expired_membership_dates_for_check_in_pay_at_reception_flow(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'name' => 'Monthly',
            'price' => 39.99,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDays(2)->toDateString(),
            'expired_at' => now()->subDays(2),
            'auto_renew' => true,
            'next_billing_date' => now()->subDays(2)->toDateString(),
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['stripe', 'paypal'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $staff->id,
        ]);

        $payAtReceptionResponse = $this->postJson(
            '/api/kiosk/' . $checkInLink->token() . '/check-in/renewal/pay-at-reception',
            [
                'membership_id' => $membership->id,
                'renewal_token' => $this->renewalTokenFor($gym, $membership->id, $checkInLink),
            ],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret()]
        );

        $payAtReceptionResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pending_recall.status', 'pending_recall');

        $pendingRecallTransactionId = (int) $payAtReceptionResponse->json('pending_recall.id');
        $this->assertGreaterThan(0, $pendingRecallTransactionId);

        $finalizeResponse = $this->postJson(
            '/api/kiosk/' . $posLink->token() . '/pos/transactions',
            [
                'recall_transaction_id' => $pendingRecallTransactionId,
                'payment_method' => 'cash',
                'amount_tendered' => 50.00,
            ],
            ['X-Kiosk-Secret' => (string) $posLink->secret()]
        );

        $finalizeResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership_renewed', true)
            ->assertJsonPath('membership_activated', false)
            ->assertJsonPath('transaction.id', $pendingRecallTransactionId);

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame(now()->addDays(30)->toDateString(), $membership->end_date?->toDateString());
        $this->assertNotNull($membership->last_payment_date);

        $this->assertDatabaseHas('transactions', [
            'id' => $pendingRecallTransactionId,
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'cash',
            'status' => 'succeeded',
        ]);
    }

    #[Test]
    public function paypal_renewal_completion_is_rejected_for_customer_present_kiosk_surfaces(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage([
            'integrations' => [
                'paypal' => [
                    'enabled' => true,
                    'client_id' => 'paypal-client',
                    'secret' => 'paypal-secret',
                ],
            ],
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'name' => 'Monthly',
            'price' => 49.99,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'auto_renew' => true,
            'end_date' => now()->subDay()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['paypal'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/renewal/complete',
            [
                'membership_id' => $membership->id,
                'provider' => 'paypal',
                'payment_token' => 'ORDER-CHECKIN-1',
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'message' => 'PayPal is not offered on kiosk terminals.',
        ]);

        $membership->refresh();
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->status);
        $this->assertDatabaseMissing('payments', [
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_provider' => 'paypal',
        ]);
    }

    #[Test]
    public function pay_at_reception_refuses_a_membership_id_with_no_sign_in_behind_it(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();
        [$member, $membership] = $this->expiredMember($gym);
        $link = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_CHECK_IN]);

        // Somebody at the tablet sends another member's membership id.
        $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/renewal/pay-at-reception',
            ['membership_id' => $membership->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('pending_recall');

        // A pass issued for a different membership does not carry over.
        [, $otherMembership] = $this->expiredMember($gym);
        $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/renewal/pay-at-reception',
            [
                'membership_id' => $membership->id,
                'renewal_token' => $this->renewalTokenFor($gym, $otherMembership->id, $link),
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(403);

        $this->assertSame(Membership::STATUS_EXPIRED, $membership->fresh()->status);
        $this->assertDatabaseMissing('transactions', ['membership_id' => $membership->id]);
    }

    #[Test]
    public function the_member_who_signed_in_can_still_send_their_renewal_to_reception(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();
        [$member, $membership] = $this->expiredMember($gym);
        $link = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_CHECK_IN]);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'check-in-renewal-pass'];

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByPin')
            ->once()
            ->andThrow(CheckInException::membershipInvalid('membership_expired', $member->id));
        $this->app->instance(CheckInService::class, $checkInService);

        $renewalToken = (string) $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '12345'],
            $headers
        )->assertStatus(400)
            ->assertJsonPath('requires_renewal', true)
            ->json('renewal.renewal_token');

        $this->assertNotSame('', $renewalToken);

        $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/renewal/pay-at-reception',
            ['membership_id' => $membership->id, 'renewal_token' => $renewalToken],
            $headers
        )->assertOk()->assertJsonPath('success', true);

        $this->assertSame(Membership::STATUS_AWAITING_RECEPTION_PAYMENT, $membership->fresh()->status);
    }

    #[Test]
    public function typing_a_members_email_does_not_hand_out_a_reception_pass(): void
    {
        $gym = $this->createGymWithKioskCheckInPackage();
        [$member, $membership] = $this->expiredMember($gym);
        $member->forceFill(['email' => 'lapsed.member@example.test'])->save();
        $link = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_CHECK_IN]);

        $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/email-check',
            ['email' => 'lapsed.member@example.test'],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertJsonPath('existing_member', true)
            // Nor anything else about the member: anyone can type an email.
            ->assertJsonPath('renewal', null)
            ->assertJsonMissingPath('member')
            ->assertJsonMissingPath('existing_member_id')
            ->assertJsonMissingPath('renewal.renewal_token');
    }

    /**
     * @return array{User, Membership}
     */
    private function expiredMember(Gym $gym): array
    {
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 29.99,
            'currency' => 'GBP',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDays(2)->toDateString(),
            'expired_at' => now()->subDays(2),
        ]);

        return [$member, $membership];
    }

    /**
     * The pass a PIN, fingerprint or QR sign-in hands the renewal panel.
     */
    private function renewalTokenFor(Gym $gym, int $membershipId, KioskLink $link): string
    {
        $controller = app(\App\Http\Controllers\KioskController::class);
        $method = new \ReflectionMethod($controller, 'withKioskRenewalToken');

        return (string) $method->invoke($controller, ['membership' => ['id' => $membershipId]], $gym, $link->token())['renewal_token'];
    }

    private function createGymWithKioskCheckInPackage(array $settings = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-checkin-renew-' . uniqid(),
            'name' => 'Kiosk check-in package',
            'description' => 'Kiosk check-in package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'fingerprint' => true,
                'epos' => true,
            ],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => $settings,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
                'registration_payment_methods' => ['stripe', 'paypal'],
                'registration_pay_at_reception' => true,
            ],
        ]);
    }
}
