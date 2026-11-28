<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A member's support case goes to their gym, not to the platform. The admin
 * support queue must not open, answer or close one by ticket number.
 */
class AdminSupportTicketScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_cannot_open_answer_or_close_a_member_support_case(): void
    {
        Notification::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'scope' => SupportTicket::SCOPE_MEMBER_SUPPORT,
            'created_by' => $member->id,
            'requester_user_id' => $member->id,
            'subject' => 'PIN access not working',
            'priority' => 'normal',
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.support-tickets.show', $ticket))
            ->assertNotFound();

        $this->actingAs($admin)
            ->post(route('admin.support-tickets.reply', $ticket), ['message' => 'Admin reply into a member case'])
            ->assertNotFound();

        $this->actingAs($admin)
            ->patch(route('admin.support-tickets.update-status', $ticket), ['status' => SupportTicket::STATUS_CLOSED])
            ->assertNotFound();

        $ticket->refresh();
        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->status);
        $this->assertSame(0, $ticket->messages()->count());
        Notification::assertNothingSent();
    }

    public function test_admin_still_handles_platform_support_tickets(): void
    {
        Notification::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create();
        $owner = User::factory()->create(['role' => User::ROLE_GYM_OWNER, 'gym_id' => $gym->id]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
            'created_by' => $owner->id,
            'subject' => 'Billing statement mismatch',
            'priority' => 'normal',
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.support-tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Billing statement mismatch');

        $this->actingAs($admin)
            ->post(route('admin.support-tickets.reply', $ticket), ['message' => 'Looking into it'])
            ->assertRedirect();

        $this->actingAs($admin)
            ->patch(route('admin.support-tickets.update-status', $ticket), ['status' => SupportTicket::STATUS_CLOSED])
            ->assertRedirect();

        $this->assertSame(SupportTicket::STATUS_CLOSED, $ticket->fresh()->status);
    }
}
