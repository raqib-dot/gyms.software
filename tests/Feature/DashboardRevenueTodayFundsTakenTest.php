<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ReportingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardRevenueTodayFundsTakenTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function revenue_today_counts_only_funds_taken_and_avoids_double_counting_membership_sales(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);

        $membershipWithZeroPayment = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'price_paid' => 49.99,
            'status' => Membership::STATUS_ACTIVE,
            'created_at' => now(),
        ]);

        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membershipWithZeroPayment->id,
            'transaction_id' => null,
            'status' => 'succeeded',
            'amount' => 0.00,
            'refund_amount' => 0.00,
            'processed_at' => now(),
            'created_at' => now(),
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'price_paid' => 79.99,
            'status' => Membership::STATUS_ACTIVE,
            'created_at' => now(),
        ]);

        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => null,
            'status' => 'succeeded',
            'amount' => 25.00,
            'refund_amount' => 0.00,
            'processed_at' => now(),
            'created_at' => now(),
        ]);

        Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'completed',
            'total_amount' => 30.00,
            'created_at' => now(),
        ]);

        $linkedTransaction = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'completed',
            'total_amount' => 45.00,
            'created_at' => now(),
        ]);

        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membershipWithZeroPayment->id,
            'transaction_id' => $linkedTransaction->id,
            'status' => 'succeeded',
            'amount' => 45.00,
            'refund_amount' => 0.00,
            'processed_at' => now(),
            'created_at' => now(),
        ]);

        $stats = app(ReportingService::class)->getDashboardStats($gym->id);

        $this->assertEquals(100.00, (float) $stats['revenue_today']);

        Carbon::setTestNow();
    }

    #[Test]
    public function revenue_today_uses_transaction_completion_time_for_recalled_pos_sales(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-16 12:00:00'));

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);

        Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'source' => 'kiosk_pending_recall',
            'status' => 'completed',
            'payment_status' => 'paid',
            'total_amount' => 39.99,
            'created_at' => now(),
            'completed_at' => Carbon::parse('2026-03-31 09:15:00'),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-03-31 10:00:00'));

        $stats = app(ReportingService::class)->getDashboardStats($gym->id);

        $this->assertEquals(39.99, (float) $stats['revenue_today']);

        Carbon::setTestNow();
    }

    #[Test]
    public function a_till_card_sale_and_a_partly_refunded_one_both_count_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-22 12:35:00'));

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);

        $cardSale = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'source' => 'pos',
            'status' => 'completed',
            'payment_status' => 'paid',
            'total_amount' => 79.99,
            'completed_at' => now(),
        ]);
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => $cardSale->id,
            'payment_method' => 'card',
            'status' => 'succeeded',
            'amount' => 79.99,
            'refund_amount' => 0.00,
            'processed_at' => now(),
        ]);

        // £30 taken, £10 of it given back: still £20 of today's takings, not
        // nothing, which is what dropping every non-completed sale gave.
        $partlyRefunded = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'source' => 'pos',
            'status' => 'partially_refunded',
            'payment_status' => 'paid',
            'total_amount' => 30.00,
            'completed_at' => now(),
        ]);
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => $partlyRefunded->id,
            'payment_method' => 'cash',
            'status' => 'succeeded',
            'amount' => 30.00,
            'refund_amount' => 10.00,
            'processed_at' => now(),
        ]);

        $reporting = app(ReportingService::class);
        $stats = $reporting->getDashboardStats($gym->id);

        $this->assertEquals(99.99, round((float) $stats['revenue_today'], 2));

        $momentum = $reporting->getRevenueMomentum($gym->id, 7);
        $today = collect($momentum['points'])->firstWhere('date', '2026-09-22');
        $this->assertEquals(99.99, $today['current']);

        Carbon::setTestNow();
    }
}
