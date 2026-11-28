<?php

namespace Tests\Feature;

use App\Jobs\ProcessReachAutomationsJob;
use App\Jobs\SendReachAutomationEmailJob;
use App\Mail\ReachAutomationMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymReportSchedule;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\ReachAutomationSend;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\Reports\GymScheduledReportSender;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReachAutomationSchedulingTest extends TestCase
{
    use RefreshDatabase;

    private GymPackage $package;

    protected function setUp(): void
    {
        parent::setUp();

        $this->package = GymPackage::query()->create([
            'code' => 'reach-automation-scheduling',
            'name' => 'Reach Automation',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['reach_enabled' => true, 'reach' => true],
        ]);
    }

    private function reachGym(array $attributes = []): Gym
    {
        // Subscribed, so the tests can move the clock past a trial's end.
        return Gym::factory()->subscribed()->create(array_merge([
            'gym_package_id' => $this->package->id,
            'is_active' => true,
        ], $attributes));
    }

    private function enable(Gym $gym, string $key): void
    {
        $template = ReachEmailTemplate::query()->withoutGlobalScopes()->create([
            'gym_id' => $gym->id,
            'name' => 'Automation '.$key,
            'subject' => 'About your membership',
            'html' => '<p>Hello</p>',
        ]);

        ReachAutomationSetting::query()->withoutGlobalScopes()->create([
            'gym_id' => $gym->id,
            'automation_key' => $key,
            'enabled' => true,
            'reach_email_template_id' => $template->id,
        ]);
    }

    private function membership(Gym $gym, array $attributes, ?User $user = null): Membership
    {
        $user ??= User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_MEMBER,
            'email_verified_at' => now(),
        ]);

        return Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $user->id,
        ], $attributes));
    }

    /**
     * @return array<int, int>
     */
    private function queuedMembershipIds(string $key): array
    {
        return Queue::pushed(SendReachAutomationEmailJob::class)
            ->filter(fn (SendReachAutomationEmailJob $job) => $job->automationKey === $key)
            ->map(fn (SendReachAutomationEmailJob $job) => $job->membershipId)
            ->sort()
            ->values()
            ->all();
    }

    private function runSendJob(Gym $gym, string $key, Membership $membership): void
    {
        (new SendReachAutomationEmailJob($gym->id, $key, $membership->id))->handle();
        TenantContext::clearCurrentGym();
    }

    #[Test]
    public function membership_ended_only_picks_up_memberships_that_ended_recently(): void
    {
        Queue::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_ended');

        $recent = $this->membership($gym, [
            'auto_renew' => false,
            'status' => 'expired',
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $yearsAgo = $this->membership($gym, [
            'auto_renew' => false,
            'status' => 'expired',
            'start_date' => now()->subYears(3)->toDateString(),
            'end_date' => now()->subYears(2)->toDateString(),
        ]);

        // Ended yesterday, but the member has already bought a new one.
        $rejoinedUser = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_MEMBER,
            'email_verified_at' => now(),
        ]);
        $this->membership($gym, [
            'auto_renew' => false,
            'status' => 'expired',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->subDays(2)->toDateString(),
        ], $rejoinedUser);
        $this->membership($gym, [
            'auto_renew' => true,
            'status' => 'active',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ], $rejoinedUser);

        (new ProcessReachAutomationsJob())->handle();
        TenantContext::clearCurrentGym();

        $this->assertSame([$recent->id], $this->queuedMembershipIds('membership_ended'));
        $this->assertNotContains($yearsAgo->id, $this->queuedMembershipIds('membership_ended'));
    }

    #[Test]
    public function membership_ended_skips_members_whose_new_membership_is_paused_pending_or_unpaid_at_the_desk(): void
    {
        Queue::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_ended');

        $endedIds = [];
        foreach (['paused', 'pending', 'awaiting_reception_payment', 'cancelled'] as $newStatus) {
            $user = User::factory()->create([
                'gym_id' => $gym->id,
                'role' => User::ROLE_MEMBER,
                'email_verified_at' => now(),
            ]);

            $endedIds[$newStatus] = $this->membership($gym, [
                'auto_renew' => false,
                'status' => 'expired',
                'start_date' => now()->subMonth()->toDateString(),
                'end_date' => now()->subDays(2)->toDateString(),
            ], $user)->id;

            // The new membership, bought after the old one ran out.
            $this->membership($gym, [
                'auto_renew' => false,
                'status' => $newStatus,
                'start_date' => now()->toDateString(),
                'end_date' => now()->addMonth()->toDateString(),
            ], $user);
        }

        (new ProcessReachAutomationsJob())->handle();
        TenantContext::clearCurrentGym();

        // Only the member whose new membership was cancelled has really left.
        $this->assertSame([$endedIds['cancelled']], $this->queuedMembershipIds('membership_ended'));
    }

    #[Test]
    public function the_renewal_email_goes_out_for_every_renewal_not_just_the_first(): void
    {
        Mail::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_renewal');

        $membership = $this->membership($gym, [
            'status' => 'active',
            'renewed_at' => now(),
        ]);

        $this->runSendJob($gym, 'membership_renewal', $membership);
        Mail::assertSent(ReachAutomationMail::class, 1);

        // Same job again for the same renewal: no second email.
        $this->runSendJob($gym, 'membership_renewal', $membership);
        Mail::assertSent(ReachAutomationMail::class, 1);

        // A month later the membership renews again on the same row.
        $this->travel(31)->days();
        $membership->forceFill(['renewed_at' => now()])->save();

        $this->runSendJob($gym, 'membership_renewal', $membership);
        Mail::assertSent(ReachAutomationMail::class, 2);

        // And the same job again for that second renewal: still no repeat.
        $this->runSendJob($gym, 'membership_renewal', $membership);
        Mail::assertSent(ReachAutomationMail::class, 2);
    }

    /**
     * A card or Direct Debit payment for a period of this membership.
     */
    private function recurringPayment(Membership $membership, \DateTimeInterface $periodStart, array $attributes = []): Payment
    {
        return Payment::factory()->forMembership($membership)->create(array_merge([
            'status' => 'succeeded',
            'processed_at' => now(),
            'is_recurring' => true,
            'billing_period_start' => $periodStart,
            'billing_period_end' => null,
        ], $attributes));
    }

    #[Test]
    public function the_renewal_email_is_queued_when_a_card_or_direct_debit_payment_renews_the_membership(): void
    {
        Queue::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_renewal');

        $running = ['status' => 'active', 'auto_renew' => true, 'renewed_at' => null];
        $joinedLastMonth = $running + ['start_date' => now()->subMonth()->toDateString()];

        // Second month collected overnight: nothing stamps renewed_at for it.
        $renewed = $this->membership($gym, $joinedLastMonth);
        $this->recurringPayment($renewed, now()->subMonth()->startOfDay(), ['processed_at' => now()->subMonth()]);
        $this->recurringPayment($renewed, now()->subDays(3)->startOfDay(), ['processed_at' => now()->subHours(3)]);

        // Joined today: the payment is the first one, not a renewal.
        $joinedToday = $this->membership($gym, $running + ['start_date' => now()->toDateString()]);
        $this->recurringPayment($joinedToday, now()->startOfDay());

        // Nothing was paid on joining, so this first collection is not one either.
        $firstCollection = $this->membership($gym, $running + ['start_date' => now()->subDays(5)->toDateString()]);
        $this->recurringPayment($firstCollection, now()->subDays(2)->startOfDay());

        // Second month still on its way to the bank.
        $notPaidYet = $this->membership($gym, $joinedLastMonth);
        $this->recurringPayment($notPaidYet, now()->subMonth()->startOfDay(), ['processed_at' => now()->subMonth()]);
        $this->recurringPayment($notPaidYet, now()->subDays(3)->startOfDay(), ['status' => 'pending', 'processed_at' => null]);

        // Renewed three nights ago: that night's run dealt with it.
        $renewedEarlier = $this->membership($gym, $joinedLastMonth);
        $this->recurringPayment($renewedEarlier, now()->subMonth()->startOfDay(), ['processed_at' => now()->subMonth()]);
        $this->recurringPayment($renewedEarlier, now()->subDays(5)->startOfDay(), ['processed_at' => now()->subDays(3)]);

        // Staff waived the month: recorded as a payment of nothing.
        $waived = $this->membership($gym, $joinedLastMonth);
        $this->recurringPayment($waived, now()->subMonth()->startOfDay(), ['processed_at' => now()->subMonth()]);
        $this->recurringPayment($waived, now()->subDays(3)->startOfDay(), ['amount' => 0]);

        // Renewed by hand at the desk, as before.
        $atTheDesk = $this->membership($gym, ['status' => 'active', 'auto_renew' => false, 'renewed_at' => now()->subHours(2)]);

        (new ProcessReachAutomationsJob())->handle();
        TenantContext::clearCurrentGym();

        $this->assertSame([$renewed->id, $atTheDesk->id], $this->queuedMembershipIds('membership_renewal'));
    }

    #[Test]
    public function the_renewal_email_goes_out_once_for_each_automatic_renewal(): void
    {
        Mail::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_renewal');

        $membership = $this->membership($gym, [
            'status' => 'active',
            'auto_renew' => true,
            'renewed_at' => null,
            'start_date' => now()->subMonth()->toDateString(),
        ]);
        $this->recurringPayment($membership, now()->subMonth()->startOfDay(), ['processed_at' => now()->subMonth()]);
        $this->recurringPayment($membership, now()->subDays(3)->startOfDay(), ['processed_at' => now()->subHours(3)]);

        $this->runSendJob($gym, 'membership_renewal', $membership);
        $this->runSendJob($gym, 'membership_renewal', $membership);
        Mail::assertSent(ReachAutomationMail::class, 1);

        // The next month's payment comes in.
        $this->travel(28)->days();
        $this->recurringPayment($membership, now()->subDays(3)->startOfDay(), ['processed_at' => now()->subHours(3)]);

        $this->runSendJob($gym, 'membership_renewal', $membership);
        $this->runSendJob($gym, 'membership_renewal', $membership);
        Mail::assertSent(ReachAutomationMail::class, 2);
    }

    #[Test]
    public function pay_and_renew_by_direct_debit_sends_one_renewal_email_not_a_second_when_the_bank_pays(): void
    {
        Mail::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_renewal');

        // The checkout renews the membership there and then; the Direct
        // Debit it set up is confirmed a few days later.
        $membership = $this->membership($gym, [
            'status' => 'active',
            'auto_renew' => true,
            'start_date' => now()->subMonth()->toDateString(),
            'renewed_at' => now(),
        ]);
        $this->recurringPayment($membership, now()->subMonth()->startOfDay(), ['processed_at' => now()->subMonth()]);
        $renewal = $this->recurringPayment($membership, now()->startOfDay(), ['status' => 'pending', 'processed_at' => null]);

        $this->travel(1)->days();
        $this->runSendJob($gym, 'membership_renewal', $membership);
        Mail::assertSent(ReachAutomationMail::class, 1);

        $this->travel(3)->days();
        $renewal->forceFill(['status' => 'succeeded', 'processed_at' => now()->subHours(3)])->save();

        $this->runSendJob($gym, 'membership_renewal', $membership);
        Mail::assertSent(ReachAutomationMail::class, 1);
    }

    #[Test]
    public function the_expiring_reminder_goes_out_again_for_the_next_term(): void
    {
        Mail::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_expiring');

        $membership = $this->membership($gym, [
            'status' => 'active',
            'auto_renew' => false,
            'end_date' => now()->addDays(7)->toDateString(),
        ]);

        $this->runSendJob($gym, 'membership_expiring', $membership);
        $this->runSendJob($gym, 'membership_expiring', $membership);
        Mail::assertSent(ReachAutomationMail::class, 1);

        // Renewed at the desk: same row, end date pushed on a month.
        $newEnd = now()->addDays(37);
        $membership->forceFill(['end_date' => $newEnd->toDateString(), 'renewed_at' => now()])->save();

        $this->travelTo($newEnd->copy()->subDays(7)->setTime(1, 30));
        $this->runSendJob($gym, 'membership_expiring', $membership);
        Mail::assertSent(ReachAutomationMail::class, 2);

        $this->assertSame(
            1,
            ReachAutomationSend::query()->withoutGlobalScopes()
                ->where('membership_id', $membership->id)
                ->where('automation_key', 'membership_expiring')
                ->count()
        );
    }

    #[Test]
    public function the_ended_email_goes_out_again_when_a_renewed_membership_lapses_again(): void
    {
        Mail::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_ended');

        $membership = $this->membership($gym, [
            'status' => 'expired',
            'auto_renew' => false,
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $this->runSendJob($gym, 'membership_ended', $membership);
        $this->runSendJob($gym, 'membership_ended', $membership);
        Mail::assertSent(ReachAutomationMail::class, 1);

        // Renewed a week later for a month, then that month lapses too.
        $this->travel(7)->days();
        $newEnd = now()->addMonth();
        $membership->forceFill([
            'status' => 'active',
            'end_date' => $newEnd->toDateString(),
            'renewed_at' => now(),
        ])->save();

        $this->travelTo($newEnd->copy()->addDay()->setTime(1, 30));
        $membership->forceFill(['status' => 'expired'])->save();

        $this->runSendJob($gym, 'membership_ended', $membership);
        Mail::assertSent(ReachAutomationMail::class, 2);

        // The nightly run picks an ended membership up for a week. The
        // second night must not send it again.
        $this->travel(1)->days();
        $this->runSendJob($gym, 'membership_ended', $membership);
        Mail::assertSent(ReachAutomationMail::class, 2);
    }

    #[Test]
    public function automations_skip_gyms_that_have_moved_to_another_node(): void
    {
        Queue::fake();
        config()->set('cluster.node_role', 'admin');

        $otherNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Dedicated node',
            'url' => 'https://dedicated.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $hosted = $this->reachGym();
        $moved = $this->reachGym(['server_node_id' => $otherNode->id]);

        foreach ([$hosted, $moved] as $gym) {
            $this->enable($gym, 'membership_expiring');
        }

        $hostedMembership = $this->membership($hosted, [
            'status' => 'active',
            'auto_renew' => false,
            'end_date' => now()->addDays(7)->toDateString(),
        ]);
        $movedMembership = $this->membership($moved, [
            'status' => 'active',
            'auto_renew' => false,
            'end_date' => now()->addDays(7)->toDateString(),
        ]);

        (new ProcessReachAutomationsJob())->handle();
        TenantContext::clearCurrentGym();

        $this->assertSame([$hostedMembership->id], $this->queuedMembershipIds('membership_expiring'));
        $this->assertNotContains($movedMembership->id, $this->queuedMembershipIds('membership_expiring'));
    }

    #[Test]
    public function the_expiring_email_skips_members_who_have_cancelled_at_the_end_of_the_period(): void
    {
        Queue::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_expiring');

        $expiring = [
            'status' => 'active',
            'auto_renew' => false,
            'end_date' => now()->addDays(7)->toDateString(),
        ];

        $staying = $this->membership($gym, $expiring);
        // What cancelMembership writes for "cancel at the end of the period".
        $leaving = $this->membership($gym, $expiring + [
            'cancellation_requested_at' => now()->subDay(),
            'cancelled_at' => now()->addDays(7)->startOfDay(),
        ]);
        // A GDPR erasure stamps the cancellation date and nothing else.
        $erased = $this->membership($gym, $expiring + [
            'cancelled_at' => now()->subDay(),
        ]);

        (new ProcessReachAutomationsJob())->handle();
        TenantContext::clearCurrentGym();

        $queued = $this->queuedMembershipIds('membership_expiring');
        $this->assertSame([$staying->id], $queued);
        $this->assertNotContains($leaving->id, $queued);
        $this->assertNotContains($erased->id, $queued);
    }

    #[Test]
    public function the_expiring_email_still_goes_to_a_member_who_gave_notice_and_then_paid_again(): void
    {
        Queue::fake();

        $gym = $this->reachGym();
        $this->enable($gym, 'membership_expiring');

        $expiring = [
            'status' => 'active',
            'auto_renew' => false,
            'end_date' => now()->addDays(7)->toDateString(),
        ];

        // Gave notice, then paid at the desk. The renewal moves the end date
        // on and leaves the cancellation columns as they were.
        $paidAgain = $this->membership($gym, $expiring + [
            'cancellation_requested_at' => now()->subDays(40),
            'cancelled_at' => now()->subDays(23)->startOfDay(),
            'renewed_at' => now()->subDays(25),
        ]);
        // Renewed first and gave notice afterwards: still leaving.
        $noticeAfterPaying = $this->membership($gym, $expiring + [
            'renewed_at' => now()->subDays(25),
            'cancellation_requested_at' => now()->subDays(10),
            'cancelled_at' => now()->addDays(7)->startOfDay(),
        ]);

        (new ProcessReachAutomationsJob())->handle();
        TenantContext::clearCurrentGym();

        $queued = $this->queuedMembershipIds('membership_expiring');
        $this->assertSame([$paidAgain->id], $queued);
        $this->assertNotContains($noticeAfterPaying->id, $queued);
    }

    #[Test]
    public function scheduled_reports_skip_gyms_that_have_moved_to_another_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        $otherNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Dedicated node',
            'url' => 'https://dedicated.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $hosted = $this->reachGym();
        $moved = $this->reachGym(['server_node_id' => $otherNode->id]);

        $schedules = [];
        foreach ([$hosted, $moved] as $gym) {
            $schedules[$gym->id] = GymReportSchedule::query()->withoutGlobalScopes()->create([
                'gym_id' => $gym->id,
                'name' => 'Weekly overview',
                'report_type' => 'overview',
                'frequency' => 'weekly',
                'day_of_week' => 1,
                'send_at' => '07:00',
                'timezone' => 'Europe/London',
                'recipients' => ['owner@example.test'],
                'is_active' => true,
                'next_run_at' => now()->subMinute(),
            ]);
        }

        $sentFor = [];
        $sender = Mockery::mock(GymScheduledReportSender::class);
        $sender->shouldReceive('send')->andReturnUsing(function (GymReportSchedule $schedule) use (&$sentFor): bool {
            $sentFor[] = (int) $schedule->gym_id;

            return true;
        });
        $this->app->instance(GymScheduledReportSender::class, $sender);

        $this->artisan('reports:send-gym-scheduled')->assertSuccessful();

        $this->assertSame([(int) $hosted->id], $sentFor);
    }
}
