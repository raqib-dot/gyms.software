<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\MemberPayNowRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A member who pays an overdue period with Pay now: the failed Direct Debit
 * for that period is withdrawn, so the member is not charged twice.
 */
class MemberPayNowRecorderTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function pay_now_withdraws_the_failed_direct_debit_only_after_its_own_save(): void
    {
        [$membership, $failed] = $this->membershipWithFailedDirectDebit('PM0PAYNOW');

        $levels = [];
        $this->mock(GoCardlessBillingService::class, function ($mock) use (&$levels): void {
            $mock->shouldReceive('cancelPendingPayment')->once()->andReturnUsing(function () use (&$levels): void {
                $levels[] = DB::transactionLevel();
            });
        });

        $outside = DB::transactionLevel();
        $this->recordPayNow($membership, 'after_commit');

        // GoCardless is called once the membership row is no longer held.
        $this->assertSame([$outside], $levels);
        $this->assertSame('cancelled', (string) $failed->fresh()->status);
    }

    #[Test]
    public function a_direct_debit_that_could_not_be_withdrawn_is_logged_as_a_warning(): void
    {
        [$membership] = $this->membershipWithFailedDirectDebit('PM0STUCK');

        $this->mock(GoCardlessBillingService::class, function ($mock): void {
            $mock->shouldReceive('cancelPendingPayment')->once()->andThrow(new \RuntimeException('cancellation_failed'));
        });
        Log::spy();

        $this->recordPayNow($membership, 'withdraw_fails');

        // Support has to cancel it by hand, or the member pays twice.
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'may still be collected')
                && ($context['provider_payment_id'] ?? null) === 'PM0STUCK')
            ->once();
    }

    /**
     * @return array{0: Membership, 1: Payment}
     */
    private function membershipWithFailedDirectDebit(string $providerPaymentId): array
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 30, 'billing_period' => 'monthly']);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
        ]);
        $failed = Payment::factory()->forMembership($membership)->create([
            'status' => 'failed',
            'is_recurring' => true,
            'provider_payment_id' => $providerPaymentId,
        ]);

        return [$membership, $failed];
    }

    private function recordPayNow(Membership $membership, string $suffix): void
    {
        app(MemberPayNowRecorder::class)->record($membership, [
            'session_id' => 'cs_paynow_'.$suffix,
            'payment_intent_id' => 'pi_paynow_'.$suffix,
            'customer_id' => '',
            'amount' => 30.0,
            'currency' => 'GBP',
        ]);
    }
}
