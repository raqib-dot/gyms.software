<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Events\MembershipCreated;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\PosRegister;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Services\RevenueReportPayload;
use Tests\TestCase;

class KioskPayAtReceptionRecallFlowTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function paid_registration_can_be_handed_to_reception_and_finalized_from_pos_recall(): void
    {
        Event::fake([MembershipCreated::class]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $this->createKioskPackage()->id,
        ]);

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 39.99,
            'currency' => 'GBP',
        ]);

        $registrationLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
        ]);
        $registrationToken = (string) $registrationLink->token();
        $registrationSecret = (string) $registrationLink->secret();

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);
        $checkInToken = (string) $checkInLink->token();
        $checkInSecret = (string) $checkInLink->secret();

        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $staff->id,
        ]);
        $posToken = (string) $posLink->token();
        $posSecret = (string) $posLink->secret();

        $this->assertNotEmpty($registrationToken);
        $this->assertNotEmpty($registrationSecret);
        $this->assertNotEmpty($posToken);
        $this->assertNotEmpty($posSecret);

        $email = 'recall.flow@example.com';
        $registrationPayload = $this->registrationPayload($plan->id, $email);
        $registrationPayload['pay_at_reception'] = true;

        $registrationResponse = $this->postJson(
            "/api/kiosk/{$registrationToken}/register/member",
            $registrationPayload,
            ['X-Kiosk-Secret' => $registrationSecret]
        );

        $registrationResponse->assertCreated()
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonPath('membership.status', 'awaiting_reception_payment')
            ->assertJsonPath('pending_recall.status', 'pending_recall');

        $pendingRecallTransactionId = (int) $registrationResponse->json('pending_recall.transaction_id');
        $this->assertGreaterThan(0, $pendingRecallTransactionId);

        $member = User::query()->where('email', $email)->firstOrFail();
        $membership = Membership::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->where('membership_plan_id', $plan->id)
            ->firstOrFail();

        $this->assertSame('awaiting_reception_payment', $membership->status);
        // Not a member until they have paid: no welcome email yet.
        Event::assertNotDispatched(MembershipCreated::class);

        $this->assertDatabaseHas('transactions', [
            'id' => $pendingRecallTransactionId,
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'source' => 'kiosk_pending_recall',
            'status' => 'awaiting_reception_payment',
            'payment_status' => 'pending',
            'staff_id' => null,
        ]);

        $memberPin = '12345';
        $member->forceFill(['pin_code' => Hash::make($memberPin)])->save();

        $blockedSignInResponse = $this->postJson(
            "/api/kiosk/{$checkInToken}/check-in/pin",
            ['pin' => $memberPin],
            ['X-Kiosk-Secret' => $checkInSecret, 'X-Terminal-Id' => 'check-in-terminal-1']
        );

        $blockedSignInResponse->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('failure_reason', 'awaiting_reception_payment')
            ->assertJsonPath('message', 'You are yet to complete your payment at reception.');

        $pendingRecallsResponse = $this->getJson(
            "/api/kiosk/{$posToken}/pos/pending-recalls?limit=10",
            ['X-Kiosk-Secret' => $posSecret]
        );

        $pendingRecallsResponse->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $pendingRecall = collect($pendingRecallsResponse->json('transactions'))
            ->firstWhere('id', $pendingRecallTransactionId);

        $this->assertNotNull($pendingRecall);
        $this->assertSame('pending_recall', data_get($pendingRecall, 'status'));
        $this->assertSame($member->id, (int) data_get($pendingRecall, 'customer.id'));
        $this->assertSame($membership->id, (int) data_get($pendingRecall, 'membership_id'));
        $this->assertSame('Membership - ' . $plan->name, (string) data_get($pendingRecall, 'items.0.name'));

        $finalizeResponse = $this->postJson(
            "/api/kiosk/{$posToken}/pos/transactions",
            [
                'recall_transaction_id' => $pendingRecallTransactionId,
                'payment_method' => 'cash',
                'amount_tendered' => 50.00,
            ],
            ['X-Kiosk-Secret' => $posSecret]
        );

        $finalizeResponse->assertOk()
            ->assertJson([
                'success' => true,
                'membership_renewed' => false,
                'membership_created' => false,
                'membership_activated' => true,
            ])
            ->assertJsonPath('transaction.id', $pendingRecallTransactionId);

        $membership->refresh();
        $this->assertSame('active', $membership->status);
        $this->assertSame('cash', $membership->payment_method);
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame(now()->addDays(30)->toDateString(), $membership->end_date?->toDateString());
        $this->assertNotNull($membership->last_payment_date);

        // Paid for the first time: the welcome email and the staff alert
        // go out now, once.
        Event::assertDispatchedTimes(MembershipCreated::class, 1);
        Event::assertDispatched(
            MembershipCreated::class,
            fn (MembershipCreated $event): bool => (int) $event->membership->id === (int) $membership->id,
        );

        $this->assertDatabaseHas('transactions', [
            'id' => $pendingRecallTransactionId,
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'cash',
            'status' => 'succeeded',
        ]);

        $pendingRecallsAfterPayment = $this->getJson(
            "/api/kiosk/{$posToken}/pos/pending-recalls?limit=10",
            ['X-Kiosk-Secret' => $posSecret]
        );
        $pendingRecallsAfterPayment->assertOk();
        $this->assertNull(
            collect($pendingRecallsAfterPayment->json('transactions'))
                ->firstWhere('id', $pendingRecallTransactionId)
        );

        $successfulSignInResponse = $this->postJson(
            "/api/kiosk/{$checkInToken}/check-in/pin",
            ['pin' => $memberPin],
            ['X-Kiosk-Secret' => $checkInSecret, 'X-Terminal-Id' => 'check-in-terminal-1']
        );

        $successfulSignInResponse->assertOk()
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function delayed_reception_payment_for_single_session_registration_uses_payment_day_for_membership_window(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-16 09:30:00'));

        $gym = Gym::factory()->create([
            'gym_package_id' => $this->createKioskPackage()->id,
        ]);

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'name' => 'Single Session Pass',
            'price' => 12.99,
            'currency' => 'GBP',
            'billing_period' => 'per_session',
            'billing_interval' => 1,
        ]);

        $registrationLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
        ]);

        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $staff->id,
        ]);

        $email = 'single.session.delay@example.com';
        $registrationResponse = $this->postJson(
            "/api/kiosk/{$registrationLink->token()}/register/member",
            array_merge($this->registrationPayload($plan->id, $email), [
                'pay_at_reception' => true,
            ]),
            ['X-Kiosk-Secret' => (string) $registrationLink->secret()]
        );

        $registrationResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership.status', Membership::STATUS_AWAITING_RECEPTION_PAYMENT);

        $pendingRecallTransactionId = (int) $registrationResponse->json('pending_recall.transaction_id');
        $this->assertGreaterThan(0, $pendingRecallTransactionId);

        $member = User::query()->where('email', $email)->firstOrFail();
        $membership = Membership::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->where('membership_plan_id', $plan->id)
            ->firstOrFail();

        $this->assertSame('2026-03-16', optional($membership->start_date)->toDateString());
        $this->assertSame('2026-03-16', optional($membership->end_date)->toDateString());

        Carbon::setTestNow(Carbon::parse('2026-03-31 11:45:00'));

        $finalizeResponse = $this->postJson(
            "/api/kiosk/{$posLink->token()}/pos/transactions",
            [
                'recall_transaction_id' => $pendingRecallTransactionId,
                'payment_method' => 'cash',
                'amount_tendered' => 20.00,
            ],
            ['X-Kiosk-Secret' => (string) $posLink->secret()]
        );

        $finalizeResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership_renewed', false)
            ->assertJsonPath('membership_activated', true);

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertSame('2026-03-31', optional($membership->start_date)->toDateString());
        $this->assertSame('2026-03-31', optional($membership->end_date)->toDateString());

        Carbon::setTestNow();
    }

    #[Test]
    public function paid_registration_accepts_pay_at_reception_without_provider_payment_tokens(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->createKioskPackage()->id,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 29.99,
            'currency' => 'GBP',
        ]);

        $registrationLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
        ]);

        $registrationToken = (string) $registrationLink->token();
        $registrationSecret = (string) $registrationLink->secret();

        $response = $this->postJson(
            "/api/kiosk/{$registrationToken}/register/member",
            array_merge($this->registrationPayload($plan->id, 'pay.reception.only@example.com'), [
                'pay_at_reception' => true,
            ]),
            ['X-Kiosk-Secret' => $registrationSecret]
        );

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership.status', 'awaiting_reception_payment')
            ->assertJsonPath('pending_recall.status', 'pending_recall');
    }

    #[Test]
    public function pos_recall_finalization_uses_the_membership_plan_staff_selected_in_the_cart(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->createKioskPackage()->id,
        ]);

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $weeklyPlan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'name' => 'Weekly',
            'price' => 15.00,
            'currency' => 'GBP',
            'billing_period' => 'weekly',
            'billing_interval' => 1,
        ]);

        $yearlyPlan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'name' => 'Yearly',
            'price' => 240.00,
            'currency' => 'GBP',
            'billing_period' => 'yearly',
            'billing_interval' => 1,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $yearlyPlan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'next_billing_date' => now()->subDay()->toDateString(),
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $staff->id,
        ]);

        $handoffResponse = $this->postJson(
            "/api/kiosk/{$checkInLink->token()}/check-in/renewal/pay-at-reception",
            [
                'membership_id' => $membership->id,
                'membership_plan_id' => $weeklyPlan->id,
                // The pass a PIN, fingerprint or QR sign-in hands the renewal panel.
                'renewal_token' => (function () use ($gym, $membership, $checkInLink): string {
                    $controller = app(\App\Http\Controllers\KioskController::class);
                    $method = new \ReflectionMethod($controller, 'withKioskRenewalToken');

                    return (string) $method->invoke($controller, ['membership' => ['id' => $membership->id]], $gym, $checkInLink->token())['renewal_token'];
                })(),
            ],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret()]
        );

        $handoffResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pending_recall.items.0.membership_plan_id', $weeklyPlan->id)
            ->assertJsonPath('pending_recall.total_amount', 15);

        $pendingRecallTransactionId = (int) $handoffResponse->json('pending_recall.id');
        $this->assertGreaterThan(0, $pendingRecallTransactionId);

        $finalizeResponse = $this->postJson(
            "/api/kiosk/{$posLink->token()}/pos/transactions",
            [
                'customer_id' => $member->id,
                'recall_transaction_id' => $pendingRecallTransactionId,
                'items' => [
                    [
                        'product_id' => null,
                        'membership_plan_id' => $yearlyPlan->id,
                        'item_type' => 'membership',
                        'name' => 'Membership renewal - Yearly',
                        'quantity' => 1,
                        'unit_price' => 240.00,
                        'tax_rate' => 0,
                    ],
                ],
                'payment_method' => 'cash',
                'amount_tendered' => 240.00,
            ],
            ['X-Kiosk-Secret' => (string) $posLink->secret()]
        );

        $finalizeResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership_renewed', true)
            ->assertJsonPath('transaction.total_amount', '240.00')
            ->assertJsonPath('transaction.items.0.membership_plan_id', $yearlyPlan->id)
            ->assertJsonPath('transaction.items.0.name', 'Membership renewal - Yearly');

        $membership->refresh();
        $this->assertSame((int) $yearlyPlan->id, (int) $membership->membership_plan_id);
        $this->assertSame('cash', $membership->payment_method);
        $this->assertFalse((bool) $membership->auto_renew);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'cash',
            'amount' => 240.00,
            'status' => 'succeeded',
        ]);

        $receiptResponse = $this->get(
            "/kiosk/{$posLink->token()}/pos/transactions/{$pendingRecallTransactionId}/receipt",
            ['X-Kiosk-Secret' => (string) $posLink->secret()]
        );

        $receiptResponse->assertOk()
            ->assertSeeInOrder([
                'Membership renewal - Yearly',
                '£240.00',
                'Subtotal:',
                '£240.00',
                'TOTAL:',
                '£240.00',
            ], false);
    }

    /**
     * Reception recalls the order the member started at the kiosk and takes
     * the cash.
     *
     * A cash sale never reaches the online checkout endpoint - the till queues
     * it and the flush posts it - so the queue has to route a recalled kiosk
     * order the same way that endpoint does. While it did not, the flush rang
     * a second sale up beside the one from the kiosk: the member stayed on
     * awaiting_reception_payment after paying, the original order sat pending
     * for ever, and the takings reported as a custom amount instead of a
     * membership because the new line carried no plan.
     */
    #[Test]
    public function a_kiosk_order_recalled_and_paid_in_cash_settles_the_original_sale(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->createKioskPackage()->id,
            'currency' => 'GBP',
        ]);

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'name' => 'Day Pass',
            'price' => 5.00,
            'currency' => 'GBP',
        ]);

        $registrationLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
        ]);

        $email = 'day.pass.recall@example.com';
        $registrationPayload = $this->registrationPayload($plan->id, $email);
        $registrationPayload['pay_at_reception'] = true;

        $registrationResponse = $this->postJson(
            "/api/kiosk/{$registrationLink->token()}/register/member",
            $registrationPayload,
            ['X-Kiosk-Secret' => (string) $registrationLink->secret()]
        );

        $registrationResponse->assertCreated()
            ->assertJsonPath('membership.status', 'awaiting_reception_payment');

        $pendingRecallId = (int) $registrationResponse->json('pending_recall.transaction_id');
        $this->assertGreaterThan(0, $pendingRecallId);

        $member = User::query()->where('email', $email)->firstOrFail();
        $membership = Membership::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->firstOrFail();

        // What the register posts once the cashier has recalled the order and
        // taken the cash: the recalled sale's id in hold_sale_id, and the line
        // still carrying the plan it was rung at the kiosk for.
        $this->actingAs($staff)->postJson(
            '/pos/register/'.$till->id.'/sync',
            [
                'device_id' => 'dev-1',
                'events' => [[
                    'event_id' => 'evt-'.Str::random(10),
                    'event_type' => 'sale.checkout',
                    'sequence_no' => 1,
                    'payload' => [
                        'local_sale_id' => 'local-'.Str::random(10),
                        'customer_id' => $member->id,
                        'hold_sale_id' => $pendingRecallId,
                        'held_bill_id' => 'server-held-'.$pendingRecallId,
                        'items' => [[
                            'product_id' => null,
                            'membership_plan_id' => $plan->id,
                            'product_name' => 'Membership - Day Pass',
                            'quantity' => 1,
                            'unit_price' => 5.00,
                            'tax_rate_percent' => 0,
                        ]],
                        'payments' => [[
                            'method' => 'cash',
                            'amount' => 5.00,
                            'tendered' => 5.00,
                        ]],
                    ],
                ]],
            ]
        )->assertOk();

        // The order from the kiosk was settled, not left behind a second one.
        $this->assertSame(
            1,
            Transaction::query()->where('gym_id', $gym->id)->count(),
            'Paying a recalled kiosk order rang a second sale up beside it.'
        );

        $this->assertDatabaseHas('transactions', [
            'id' => $pendingRecallId,
            'status' => 'completed',
            'payment_status' => 'paid',
            'membership_id' => $membership->id,
            'user_id' => $member->id,
        ]);

        // The line keeps its plan, so the sale reports as a membership.
        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $pendingRecallId,
            'membership_plan_id' => $plan->id,
            'item_type' => 'membership',
        ]);

        $membership->refresh();
        $this->assertSame('active', $membership->status);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'cash',
            'amount' => 5.00,
            'status' => 'succeeded',
        ]);

        // And the owner finds it under Memberships on the revenue report
        // rather than in Other, which is how this was noticed at all.
        $categories = collect(
            app(RevenueReportPayload::class)->build($gym, ['preset' => 'today'])['category_breakdown']['items']
        )->pluck('amount', 'key');

        $this->assertSame(5.0, (float) $categories->get('memberships'));
        $this->assertNull($categories->get('other'));
    }

    /**
     * A member whose last payment failed is on a plan the gym has since hidden.
     * The kiosk renews them on that plan anyway (a missed payment is settled
     * on the plan it was for), and they choose to pay at reception.
     *
     * The till recalls the order and posts the line with its plan on it. That
     * is the plan already on the order, so nothing about it has changed and
     * the server must not look it up again as if staff had picked it: a hidden
     * plan fails that lookup, and the sale was refused after the card had been
     * charged or the cash put in the drawer.
     */
    #[Test]
    public function a_recalled_renewal_on_a_hidden_plan_is_settled_at_the_till(): void
    {
        [$gym, $staff, $till] = $this->tillGym();

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $hiddenPlan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => false,
            'name' => 'Legacy monthly',
            'price' => 30.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $hiddenPlan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'card',
            'start_date' => today()->subMonths(2)->toDateString(),
            'next_billing_date' => today()->toDateString(),
        ]);
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now(),
            'last_payment_failure_reason' => 'The card was declined.',
        ])->save();

        $pendingRecallId = $this->handRenewalToReception($gym, $membership, $hiddenPlan->id);

        $this->payRecalledRenewalAtTill($staff, $till, $member, $pendingRecallId, $hiddenPlan->id, 30.00)
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseHas('transactions', [
            'id' => $pendingRecallId,
            'payment_status' => 'paid',
            'membership_id' => $membership->id,
        ]);
        $this->assertSame(1, Transaction::query()->where('gym_id', $gym->id)->count());

        $membership->refresh();
        $this->assertFalse($membership->isPastDue(), 'The missed payment was taken at the till and must be cleared.');
        $this->assertSame((int) $hiddenPlan->id, (int) $membership->membership_plan_id);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'cash',
            'amount' => 30.00,
            'status' => 'succeeded',
        ]);
    }

    /**
     * The gym puts the price up between the member handing the renewal to
     * reception and paying for it. The till charges what the kiosk agreed with
     * the member, so the order has to stay at that price. Re-pricing it on the
     * server at the new figure left the payment short of the sale: the sale
     * was refused and the membership kept waiting on reception.
     */
    #[Test]
    public function a_recalled_renewal_keeps_the_price_agreed_at_the_kiosk(): void
    {
        [$gym, $staff, $till] = $this->tillGym();

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'name' => 'Monthly',
            'price' => 30.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'next_billing_date' => now()->subDay()->toDateString(),
        ]);

        $pendingRecallId = $this->handRenewalToReception($gym, $membership, $plan->id);

        $plan->update(['price' => 35.00]);

        $this->payRecalledRenewalAtTill($staff, $till, $member, $pendingRecallId, $plan->id, 30.00)
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseHas('transactions', [
            'id' => $pendingRecallId,
            'payment_status' => 'paid',
            'total_amount' => 30.00,
        ]);
        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $pendingRecallId,
            'membership_plan_id' => $plan->id,
            'unit_price' => 30.00,
        ]);

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertFalse($membership->isAwaitingReceptionPayment());
    }

    /**
     * Paying a recalled kiosk order settles the order as it was placed. A
     * bottle of water added at the till was on no sale, and the extra 1.00
     * was written down as change handed back.
     */
    #[Test]
    public function a_recalled_order_with_a_product_added_at_the_till_is_refused(): void
    {
        [$staff, $till, $member, $membership, $plan, $pendingRecallId] = $this->renewalWaitingAtTheTill();
        $endsBefore = $membership->fresh()->end_date?->toDateString();

        $response = $this->actingAs($staff)->postJson('/pos/register/'.$till->id.'/orders/checkout', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'hold_sale_id' => $pendingRecallId,
            'items' => [
                [
                    'membership_plan_id' => $plan->id,
                    'product_name' => 'Membership renewal',
                    'quantity' => 1,
                    'unit_price' => 30.00,
                    'tax_rate_percent' => 0,
                    'price_includes_tax' => false,
                ],
                [
                    'product_name' => 'Water',
                    'quantity' => 1,
                    'unit_price' => 1.00,
                    'tax_rate_percent' => 0,
                    'price_includes_tax' => true,
                ],
            ],
            'payments' => [['method' => 'cash', 'amount' => 31.00, 'tendered' => 31.00]],
            'total' => 31.00,
        ]);

        $response->assertStatus(422)->assertJson(['ok' => false]);
        $this->assertStringContainsString(
            'This order is for 30.00 but the till rang up 31.00',
            (string) $response->json('message')
        );

        $this->assertRecalledOrderStillUnpaid($pendingRecallId, $membership, $endsBefore);
    }

    /**
     * Two periods rung up on a recalled order gave the member one and wrote
     * the second payment down as change.
     */
    #[Test]
    public function a_recalled_order_raised_to_two_periods_at_the_till_is_refused(): void
    {
        [$staff, $till, $member, $membership, $plan, $pendingRecallId] = $this->renewalWaitingAtTheTill();
        $endsBefore = $membership->fresh()->end_date?->toDateString();

        $response = $this->actingAs($staff)->postJson('/pos/register/'.$till->id.'/orders/checkout', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'hold_sale_id' => $pendingRecallId,
            'items' => [[
                'membership_plan_id' => $plan->id,
                'product_name' => 'Membership renewal',
                'quantity' => 2,
                'unit_price' => 30.00,
                'tax_rate_percent' => 0,
                'price_includes_tax' => false,
            ]],
            'payments' => [['method' => 'cash', 'amount' => 60.00, 'tendered' => 60.00]],
            'total' => 60.00,
        ]);

        $response->assertStatus(422)->assertJson(['ok' => false]);

        $this->assertRecalledOrderStillUnpaid($pendingRecallId, $membership, $endsBefore);
    }

    /**
     * A 30.00 monthly renewal the member sent to reception from the kiosk.
     *
     * @return array{0: User, 1: PosRegister, 2: User, 3: Membership, 4: MembershipPlan, 5: int}
     */
    private function renewalWaitingAtTheTill(): array
    {
        [$gym, $staff, $till] = $this->tillGym();

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'name' => 'Monthly',
            'price' => 30.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'next_billing_date' => now()->subDay()->toDateString(),
        ]);

        $pendingRecallId = $this->handRenewalToReception($gym, $membership, $plan->id);

        return [$staff, $till, $member, $membership, $plan, $pendingRecallId];
    }

    private function assertRecalledOrderStillUnpaid(int $pendingRecallId, Membership $membership, ?string $endsBefore): void
    {
        $this->assertDatabaseHas('transactions', [
            'id' => $pendingRecallId,
            'payment_status' => 'pending',
            'total_amount' => 30.00,
        ]);
        $this->assertDatabaseMissing('payments', ['transaction_id' => $pendingRecallId]);
        $this->assertSame($endsBefore, $membership->fresh()->end_date?->toDateString());
    }

    /**
     * @return array{0: Gym, 1: User, 2: PosRegister}
     */
    private function tillGym(): array
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->createKioskPackage()->id,
            'currency' => 'GBP',
        ]);

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        return [$gym, $staff, $till];
    }

    /**
     * The member signs in at the kiosk and chooses to pay at reception.
     * Returns the id of the order reception will recall.
     */
    private function handRenewalToReception(Gym $gym, Membership $membership, int $planId): int
    {
        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $controller = app(\App\Http\Controllers\KioskController::class);
        $method = new \ReflectionMethod($controller, 'withKioskRenewalToken');
        $renewalToken = (string) $method->invoke(
            $controller,
            ['membership' => ['id' => $membership->id]],
            $gym,
            $checkInLink->token()
        )['renewal_token'];

        $response = $this->postJson(
            "/api/kiosk/{$checkInLink->token()}/check-in/renewal/pay-at-reception",
            [
                'membership_id' => $membership->id,
                'membership_plan_id' => $planId,
                'renewal_token' => $renewalToken,
            ],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret()]
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pending_recall.items.0.membership_plan_id', $planId);

        $pendingRecallId = (int) $response->json('pending_recall.id');
        $this->assertGreaterThan(0, $pendingRecallId);

        return $pendingRecallId;
    }

    /**
     * What the till posts once the cashier has recalled the order from the
     * Order Hub and taken the cash: the order's id, the member on it, and the
     * line as it came back, plan and agreed price included.
     */
    private function payRecalledRenewalAtTill(
        User $staff,
        PosRegister $till,
        User $member,
        int $pendingRecallId,
        int $planId,
        float $amount
    ): \Illuminate\Testing\TestResponse {
        return $this->actingAs($staff)->postJson(
            '/pos/register/'.$till->id.'/orders/checkout',
            [
                'cart_id' => 'cart-'.Str::random(10),
                'customer_id' => $member->id,
                'hold_sale_id' => $pendingRecallId,
                'items' => [[
                    'membership_plan_id' => $planId,
                    'product_name' => 'Membership renewal',
                    'quantity' => 1,
                    'unit_price' => $amount,
                    'tax_rate_percent' => 0,
                    'price_includes_tax' => false,
                ]],
                'payments' => [['method' => 'cash', 'amount' => $amount, 'tendered' => $amount]],
                'total' => $amount,
            ]
        );
    }

    private function createKioskPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'kiosk-test-' . uniqid(),
            'name' => 'Kiosk test package',
            'description' => 'Kiosk test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'epos' => true,
                'kiosk_pin' => true,
                'fingerprint' => false,
            ],
            'limits' => [
                'non_pos_kiosk_licenses' => 2,
                'kiosk_pos_licenses' => 1,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function registrationPayload(int $membershipPlanId, string $email): array
    {
        return [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => $email,
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'John Doe',
            'emergency_contact_phone' => '+447700900001',
            'marketing_consent' => false,
            'transactional_consent' => true,
            'waiver_accepted' => true,
            'membership_plan_id' => $membershipPlanId,
            'photo_data' => 'data:image/jpeg;base64,' . base64_encode('fake-image-bytes'),
        ];
    }
}
