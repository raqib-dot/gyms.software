<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\PaymentFailedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The payment-failed email to gym staff names the provider the payment went
 * through, not an empty "via .".
 */
class PaymentFailedStaffEmailProviderTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_staff_email_names_the_payment_provider(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->create(['gym_id' => $gym->id]);

        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'status' => 'failed',
        ]);

        $mail = (new PaymentFailedNotification($payment))->toMail($owner);

        $this->assertContains('Method: Card via Stripe.', $mail->introLines);
    }

    public function test_a_direct_debit_failure_names_gocardless(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->create(['gym_id' => $gym->id]);

        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'status' => 'failed',
        ]);

        $mail = (new PaymentFailedNotification($payment))->toMail($owner);

        $this->assertContains('Method: Direct Debit via GoCardless.', $mail->introLines);
    }
}
