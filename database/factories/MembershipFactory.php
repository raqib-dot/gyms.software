<?php

namespace Database\Factories;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Membership>
 */
class MembershipFactory extends Factory
{
    protected $model = Membership::class;

    public function configure(): static
    {
        return $this
            ->afterMaking(function (Membership $membership) {
                $this->applyLifecycleTimestamps($membership);
            })
            ->afterCreating(function (Membership $membership) {
                $this->applyLifecycleTimestamps($membership);

                if ($membership->isDirty()) {
                    $membership->save();
                }
            });
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),

            'gym_id' => Gym::factory(),
            'user_id' => function (array $attributes) {
                return User::factory()->create([
                    'gym_id' => $attributes['gym_id'],
                    'role' => 'member',
                ])->id;
            },
            'membership_plan_id' => function (array $attributes) {
                return MembershipPlan::factory()->create([
                    'gym_id' => $attributes['gym_id'],
                ])->id;
            },

            'membership_number' => 'MS' . now()->format('ymd') . strtoupper(Str::random(6)),
            'status' => 'active',

            // Dates. Never on the 29th to 31st: with no billing day saved, the
            // start date's day is the billing day, and one a short month can
            // cut would give tests a billing window of a random length.
            'start_date' => $this->startDateNotOnAMonthEnd(),
            'end_date' => null,
            'next_billing_date' => now()->addMonth()->toDateString(),
            'billing_day' => null,
            'activated_at' => now(),
            'paused_at' => null,
            'cancelled_at' => null,
            'expired_at' => null,
            'renewed_at' => null,
            'expiry_reminder_sent_at' => null,

            // Pause tracking
            'pause_days_used' => 0,
            'pause_days_allowed' => 30,
            'pause_resume_date' => null,

            // Usage tracking
            'classes_booked_this_period' => 0,
            'trainer_sessions_this_period' => 0,
            'check_ins_this_period' => 0,
            'last_check_in_at' => null,

            // Billing
            'price_paid' => 0,
            'price_at_signup' => null,
            'currency' => 'GBP',
            'payment_method' => null,
            'auto_renew' => true,
            'billing_state' => 'ok',
            'past_due_since' => null,
            'last_payment_failure_reason' => null,
            'unpaid_reminder_sent_at' => null,
            'unpaid_reminder_count' => 0,
            'renewal_preference_asked_at' => null,
            'renewal_preference_source' => null,
            'contract_ends_at' => null,
            'renewal_count' => 0,
            'last_billing_date' => null,
            'last_payment_date' => null,
            'gocardless_subscription_id' => null,
            'gocardless_mandate_id' => null,
            'mandate_setup_url' => null,
            'mandate_setup_id' => null,

            // Cancellation
            'cancellation_reason' => null,
            'cancellation_notes' => null,
            'cancellation_requested_at' => null,
            'cancelled_by' => null,

            // Plan change metadata
            'previous_plan_id' => null,
            'pending_plan_id' => null,
            'plan_change_effective_date' => null,
            'plan_changed_at' => null,

            // Suspension / dormancy
            'suspended_at' => null,
            'suspended_reason' => null,

            // Notes
            'notes' => null,
        ];
    }

    /**
     * A day in the last month, moved back to the 28th when it falls on the
     * 29th, 30th or 31st.
     */
    private function startDateNotOnAMonthEnd(): string
    {
        $start = now()->subDays(fake()->numberBetween(0, 30));
        if ($start->day > 28) {
            $start->day(28);
        }

        return $start->toDateString();
    }

    protected function applyLifecycleTimestamps(Membership $membership): void
    {
        if ($membership->status === 'active' && $membership->activated_at === null) {
            $membership->activated_at = now();
        }

        if ($membership->status === 'paused' && $membership->paused_at === null) {
            $membership->paused_at = now()->subDays(7);
        }

        if ($membership->status === 'cancelled' && $membership->cancelled_at === null) {
            $membership->cancelled_at = now();
        }

        if ($membership->status === 'expired' && $membership->expired_at === null) {
            $membership->expired_at = now();
        }
    }
}
