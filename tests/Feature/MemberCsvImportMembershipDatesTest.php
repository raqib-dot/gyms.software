<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MemberCsvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Members moved over from another system keep the dates they had there:
 * the day they joined, and the last day they have paid for.
 */
class MemberCsvImportMembershipDatesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function a_member_who_joined_long_ago_on_an_automatic_plan_is_not_overdue_after_the_import(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-27 15:30:00'));

        $gym = $this->gymTakingAutomaticPayments();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly auto',
            'price' => 30,
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'renewal_collection' => 'automatic',
        ]);

        $this->import($gym, $plan, 'auto.member@example.com', '15-07-2025', null);

        $membership = $this->membershipFor($gym, 'auto.member@example.com');

        $this->assertTrue((bool) $membership->auto_renew);
        $this->assertSame('2025-07-15', $membership->start_date->toDateString());
        // Their usual day, next time it comes round: not 15 Aug 2025.
        $this->assertSame('2026-10-15', $membership->next_billing_date->toDateString());
        $this->assertFalse($membership->isOverdue());
        $this->assertFalse($membership->isPastDue());
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
    }

    #[Test]
    public function an_automatic_member_paid_up_past_their_join_day_is_next_billed_the_day_after(): void
    {
        // The old system billed everyone on the 1st: paid on 1 October for
        // the whole month, although they joined on the 15th.
        Carbon::setTestNow(Carbon::parse('2026-10-05 11:00:00'));

        $gym = $this->gymTakingAutomaticPayments();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'renewal_collection' => 'automatic',
        ]);

        $this->import($gym, $plan, 'paid.up@example.com', '15-07-2025', '31-10-2026');

        $membership = $this->membershipFor($gym, 'paid.up@example.com');

        // Not 15 October, halfway through the month they paid for.
        $this->assertSame('2026-11-01', $membership->next_billing_date->toDateString());
        $this->assertSame(1, (int) $membership->billing_day);
        $this->assertFalse($membership->isOverdue());
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);

        // The last day paid for is not when the membership ends: it renews.
        // Kept as the end date, the member was turned away as expired on
        // 1 November, the day the next payment was due.
        $this->assertNull($membership->end_date);
        Carbon::setTestNow(Carbon::parse('2026-11-01 10:00:00'));
        $this->assertFalse($membership->fresh()->isExpired());
    }

    #[Test]
    public function an_automatic_member_who_paid_months_ahead_is_next_billed_after_the_time_they_paid_for(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-05 11:00:00'));

        $gym = $this->gymTakingAutomaticPayments();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'renewal_collection' => 'automatic',
        ]);

        $this->import($gym, $plan, 'paid.ahead@example.com', '15-07-2025', '30-11-2026');

        $membership = $this->membershipFor($gym, 'paid.ahead@example.com');

        // Not 15 October: October and November were paid on the old system.
        $this->assertSame('2026-12-01', $membership->next_billing_date->toDateString());
        $this->assertSame(1, (int) $membership->billing_day);
        $this->assertNull($membership->end_date);
        $this->assertFalse($membership->isOverdue());
    }

    #[Test]
    public function importing_the_same_file_again_does_not_give_a_renewing_member_an_end_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-05 11:00:00'));

        $gym = $this->gymTakingAutomaticPayments();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'renewal_collection' => 'automatic',
        ]);

        $this->import($gym, $plan, 'twice@example.com', '15-07-2025', '31-10-2026');
        $this->import($gym, $plan, 'twice@example.com', '15-07-2025', '31-10-2026');

        $member = User::query()->where('gym_id', $gym->id)->where('email', 'twice@example.com')->firstOrFail();
        $this->assertSame(1, Membership::query()->where('user_id', $member->id)->count());

        $membership = $this->membershipFor($gym, 'twice@example.com');
        $this->assertNull($membership->end_date);
        $this->assertSame('2026-11-01', $membership->next_billing_date->toDateString());

        // Not brought back as a second membership once staff have cancelled it.
        $membership->forceFill(['status' => Membership::STATUS_CANCELLED])->save();
        $this->import($gym, $plan, 'twice@example.com', '15-07-2025', '31-10-2026');

        $this->assertSame(1, Membership::query()->where('user_id', $member->id)->count());
    }

    #[Test]
    public function an_end_date_years_ahead_on_an_automatic_plan_is_not_read_as_paid_up_to(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-27 15:30:00'));

        $gym = $this->gymTakingAutomaticPayments();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'renewal_collection' => 'automatic',
        ]);

        $this->import($gym, $plan, 'no.end@example.com', '15-07-2025', '31-12-2099');

        $membership = $this->membershipFor($gym, 'no.end@example.com');

        // Their usual day, not 1 January 2100.
        $this->assertSame('2026-10-15', $membership->next_billing_date->toDateString());
        $this->assertSame(15, (int) $membership->billing_day);
    }

    #[Test]
    public function a_contract_member_keeps_the_contract_end_from_the_day_they_joined(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-27 09:00:00'));

        $gym = $this->gymTakingAutomaticPayments();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Year contract',
            'price' => 25,
            'billing_period' => 'monthly',
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => 'roll_monthly',
        ]);

        $this->import($gym, $plan, 'contract.member@example.com', '31-01-2026', null);

        $membership = $this->membershipFor($gym, 'contract.member@example.com');

        $this->assertSame('2027-01-31', $membership->contract_ends_at->toDateString());
        // Billed on the 31st, or the last day of a shorter month.
        $this->assertSame('2026-09-30', $membership->next_billing_date->toDateString());
        $this->assertFalse($membership->isOverdue());
    }

    #[Test]
    public function the_payment_due_on_the_import_day_is_left_to_the_old_system(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-15 08:00:00'));

        $gym = $this->gymTakingAutomaticPayments();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'renewal_collection' => 'automatic',
        ]);

        $this->import($gym, $plan, 'due.today@example.com', '15-03-2026', null);

        $membership = $this->membershipFor($gym, 'due.today@example.com');

        $this->assertSame('2026-10-15', $membership->next_billing_date->toDateString());
    }

    #[Test]
    public function a_membership_that_ends_on_the_import_day_still_lets_the_member_in_that_day(): void
    {
        $this->startClockAt('2026-09-27 17:43:13');

        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'renewal_collection' => 'member_choice',
        ]);

        $this->import($gym, $plan, 'ends.today@example.com', '28-08-2026', '27-09-2026');

        $membership = $this->membershipFor($gym, 'ends.today@example.com');

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertSame('2026-09-27', $membership->end_date->toDateString());
        $this->assertFalse($membership->isExpired());

        // One that ended yesterday has gone.
        $this->import($gym, $plan, 'ended.yesterday@example.com', '27-08-2026', '26-09-2026');

        $this->assertSame(Membership::STATUS_EXPIRED, $this->membershipFor($gym, 'ended.yesterday@example.com')->status);
    }

    #[Test]
    public function updating_a_member_whose_membership_ends_today_does_not_expire_it(): void
    {
        $this->startClockAt('2026-09-27 17:43:13');

        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'renewal_collection' => 'member_choice',
        ]);

        $this->import($gym, $plan, 'existing@example.com', '28-08-2026', '30-09-2026');
        $this->import($gym, $plan, 'existing@example.com', '28-08-2026', '27-09-2026');

        $membership = $this->membershipFor($gym, 'existing@example.com');

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertSame('2026-09-27', $membership->end_date->toDateString());
    }

    #[Test]
    public function an_end_date_in_the_past_does_not_end_a_membership_whose_direct_debit_is_still_running(): void
    {
        $this->startClockAt('2026-09-27 17:43:13');

        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'renewal_collection' => 'member_choice',
        ]);

        $this->import($gym, $plan, 'direct.debit@example.com', '28-08-2026', '');
        $this->import($gym, $plan, 'card@example.com', '28-08-2026', '');
        $this->import($gym, $plan, 'cash@example.com', '28-08-2026', '');

        $this->liveSubscription($this->membershipFor($gym, 'direct.debit@example.com'), 'gocardless');
        $this->liveSubscription($this->membershipFor($gym, 'card@example.com'), 'stripe');

        $results = app(MemberCsvService::class)->importMembers((int) $gym->id, $this->fileEnding($plan, [
            'direct.debit@example.com' => '26-09-2026',
            'card@example.com' => '26-09-2026',
            'cash@example.com' => '26-09-2026',
        ]));

        // Expired here, the member was turned away at the door while the
        // subscription went on taking the monthly payment.
        $this->assertSame(2, $results['failed'], json_encode($results['errors']));
        $this->assertSame(1, $results['updated']);
        $this->assertSame(2, $results['errors'][0]['row']);
        $this->assertStringContainsString("this member's Direct Debit is still running", $results['errors'][0]['error']);
        $this->assertStringContainsString('Use Cancel Membership on their membership page', $results['errors'][0]['error']);
        $this->assertStringContainsString("this member's card subscription is still running", $results['errors'][1]['error']);

        foreach (['direct.debit@example.com', 'card@example.com'] as $email) {
            $membership = $this->membershipFor($gym, $email);
            $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
            $this->assertNotSame('2026-09-26', $membership->end_date?->toDateString());
        }

        // Nothing is collecting from a member who pays at the gym.
        $this->assertSame(Membership::STATUS_EXPIRED, $this->membershipFor($gym, 'cash@example.com')->status);
    }

    /**
     * A clock that moves on by a microsecond each time it is read, as a real
     * one does. A frozen clock hid the bug: a date read with the time of day
     * filled in from the clock was not in the past a moment later, because
     * no moment passed.
     */
    private function startClockAt(string $time): void
    {
        $start = Carbon::parse($time);
        $ticks = 0;

        Carbon::setTestNow(function () use ($start, &$ticks): Carbon {
            return $start->copy()->addMicroseconds($ticks++);
        });
    }

    private function import(Gym $gym, MembershipPlan $plan, string $email, ?string $start, ?string $end): void
    {
        $values = array_fill_keys(MemberCsvService::CSV_HEADERS, '');
        $values['email'] = $email;
        $values['first_name'] = 'Imported';
        $values['surname'] = 'Member';
        $values['date_of_birth'] = '15-01-1990';
        $values['membership_start_date'] = (string) $start;
        $values['membership_end_date'] = (string) $end;
        $values['membership_plan_id'] = (string) $plan->id;
        $values['is_active'] = '1';

        $csv = implode(',', MemberCsvService::CSV_HEADERS)."\n".implode(',', array_values($values))."\n";
        $file = UploadedFile::fake()->createWithContent('members.csv', $csv);

        $results = app(MemberCsvService::class)->importMembers((int) $gym->id, $file);

        $this->assertSame(0, $results['failed'], json_encode($results['errors']));
    }

    private function liveSubscription(Membership $membership, string $provider): void
    {
        $membership->forceFill(['auto_renew' => true])->save();

        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => $provider,
            'payment_mode' => $provider === 'stripe' ? 'card' : 'direct_debit',
            'provider_customer_id' => 'CU_'.$membership->id,
            'provider_subscription_id' => 'SB_'.$membership->id,
            'subscription_status' => 'active',
        ]);
    }

    /**
     * @param  array<string,string>  $endDates  email => membership_end_date
     */
    private function fileEnding(MembershipPlan $plan, array $endDates): UploadedFile
    {
        $lines = [implode(',', MemberCsvService::CSV_HEADERS)];
        foreach ($endDates as $email => $end) {
            $values = array_fill_keys(MemberCsvService::CSV_HEADERS, '');
            $values['email'] = $email;
            $values['first_name'] = 'Imported';
            $values['surname'] = 'Member';
            $values['membership_end_date'] = $end;
            $values['membership_plan_id'] = (string) $plan->id;
            $lines[] = implode(',', array_values($values));
        }

        return UploadedFile::fake()->createWithContent('members.csv', implode("\n", $lines)."\n");
    }

    private function membershipFor(Gym $gym, string $email): Membership
    {
        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('email', $email)
            ->firstOrFail();

        return Membership::query()
            ->where('user_id', $member->id)
            ->latest('id')
            ->firstOrFail();
    }

    private function gymTakingAutomaticPayments(): Gym
    {
        $gym = Gym::factory()->create();

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'live',
            'status' => 'connected',
            'provider_account_id' => 'acc_'.$gym->id,
            'provider_organisation_id' => 'org_'.$gym->id,
            'provider_creditor_id' => 'cr_'.$gym->id,
            'access_token' => 'token_'.$gym->id,
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        return $gym;
    }
}
