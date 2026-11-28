<?php

namespace Tests\Feature;

use App\Models\BillingIntent;
use App\Models\CheckIn;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\StripeTerminalReader;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\MembershipBillingStateService;
use App\Services\Pos\PosSaleService;
use App\Services\StripeTerminalPaymentService;
use App\Services\TenantContext;
use App\Services\TransactionService;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Review findings on the door, registration and classes kiosks: who a typed
 * email or number can reveal or act for, who can leave through a linked
 * gym's terminal, and card money that must be recorded exactly once.
 */
class KioskDoorReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_kiosk_door']);

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    // R7-28 -------------------------------------------------------------

    #[Test]
    public function typing_an_email_at_the_kiosk_does_not_say_whose_account_it_is(): void
    {
        $gym = $this->kioskGym();
        $plan = $this->plan($gym);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Priya',
            'last_name' => 'Secretname',
            'email' => 'priya@example.test',
            'photo_path' => 'member-photos/1/priya.jpg',
        ]);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDay()->toDateString(),
        ]);
        $link = $this->link($gym, KioskLink::TYPE_REGISTRATION);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member/email-check',
            ['email' => 'priya@example.test'],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)
            ->assertJson(['can_register' => false, 'existing_member' => true, 'renewal' => null])
            ->assertJsonMissingPath('member')
            ->assertJsonMissingPath('existing_member_id');
        $this->assertStringNotContainsString('Secretname', (string) $response->getContent());
        $this->assertStringNotContainsString('/photo', (string) $response->getContent());
    }

    // R7-60 -------------------------------------------------------------

    #[Test]
    public function a_visitor_who_gave_an_email_on_the_guest_form_can_join_at_the_kiosk(): void
    {
        $gym = $this->kioskGym();
        $plan = $this->plan($gym, ['price' => 0]);

        // The member who brought them typed the name on the guest form.
        $visit = app(CheckInService::class)->guestCheckIn($gym->id, [
            'name' => "Dave's mate",
            'email' => 'gina@example.test',
            'transactional_consent' => true,
        ]);
        $placeholderId = (int) $visit->user_id;
        $this->assertGreaterThan(0, $placeholderId);
        TenantContext::clearCurrentGym();
        User::query()->withoutGlobalScopes()->whereKey($placeholderId)->update(['email_verified_at' => now()->subMinutes(30)]);

        // They train as a guest, then join before they leave.
        $this->travel(1)->hours();

        $link = $this->link($gym, KioskLink::TYPE_REGISTRATION);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret()];

        $this->postJson('/api/kiosk/'.$link->token().'/register/member/email-check', ['email' => 'gina@example.test'], $headers)
            ->assertOk()
            ->assertJson(['can_register' => true, 'existing_member' => false]);

        $this->postJson('/api/kiosk/'.$link->token().'/register/member', [
            'first_name' => 'Gina',
            'last_name' => 'Joiner',
            'email' => 'gina@example.test',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Joiner',
            'emergency_contact_phone' => '+447700900001',
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
            'membership_plan_id' => $plan->id,
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes'),
        ], $headers)->assertCreated()->assertJsonPath('success', true);

        // The guest record became their account; no second one with the same email.
        $accounts = User::query()->withoutGlobalScopes()->where('gym_id', $gym->id)->where('email', 'gina@example.test')->get();
        $this->assertCount(1, $accounts);
        $account = $accounts->first();
        $this->assertSame($placeholderId, (int) $account->id);
        $this->assertSame('Joiner', $account->last_name);
        // The name the door greets them by and reception bills, not the guest form's.
        $this->assertSame('Gina Joiner', $account->name);
        $this->assertTrue(Membership::query()->withoutGlobalScopes()->where('user_id', $placeholderId)->exists());
        // Joined today, not on the day of the guest visit.
        $this->assertTrue($account->created_at->gte(now()->subMinute()));
        // A sign-up that did not ask for a code again keeps the verified email.
        $this->assertNotNull($account->email_verified_at);

        // The guest visit is over, so their first PIN is not refused as
        // "already signed in".
        $this->assertNotNull(CheckIn::query()->withoutGlobalScopes()->findOrFail($visit->id)->checked_out_at);
        TenantContext::clearCurrentGym();
        $door = $this->link($gym, KioskLink::TYPE_CHECK_IN);
        $this->postJson('/api/kiosk/'.$door->token().'/check-in/pin', [
            'pin' => (string) $account->revealed_pin,
        ], ['X-Kiosk-Secret' => (string) $door->secret(), 'X-Terminal-Id' => 'door-1'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('member.name', 'Gina Joiner');
    }

    // R7-56 -------------------------------------------------------------

    #[Test]
    public function paying_on_the_reader_after_pay_at_reception_settles_the_reception_bill(): void
    {
        [$gym, $plan, $link] = $this->readerGym();
        $membership = $this->pastDueMembership($gym, $plan);

        $recallId = $this->payAtReception($gym, $link, $membership, $plan);
        $this->assertTrue($membership->fresh()->isPastDue(), 'A missed payment stays past due while it waits for reception.');

        $reference = $this->startReaderRenewal($link, $membership, $plan);
        $this->stubSucceededPaymentIntent();

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/complete', [
            'provider' => 'stripe_reader',
            'payment_token' => $reference,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
        ], ['X-Kiosk-Secret' => (string) $link->secret()])->assertOk()->assertJsonPath('success', true);

        // The one bill is the paid sale. Nothing is left for reception to charge.
        $this->assertDatabaseHas('transactions', ['id' => $recallId, 'payment_status' => 'paid']);
        $this->assertSame(1, Transaction::query()->withoutGlobalScopes()->where('gym_id', $gym->id)->count());
        $this->assertSame(0, $this->openReceptionBills($gym));
        $this->assertFalse($membership->fresh()->isPastDue());
        $this->assertSame(1, Payment::query()->withoutGlobalScopes()->where('provider_payment_id', 'pi_reader_1')->count());
    }

    #[Test]
    public function a_missed_payment_settled_another_way_voids_the_reception_bill(): void
    {
        [$gym, $plan, $link] = $this->readerGym();
        $membership = $this->pastDueMembership($gym, $plan);
        $recallId = $this->payAtReception($gym, $link, $membership, $plan);
        TenantContext::clearCurrentGym();

        // A Direct Debit retry (or the portal, or staff) pays the missed period.
        app(MembershipBillingStateService::class)->recordSuccess($membership->fresh());

        $bill = Transaction::query()->withoutGlobalScopes()->findOrFail($recallId);
        $this->assertSame('voided', (string) $bill->status);
        $this->assertSame('pending', (string) $bill->payment_status);
        $this->assertSame(0, $this->openReceptionBills($gym));

        // A till that already had the bill open cannot ring it up now.
        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        try {
            app(PosSaleService::class)->ringUp($gym, $staff, [
                'customer_id' => $membership->user_id,
                'recall_transaction_id' => $recallId,
                'payment_method' => 'cash',
                'amount_tendered' => 30.00,
            ]);
            $this->fail('A voided reception bill was rung up.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already paid another way', $e->getMessage());
        }
        $this->assertSame('pending', (string) Transaction::query()->withoutGlobalScopes()->findOrFail($recallId)->payment_status);
        $this->assertSame(0, Payment::query()->withoutGlobalScopes()->where('transaction_id', $recallId)->count());
    }

    #[Test]
    public function a_lapsed_membership_renewed_at_the_till_voids_only_the_kiosk_renewal_bill(): void
    {
        [$gym, $plan, $link] = $this->readerGym();
        $membership = $this->expiredMembership($gym, $plan);
        $renewalBill = $this->payAtReception($gym, $link, $membership, $plan);
        TenantContext::clearCurrentGym();
        $this->assertTrue($membership->fresh()->isAwaitingReceptionPayment());

        // Bills for other things handed to the same till, on the same membership.
        $signUpBill = $this->receptionBill($gym, $membership, 'kiosk_member_registration');
        $staffSaleBill = $this->receptionBill($gym, $membership, 'staff_membership_sale');

        // Reception sells the renewal as a new sale instead of recalling the bill.
        $grant = new \ReflectionMethod(PosSaleService::class, 'grantPaidMembershipTime');
        $grant->invoke(app(PosSaleService::class), $membership->fresh(), 1, false);

        $this->assertSame(Membership::STATUS_ACTIVE, (string) $membership->fresh()->status);
        $this->assertSame('voided', (string) Transaction::query()->withoutGlobalScopes()->findOrFail($renewalBill)->status);
        $this->assertNotSame('voided', (string) Transaction::query()->withoutGlobalScopes()->findOrFail($signUpBill)->status);
        $this->assertNotSame('voided', (string) Transaction::query()->withoutGlobalScopes()->findOrFail($staffSaleBill)->status);
    }

    #[Test]
    public function the_repair_voids_a_reception_bill_already_paid_another_way_and_keeps_one_still_owed(): void
    {
        [$gym, $plan, $link] = $this->readerGym();
        $settled = $this->pastDueMembership($gym, $plan);
        $settledBill = $this->payAtReception($gym, $link, $settled, $plan);
        $owing = $this->pastDueMembership($gym, $plan);
        $owingBill = $this->payAtReception($gym, $link, $owing, $plan);
        TenantContext::clearCurrentGym();

        // The state the bug left behind: paid at the kiosk, bill still open.
        $this->travel(1)->minutes();
        $settled->forceFill(['billing_state' => Membership::BILLING_OK, 'past_due_since' => null])->save();
        Payment::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $settled->user_id,
            'membership_id' => $settled->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'pi_paid_elsewhere',
            'amount' => 30.00,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
        ]);

        $migration = require base_path('database/migrations/2026_09_27_210000_void_kiosk_reception_bills_already_paid_another_way.php');
        $migration->up();
        $migration->up();

        $this->assertSame('voided', (string) Transaction::query()->withoutGlobalScopes()->findOrFail($settledBill)->status);
        $this->assertNotSame('voided', (string) Transaction::query()->withoutGlobalScopes()->findOrFail($owingBill)->status);
    }

    // R7-57 -------------------------------------------------------------

    #[Test]
    public function the_server_records_a_reader_renewal_the_kiosk_never_finished_and_only_once(): void
    {
        [$gym, $plan, $link] = $this->readerGym();
        $membership = $this->expiredMembership($gym, $plan);

        $reference = $this->startReaderRenewal($link, $membership, $plan);
        $this->stubSucceededPaymentIntent();

        // The tablet sees the card go through, then drops off the network
        // before it records the renewal.
        $this->pollReaderPayment($link, $reference)->assertJsonPath('succeeded', true);
        TenantContext::clearCurrentGym();

        // The kiosk gets the first few minutes to finish it itself.
        $this->travel(2)->minutes();
        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);
        TenantContext::clearCurrentGym();
        $this->assertSame(0, Payment::query()->withoutGlobalScopes()->where('provider_payment_id', 'pi_reader_1')->count());

        $this->travel(4)->minutes();
        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);
        TenantContext::clearCurrentGym();

        $payments = Payment::query()->withoutGlobalScopes()->where('provider_payment_id', 'pi_reader_1')->get();
        $this->assertCount(1, $payments);
        $this->assertSame((int) $membership->id, (int) $payments->first()->membership_id);
        $this->assertSame('server_after_kiosk_did_not_finish', data_get($payments->first()->metadata, 'recorded_by'));
        $this->assertNotSame(Membership::STATUS_EXPIRED, (string) Membership::query()->withoutGlobalScopes()->findOrFail($membership->id)->status);

        // The tablet comes back and asks again: it is told it worked.
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/complete', [
            'provider' => 'stripe_reader',
            'payment_token' => $reference,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
        ], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('outcome', 'already_recorded');
        TenantContext::clearCurrentGym();

        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);

        $this->assertSame(1, Payment::query()->withoutGlobalScopes()->where('provider_payment_id', 'pi_reader_1')->count());
        $this->assertSame(1, Transaction::query()->withoutGlobalScopes()->where('gym_id', $gym->id)->count());
    }

    #[Test]
    public function the_server_does_not_record_a_reader_renewal_staff_refunded_in_stripe(): void
    {
        [$gym, $plan, $link] = $this->readerGym();
        $membership = $this->expiredMembership($gym, $plan);

        $reference = $this->startReaderRenewal($link, $membership, $plan);
        $this->stubSucceededPaymentIntent();
        $this->pollReaderPayment($link, $reference)->assertJsonPath('succeeded', true);
        TenantContext::clearCurrentGym();

        // Staff gave the money back in Stripe before anything was recorded.
        $this->stubSucceededPaymentIntent(amountRefunded: 3000);
        $this->travel(6)->minutes();
        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);
        TenantContext::clearCurrentGym();

        $this->assertSame(0, Payment::query()->withoutGlobalScopes()->where('provider_payment_id', 'pi_reader_1')->count());
        $this->assertSame(Membership::STATUS_EXPIRED, (string) Membership::query()->withoutGlobalScopes()->findOrFail($membership->id)->status);
    }

    #[Test]
    public function a_tap_the_kiosk_stopped_waiting_for_is_looked_up_then_recorded_after_the_kiosk_had_its_turn(): void
    {
        [$gym, $plan, $link] = $this->readerGym();
        $membership = $this->expiredMembership($gym, $plan);

        $this->startReaderRenewal($link, $membership, $plan);
        $this->stubSucceededPaymentIntent();
        TenantContext::clearCurrentGym();
        $intent = fn (): BillingIntent => BillingIntent::query()->withoutGlobalScopes()->where('provider_billing_request_id', 'pi_reader_1')->firstOrFail();

        // The reader is still waiting for a card: the kiosk is asking, not us.
        $this->travel(1)->minutes();
        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);
        TenantContext::clearCurrentGym();
        $this->assertNotSame(StripeTerminalPaymentService::STATUS_SUCCEEDED, (string) $intent()->status);

        // Its time is up and nobody asked again. Stripe says a card was
        // tapped at the last moment: noted, but the kiosk still gets its turn.
        $this->travel(3)->minutes();
        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);
        TenantContext::clearCurrentGym();
        $this->assertSame(StripeTerminalPaymentService::STATUS_SUCCEEDED, (string) $intent()->status);
        $this->assertSame(0, Payment::query()->withoutGlobalScopes()->where('provider_payment_id', 'pi_reader_1')->count());

        $this->travel(6)->minutes();
        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);
        TenantContext::clearCurrentGym();
        $this->assertSame(1, Payment::query()->withoutGlobalScopes()->where('provider_payment_id', 'pi_reader_1')->count());
        $this->assertEmpty(data_get($intent()->metadata, 'needs_staff_at'));
    }

    #[Test]
    public function a_paid_sign_up_the_kiosk_never_finished_is_flagged_once_the_kiosk_had_its_turn_and_cleared_when_recorded(): void
    {
        [$gym, $plan] = $this->readerGym();
        TenantContext::clearCurrentGym();

        // The card went through a minute ago; the tablet is still sending the form.
        $intent = BillingIntent::query()->withoutGlobalScopes()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => StripeTerminalPaymentService::PROVIDER,
            'flow_type' => StripeTerminalPaymentService::FLOW_REGISTRATION,
            'status' => StripeTerminalPaymentService::STATUS_SUCCEEDED,
            'amount' => 30.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'pi_sign_up_1',
            'expires_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
            'metadata' => ['collection_mode' => 'server'],
        ]);
        $intent->forceFill(['created_at' => now()->subMinutes(5)])->save();

        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);
        $this->assertEmpty(data_get($intent->fresh()->metadata, 'needs_staff_at'));

        $this->travel(6)->minutes();
        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);
        $this->assertNotEmpty(data_get($intent->fresh()->metadata, 'needs_staff_at'));

        // The tablet got through in the end.
        Payment::query()->create([
            'gym_id' => $gym->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'pi_sign_up_1',
            'amount' => 30.00,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
        ]);
        $this->artisan('kiosk:record-reader-renewals')
            ->expectsOutputToContain('No unrecorded kiosk card reader payments.')
            ->assertExitCode(0);
        $this->assertEmpty(data_get($intent->fresh()->metadata, 'needs_staff_at'));
        $this->assertNotEmpty(data_get($intent->fresh()->metadata, 'needs_staff_resolved_at'));
    }

    #[Test]
    public function a_reader_renewal_paid_for_another_way_meanwhile_is_flagged_not_renewed_twice(): void
    {
        [$gym, $plan, $link] = $this->readerGym();
        $membership = $this->expiredMembership($gym, $plan);

        $reference = $this->startReaderRenewal($link, $membership, $plan);
        $this->stubSucceededPaymentIntent();
        $this->pollReaderPayment($link, $reference)->assertJsonPath('succeeded', true);
        TenantContext::clearCurrentGym();

        // Reception renewed them by hand before the server caught up.
        $endDate = now()->addMonth()->toDateString();
        Membership::query()->withoutGlobalScopes()->whereKey($membership->id)->update([
            'status' => Membership::STATUS_ACTIVE,
            'end_date' => $endDate,
            'next_billing_date' => $endDate,
            'expired_at' => null,
        ]);

        $this->travel(6)->minutes();
        $this->artisan('kiosk:record-reader-renewals')->assertExitCode(0);

        $this->assertSame(0, Payment::query()->withoutGlobalScopes()->where('provider_payment_id', 'pi_reader_1')->count());
        $intent = BillingIntent::query()->withoutGlobalScopes()->where('provider_billing_request_id', 'pi_reader_1')->firstOrFail();
        $this->assertNotEmpty(data_get($intent->metadata, 'needs_staff_at'));
        $this->assertSame($endDate, Membership::query()->withoutGlobalScopes()->findOrFail($membership->id)->end_date?->toDateString());
    }

    // R7-58 -------------------------------------------------------------

    #[Test]
    public function the_classes_kiosk_only_books_by_a_real_member_qr_code(): void
    {
        $gym = $this->kioskGym();
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'is_active' => true,
            'member_number' => 'M0042',
        ]);
        $schedule = $this->classSchedule($gym);
        $link = $this->link($gym, KioskLink::TYPE_CLASSES);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'classes-1'];
        $url = '/api/kiosk/'.$link->token().'/classes/book/qr';

        foreach (['M0042', (string) $member->id] as $typed) {
            $this->postJson($url, [
                'class_schedule_id' => $schedule->id,
                'qr_code' => $typed,
                'qr_entry_mode' => 'manual',
            ], $headers)->assertStatus(400)->assertJsonPath('success', false);
        }
        $this->assertDatabaseMissing('class_bookings', ['user_id' => $member->id]);

        $this->postJson($url, [
            'class_schedule_id' => $schedule->id,
            'qr_code' => MemberQrPayload::build((int) $member->id, (int) $gym->id),
            'qr_entry_mode' => 'scanner',
        ], $headers)->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('class_bookings', ['user_id' => $member->id, 'class_schedule_id' => $schedule->id]);
    }

    #[Test]
    public function wrong_typed_codes_at_the_classes_kiosk_run_out_but_a_card_scan_still_books(): void
    {
        $gym = $this->kioskGym();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member', 'is_active' => true]);
        $schedule = $this->classSchedule($gym);
        $link = $this->link($gym, KioskLink::TYPE_CLASSES);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'classes-1'];
        $url = '/api/kiosk/'.$link->token().'/classes/book/qr';

        // More room than the five PIN tries before it locks.
        $statuses = [];
        for ($attempt = 0; $attempt < 22; $attempt++) {
            $statuses[] = $this->postJson($url, [
                'class_schedule_id' => $schedule->id,
                'qr_code' => (string) (1000 + $attempt),
            ], $headers)->getStatusCode();
        }

        $this->assertNotContains(429, array_slice($statuses, 0, 6));
        $this->assertContains(429, $statuses);

        // Somebody typing rubbish does not stop a member scanning their card.
        $this->postJson($url, [
            'class_schedule_id' => $schedule->id,
            'qr_code' => MemberQrPayload::build((int) $member->id, (int) $gym->id),
            'qr_entry_mode' => 'scanner',
        ], $headers)->assertOk()->assertJsonPath('success', true);
    }

    #[Test]
    public function a_class_pin_books_this_gyms_member_before_a_partner_gyms(): void
    {
        $package = $this->kioskPackage();
        $network = GymNetwork::query()->create([
            'name' => 'Shared network',
            'share_dataset' => true,
            'gym_package_id' => $package->id,
        ]);
        $partnerGym = $this->kioskGym($package, ['gym_network_id' => $network->id]);
        $gym = $this->kioskGym($package, ['gym_network_id' => $network->id]);

        // Created first, so it is the row a first-match lookup finds.
        $partnerMember = User::factory()->create([
            'gym_id' => $partnerGym->id,
            'role' => 'member',
            'is_active' => true,
            'pin_code' => User::encodePinForStorage('13579'),
        ]);
        $ownMember = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'is_active' => true,
            'pin_code' => User::encodePinForStorage('13579'),
        ]);

        $schedule = $this->classSchedule($gym);
        $link = $this->link($gym, KioskLink::TYPE_CLASSES);

        $this->postJson('/api/kiosk/'.$link->token().'/classes/book/pin', [
            'class_schedule_id' => $schedule->id,
            'pin' => '13579',
        ], ['X-Kiosk-Secret' => (string) $link->secret()])->assertOk()->assertJsonPath('member.id', $ownMember->id);

        $this->assertDatabaseMissing('class_bookings', ['user_id' => $partnerMember->id]);
    }

    // R7-59 -------------------------------------------------------------

    #[Test]
    public function a_visitor_can_sign_out_at_a_linked_gym_without_a_shared_dataset(): void
    {
        $package = $this->kioskPackage();
        $network = GymNetwork::query()->create([
            'name' => 'Two sites',
            'share_dataset' => false,
            'gym_package_id' => $package->id,
        ]);
        $signInGym = $this->kioskGym($package, ['gym_network_id' => $network->id]);
        $signOutGym = $this->kioskGym($package, ['gym_network_id' => $network->id]);

        $visit = CheckIn::createGuestCheckIn($signInGym->id, 'Vic Visitor', null, null, null, null, 'Acme', 'Delivery', 'delivery');
        $outLink = $this->link($signOutGym, KioskLink::TYPE_CHECK_OUT);

        $this->postJson('/api/kiosk/'.$outLink->token().'/check-out/guest', [
            'check_in_id' => $visit->id,
        ], ['X-Kiosk-Secret' => (string) $outLink->secret(), 'X-Terminal-Id' => 'out-1'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotNull(CheckIn::query()->withoutGlobalScopes()->findOrFail($visit->id)->checked_out_at);
    }

    #[Test]
    public function a_linked_gyms_member_can_sign_out_by_qr_where_they_signed_in(): void
    {
        $package = $this->kioskPackage();
        $network = GymNetwork::query()->create([
            'name' => 'Two sites',
            'share_dataset' => false,
            'gym_package_id' => $package->id,
        ]);
        $homeGym = $this->kioskGym($package, ['gym_network_id' => $network->id]);
        $visitedGym = $this->kioskGym($package, ['gym_network_id' => $network->id]);

        $member = User::factory()->member()->create(['gym_id' => $homeGym->id, 'is_active' => true]);
        $plan = $this->plan($homeGym, ['allows_linked_gym_access' => true, 'has_24_7_access' => true]);
        Membership::factory()->create([
            'gym_id' => $homeGym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => now()->addDays(20)->toDateString(),
        ]);

        $qr = MemberQrPayload::build((int) $member->id, (int) $homeGym->id);
        $visit = app(CheckInService::class)->checkInByQrCode($visitedGym->id, $qr);
        $this->assertSame((int) $visitedGym->id, (int) $visit->gym_id);
        TenantContext::clearCurrentGym();

        $outLink = $this->link($visitedGym, KioskLink::TYPE_CHECK_OUT);
        $this->postJson('/api/kiosk/'.$outLink->token().'/check-out/qr', [
            'qr_code' => $qr,
        ], ['X-Kiosk-Secret' => (string) $outLink->secret(), 'X-Terminal-Id' => 'out-1'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotNull(CheckIn::query()->withoutGlobalScopes()->findOrFail($visit->id)->checked_out_at);
    }

    // Fixtures ----------------------------------------------------------

    private function kioskPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'kiosk-door-'.strtolower(Str::random(8)),
            'name' => 'Kiosk door package',
            'description' => 'Kiosk door package',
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
                'kiosk_register_enabled' => true,
                'classes' => true,
                'classes_enabled' => true,
                'epos' => true,
                'fingerprint' => false,
            ],
            'limits' => [
                'non_pos_kiosk_licenses' => 5,
                'kiosk_register_licenses' => 5,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function kioskGym(?GymPackage $package = null, array $attributes = []): Gym
    {
        return Gym::factory()->create(array_merge([
            'gym_package_id' => ($package ?? $this->kioskPackage())->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ], $attributes));
    }

    private function link(Gym $gym, string $type, array $settings = []): KioskLink
    {
        return KioskLink::factory()->create(array_filter([
            'gym_id' => $gym->id,
            'type' => $type,
            'settings' => $settings ?: null,
        ], static fn ($value): bool => $value !== null));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function plan(Gym $gym, array $attributes = []): MembershipPlan
    {
        return MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 30.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ], $attributes));
    }

    private function classSchedule(Gym $gym): ClassSchedule
    {
        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'booking_opens_hours' => 48,
            'booking_closes_hours' => 0,
        ]);

        return ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(3),
            'status' => 'scheduled',
            'booked_count' => 0,
            'waitlist_count' => 0,
        ]);
    }

    /**
     * A gym on Stripe with a countertop reader beside its sign-in kiosk.
     *
     * @return array{Gym, MembershipPlan, KioskLink}
     */
    private function readerGym(): array
    {
        $gym = $this->kioskGym(null, [
            'country' => 'GB',
            'address_line_1' => '1 Test Street',
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_kiosk',
            'access_token' => 'sk_test_connected_account',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ],
        ]);

        $reader = StripeTerminalReader::query()->create([
            'gym_id' => $gym->id,
            'stripe_reader_id' => 'tmr_front_desk',
            'stripe_location_id' => 'tml_test_1',
            'stripe_account_id' => 'acct_test_kiosk',
            'label' => 'Front desk',
            'device_type' => StripeTerminalReader::DEVICE_TYPE_S700,
            'serial_number' => 'STR-S700-0001',
            'status' => StripeTerminalReader::STATUS_ONLINE,
            'livemode' => false,
        ]);

        $plan = $this->plan($gym);
        $link = $this->link($gym, KioskLink::TYPE_CHECK_IN, ['enabled' => true, 'card_reader_id' => $reader->id]);

        return [$gym, $plan, $link];
    }

    private function pastDueMembership(Gym $gym, MembershipPlan $plan): Membership
    {
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'card',
            'start_date' => today()->subMonths(2)->toDateString(),
            'next_billing_date' => today()->toDateString(),
        ]);
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(10),
            'last_payment_failure_reason' => 'The card was declined.',
        ])->save();

        return $membership;
    }

    private function expiredMembership(Gym $gym, MembershipPlan $plan): Membership
    {
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDay()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ]);
    }

    /**
     * The member taps "Pay at reception" on the renewal screen. Returns the
     * bill reception will see.
     */
    private function payAtReception(Gym $gym, KioskLink $link, Membership $membership, MembershipPlan $plan): int
    {
        $controller = app(\App\Http\Controllers\KioskController::class);
        $method = new \ReflectionMethod($controller, 'withKioskRenewalToken');
        $renewalToken = (string) $method->invoke(
            $controller,
            ['membership' => ['id' => $membership->id]],
            $gym,
            $link->token()
        )['renewal_token'];

        $response = $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/pay-at-reception', [
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'renewal_token' => $renewalToken,
        ], ['X-Kiosk-Secret' => (string) $link->secret()]);

        $response->assertOk()->assertJsonPath('success', true);

        return (int) $response->json('pending_recall.id');
    }

    /**
     * Another kind of bill handed to the till for the same membership.
     */
    private function receptionBill(Gym $gym, Membership $membership, string $origin): int
    {
        $bill = app(TransactionService::class)->createTransaction(
            gymId: (int) $gym->id,
            customerId: (int) $membership->user_id,
            items: [[
                'product_id' => null,
                'membership_plan_id' => (int) $membership->membership_plan_id,
                'name' => 'Membership',
                'item_type' => 'membership',
                'quantity' => 1,
                'unit_price' => 30.00,
                'tax_rate' => 0,
            ]],
            staffId: null,
            options: [
                'membership_id' => (int) $membership->id,
                'source' => 'kiosk_pending_recall',
                'status' => 'awaiting_reception_payment',
            ]
        );
        $bill->forceFill(['staff_notes' => json_encode(['origin' => $origin, 'membership_id' => (int) $membership->id])])->save();

        return (int) $bill->id;
    }

    private function pollReaderPayment(KioskLink $link, string $reference): \Illuminate\Testing\TestResponse
    {
        return $this->getJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference,
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk();
    }

    private function openReceptionBills(Gym $gym): int
    {
        return Transaction::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('source', 'kiosk_pending_recall')
            ->where('payment_status', 'pending')
            ->where('status', '!=', 'voided')
            ->count();
    }

    private function startReaderRenewal(KioskLink $link, Membership $membership, MembershipPlan $plan): string
    {
        $this->stripe->stub('POST', '/v1/payment_intents', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
            'amount' => 3000,
            'currency' => 'gbp',
        ]);
        $this->stripe->stub('POST', '/v1/terminal/readers/tmr_front_desk/process_payment_intent', [
            'id' => 'tmr_front_desk',
            'object' => 'terminal.reader',
            'action' => [
                'type' => 'process_payment_intent',
                'status' => 'in_progress',
                'process_payment_intent' => ['payment_intent' => 'pi_reader_1'],
            ],
        ]);
        $this->stripe->stub('POST', '/v1/customers', ['id' => 'cus_reader_1', 'object' => 'customer']);

        $response = $this->postJson('/api/kiosk/'.$link->token().'/card-reader/payments', [
            'purpose' => 'renewal',
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
        ], ['X-Kiosk-Secret' => (string) $link->secret()]);

        $response->assertOk()->assertJsonPath('success', true);

        return (string) $response->json('reference');
    }

    private function stubSucceededPaymentIntent(int $amountRefunded = 0): void
    {
        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 3000,
            'currency' => 'gbp',
            'customer' => 'cus_reader_1',
            'latest_charge' => [
                'id' => 'ch_reader_1',
                'object' => 'charge',
                'amount_refunded' => $amountRefunded,
                'payment_method_details' => [
                    'type' => 'card_present',
                    'card_present' => [
                        'brand' => 'visa',
                        'last4' => '4242',
                        'generated_card' => 'pm_reader_generated_1',
                    ],
                ],
            ],
        ]);
    }
}
