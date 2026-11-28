<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ReadsMembersPayload;
use Tests\TestCase;

class MemberAwaitingReceptionPaymentStatusTest extends TestCase
{
    use RefreshDatabase, ReadsMembersPayload;

    #[Test]
    public function members_index_displays_awaiting_reception_payment_status_for_kiosk_pending_members(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Kiosk',
            'last_name' => 'Pending',
            'email' => 'kiosk.pending.member@example.com',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'name' => 'Monthly Saver',
            'price' => 39.99,
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
        ]);

        $this->actingAs($owner);

        $response = $this->get(route('members.index'));

        $response->assertOk();

        $row = $this->memberRow($response, $member->full_name);
        $this->assertNotNull($row, 'The kiosk-pending member was missing from the payload.');
        $this->assertSame('awaiting_payment', $row['status']['key']);
        $this->assertSame('Awaiting payment', $row['status']['label']);
        $this->assertSame('Monthly Saver', $row['membership']['plan']);
    }

    #[Test]
    public function member_profile_displays_kiosk_pending_reception_payment_context(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Kiosk',
            'last_name' => 'Profile',
            'email' => 'kiosk.profile.member@example.com',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'name' => 'Monthly Saver',
            'price' => 49.99,
            'currency' => 'GBP',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(30)->toDateString(),
            'price_paid' => 49.99,
            'notes' => 'Registered via kiosk. Pending payment at reception.',
        ]);

        Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'source' => 'kiosk_pending_recall',
            'status' => 'awaiting_reception_payment',
            'payment_status' => 'pending',
            'transaction_number' => 'TXN-KIOSK-PENDING-001',
            'subtotal' => 49.99,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'total_amount' => 49.99,
            'amount_due' => 49.99,
            'currency' => 'GBP',
        ]);

        $this->actingAs($owner);

        $response = $this->get(route('members.show', $member));

        $response->assertOk();
        $response->assertSee('Kiosk registration awaiting reception payment');
        $response->assertSee('TXN-KIOSK-PENDING-001');
        $response->assertSee('Set Membership Active');
    }

    #[Test]
    public function member_profile_membership_history_shows_payment_method_for_each_membership_entry(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'name' => 'Single Session Pass',
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(),
            'payment_method' => 'cash',
        ]);

        $this->actingAs($owner);

        $response = $this->get(route('members.show', $member));

        $response->assertOk();
        $response->assertSee('"history":[{', false);
        $response->assertSee('"payment":"Cash"', false);
    }
}
