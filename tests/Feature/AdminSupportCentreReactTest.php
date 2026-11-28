<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\SupportTicketRepliedNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminSupportCentreReactTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        Carbon::setTestNow(Carbon::parse('2026-05-23 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_support_tickets_index_bootstraps_react_support_centre_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $assignee = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'name' => 'Daniel Kim',
            'first_name' => 'Daniel',
            'last_name' => 'Kim',
        ]);
        $gym = Gym::factory()->create([
            'name' => 'Peak Performance',
            'city' => 'Birmingham',
            'country' => 'UK',
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Priya Owner',
            'email' => 'owner@peak.test',
        ]);

        $ticket = SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'assigned_user_id' => $assignee->id,
            'subject' => 'Unable to process membership renewal',
            'status' => SupportTicket::STATUS_OPEN,
            'priority' => SupportTicket::PRIORITY_HIGH,
            'category' => 'billing',
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
            'updated_at' => Carbon::parse('2026-05-23 11:48:00', 'UTC'),
        ]);

        SupportTicketMessage::query()->create([
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'body' => 'The renewal payment keeps failing for active members.',
            'is_admin_reply' => false,
            'created_at' => Carbon::parse('2026-05-23 11:47:00', 'UTC'),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.support-tickets.index'));

        $response->assertOk();
        $response->assertSee('id="admin-support-centre-root"', false);
        $response->assertSee('id="admin-support-centre-props"', false);
        $response->assertSee('data-admin-support-centre-entry="resources/js/admin-support-centre/index.jsx"', false);
        $response->assertSee('/api/super-admin/support-centre', false);
        $response->assertSee('/api/super-admin/support-centre/tickets', false);
        $response->assertSee('Unable to process membership renewal');
        $response->assertSee('Peak Performance');
        $response->assertSee('Daniel Kim');
        $response->assertSee(route('admin.support-tickets.show', $ticket, absolute: false));
        $response->assertDontSee('Gyms Software Admin');
        $response->assertDontSee('Solutions');
        $response->assertDontSee('Pricing');
    }

    public function test_support_centre_api_lists_filterable_tickets_using_react_ticket_shape(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $assignee = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'name' => 'Sarah Johnson',
        ]);
        $gym = Gym::factory()->create([
            'name' => 'Fit Nation',
            'email' => 'hello@fitnation.test',
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Sam Owner',
            'email' => 'sam@fitnation.test',
        ]);

        $ticket = SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'assigned_user_id' => $assignee->id,
            'subject' => 'POS not syncing with member app',
            'status' => SupportTicket::STATUS_OPEN,
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'category' => 'billing',
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
            'created_at' => Carbon::parse('2026-05-23 09:30:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-23 11:15:00', 'UTC'),
        ]);

        SupportTicketMessage::query()->create([
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'body' => 'The point of sale app is not sending updates to members.',
            'is_admin_reply' => false,
            'created_at' => Carbon::parse('2026-05-23 11:10:00', 'UTC'),
        ]);

        SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'subject' => 'Hidden billing issue',
            'status' => SupportTicket::STATUS_CLOSED,
            'priority' => SupportTicket::PRIORITY_HIGH,
            'category' => 'billing',
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
        ]);

        $response = $this->actingAs($admin)
            ->getJson('/api/super-admin/support-centre?search=POS&status=open&per_page=5');

        $response->assertOk()
            ->assertJsonPath('filters.search', 'POS')
            ->assertJsonPath('filters.status', 'open')
            ->assertJsonPath('pagination.perPage', 5)
            ->assertJsonPath('tickets.0.id', (string) $ticket->id)
            ->assertJsonPath('tickets.0.ticketNumber', '#GS-' . str_pad((string) $ticket->id, 5, '0', STR_PAD_LEFT))
            ->assertJsonPath('tickets.0.gymName', 'Fit Nation')
            ->assertJsonPath('tickets.0.gymEmail', 'hello@fitnation.test')
            ->assertJsonPath('tickets.0.ownerName', 'Sam Owner')
            ->assertJsonPath('tickets.0.ownerEmail', 'sam@fitnation.test')
            ->assertJsonPath('tickets.0.subject', 'POS not syncing with member app')
            ->assertJsonPath('tickets.0.status', 'open')
            ->assertJsonPath('tickets.0.priority', 'medium')
            ->assertJsonPath('tickets.0.productArea', 'billing')
            ->assertJsonPath('tickets.0.assigneeName', 'Sarah Johnson')
            ->assertJsonPath('tickets.0.repliesCount', 1)
            ->assertJsonMissingPath('tickets.1');
    }

    public function test_support_centre_api_returns_ticket_detail_with_messages(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null, 'name' => 'Software Admin']);
        $gym = Gym::factory()->create(['name' => 'Core Fitness Studio']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Casey Owner',
            'email' => 'casey@core.test',
        ]);
        $ticket = SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'subject' => 'Class bookings not showing up',
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
            'priority' => SupportTicket::PRIORITY_HIGH,
            'category' => 'general',
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
        ]);

        SupportTicketMessage::query()->create([
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'body' => 'Members can book but the calendar stays empty.',
            'is_admin_reply' => false,
        ]);
        SupportTicketMessage::query()->create([
            'support_ticket_id' => $ticket->id,
            'user_id' => $admin->id,
            'body' => 'We are checking the booking sync job now.',
            'is_admin_reply' => true,
        ]);

        $this->actingAs($admin)
            ->getJson("/api/super-admin/support-centre/tickets/{$ticket->id}")
            ->assertOk()
            ->assertJsonPath('ticket.subject', 'Class bookings not showing up')
            ->assertJsonPath('ticket.status', 'in_progress')
            ->assertJsonPath('messages.0.body', 'Members can book but the calendar stays empty.')
            ->assertJsonPath('messages.0.authorName', 'Casey Owner')
            ->assertJsonPath('messages.0.isStaffReply', false)
            ->assertJsonPath('messages.1.authorName', 'Software Admin')
            ->assertJsonPath('messages.1.isStaffReply', true);
    }

    public function test_support_centre_api_creates_and_bulk_updates_tickets(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $assignee = User::factory()->softwareAdmin()->create(['gym_id' => null, 'name' => 'Alex Morgan']);
        $gym = Gym::factory()->create(['name' => 'BodyTech Club']);
        User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $createResponse = $this->actingAs($admin)->postJson('/api/super-admin/support-centre/tickets', [
            'gym_id' => $gym->id,
            'owner_name' => 'Morgan Owner',
            'owner_email' => 'owner@bodytech.test',
            'subject' => 'Billing discrepancy for May invoice',
            'message' => 'The May invoice total does not match their plan.',
            'priority' => 'urgent',
            'product_area' => 'billing',
            'assignee_id' => $assignee->id,
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('ticket.gymName', 'BodyTech Club')
            ->assertJsonPath('ticket.ownerEmail', 'owner@bodytech.test')
            ->assertJsonPath('ticket.priority', 'urgent')
            ->assertJsonPath('ticket.assigneeName', 'Alex Morgan');

        $ticketId = $createResponse->json('ticket.id');

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticketId,
            'gym_id' => $gym->id,
            'subject' => 'Billing discrepancy for May invoice',
            'assigned_user_id' => $assignee->id,
            'status' => SupportTicket::STATUS_OPEN,
        ]);

        $this->actingAs($admin)->patchJson('/api/super-admin/support-centre/tickets/bulk', [
            'ticket_ids' => [$ticketId],
            'status' => 'answered',
            'assignee_id' => null,
        ])->assertOk()
            ->assertJsonPath('updated', 1);

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticketId,
            'assigned_user_id' => null,
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
        ]);
    }

    public function test_support_centre_created_ticket_belongs_to_the_gym_owner_and_tells_them(): void
    {
        Notification::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['server_node_id' => null]);
        $firstOwner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'email' => 'second.owner@bodytech.test']);

        $ticketId = $this->actingAs($admin)->postJson('/api/super-admin/support-centre/tickets', [
            'gym_id' => $gym->id,
            'owner_name' => 'Second Owner',
            'owner_email' => 'Second.Owner@bodytech.test',
            'subject' => 'We refunded your May invoice',
            'message' => 'The duplicate charge has been refunded.',
            'priority' => 'medium',
            'product_area' => 'billing',
        ])->assertCreated()->json('ticket.id');

        $ticket = SupportTicket::query()->findOrFail($ticketId);

        $this->assertSame($owner->id, $ticket->requester_user_id);
        $this->assertSame($admin->id, $ticket->created_by);
        $this->assertTrue(SupportTicket::query()->forOwner($owner)->whereKey($ticket->id)->exists());
        $this->assertTrue($owner->can('view', $ticket));
        $this->assertTrue($owner->can('reply', $ticket));

        Notification::assertSentTo(
            $owner,
            SupportTicketRepliedNotification::class,
            fn (SupportTicketRepliedNotification $notification): bool => $notification->ticket->is($ticket)
                && $notification->message->body === 'The duplicate charge has been refunded.',
        );
        Notification::assertNotSentTo($admin, SupportTicketRepliedNotification::class);
        Notification::assertNotSentTo($firstOwner, SupportTicketRepliedNotification::class);

        // With no matching email the ticket goes to the gym's first owner.
        $secondTicketId = $this->actingAs($admin)->postJson('/api/super-admin/support-centre/tickets', [
            'gym_id' => $gym->id,
            'subject' => 'Card reader firmware',
            'priority' => 'low',
        ])->assertCreated()->json('ticket.id');

        $this->assertSame($firstOwner->id, SupportTicket::query()->findOrFail($secondTicketId)->requester_user_id);
    }

    public function test_support_centre_refuses_a_ticket_for_a_gym_with_no_owner_account(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['server_node_id' => null]);

        $this->actingAs($admin)->postJson('/api/super-admin/support-centre/tickets', [
            'gym_id' => $gym->id,
            'owner_email' => 'nobody@bodytech.test',
            'subject' => 'Billing discrepancy for May invoice',
            'message' => 'The May invoice total does not match their plan.',
            'priority' => 'urgent',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('gym_id');

        $this->assertDatabaseMissing('support_tickets', ['gym_id' => $gym->id]);
        $this->assertDatabaseMissing('support_ticket_messages', ['body' => 'The May invoice total does not match their plan.']);
    }

    public function test_support_centre_created_ticket_is_sent_whole_to_the_gym_node(): void
    {
        Notification::fake();
        config()->set('cluster.node_id', 'admin-node-uuid');

        ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
            'api_token_hash' => bcrypt('admin-cluster-token'),
            'api_token_encrypted' => encrypt('admin-cluster-token'),
        ]);
        $node = ServerNode::query()->create([
            'name' => 'Client Node B',
            'url' => 'https://node-b.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('node-b-token'),
            'api_token_encrypted' => encrypt('node-b-token'),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        // The owner's account is on the gym's node; the admin has no copy.
        $gym = Gym::factory()->create(['server_node_id' => $node->id]);

        Http::fake([
            'https://node-b.example/*' => Http::response(['success' => true], 200),
        ]);

        $ticketId = $this->actingAs($admin)->postJson('/api/super-admin/support-centre/tickets', [
            'gym_id' => $gym->id,
            'owner_name' => 'Morgan Owner',
            'owner_email' => 'owner@bodytech.test',
            'subject' => 'We refunded your May invoice',
            'message' => 'The duplicate charge has been refunded.',
            'priority' => 'urgent',
            'product_area' => 'billing',
        ])->assertCreated()->json('ticket.id');

        $ticket = SupportTicket::query()->findOrFail($ticketId);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($ticket, $gym): bool {
            return str_contains($request->url(), 'https://node-b.example/api/internal/support-tickets/apply-admin-update')
                && data_get($request->data(), 'ticket_uuid') === (string) $ticket->uuid
                && data_get($request->data(), 'status') === SupportTicket::STATUS_OPEN
                && data_get($request->data(), 'ticket.gym_uuid') === (string) $gym->uuid
                && data_get($request->data(), 'ticket.subject') === 'We refunded your May invoice'
                && data_get($request->data(), 'ticket.priority') === SupportTicket::PRIORITY_URGENT
                && data_get($request->data(), 'ticket.category') === 'billing'
                && data_get($request->data(), 'ticket.requester_email') === 'owner@bodytech.test'
                && data_get($request->data(), 'message.body') === 'The duplicate charge has been refunded.'
                && data_get($request->data(), 'message.is_staff_reply') === true;
        });

        Notification::assertNothingSent();

        // A ticket opened before the subject was capped can be longer than
        // the node, and the admin node on the way back, will take.
        $ticket->forceFill(['subject' => str_repeat('a', 200)])->saveQuietly();
        app(\App\Services\SupportTicketClusterSyncService::class)->syncAdminUpdateToSourceNode($ticket->fresh());

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'ticket.subject') === str_repeat('a', 180));
    }

    public function test_support_centre_refuses_a_subject_longer_than_a_gym_node_can_send_back(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['server_node_id' => null]);
        User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($admin)->postJson('/api/super-admin/support-centre/tickets', [
            'gym_id' => $gym->id,
            'subject' => str_repeat('a', 181),
            'priority' => 'medium',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('subject');

        $this->assertDatabaseMissing('support_tickets', ['gym_id' => $gym->id]);

        $this->actingAs($admin)->postJson('/api/super-admin/support-centre/tickets', [
            'gym_id' => $gym->id,
            'subject' => str_repeat('a', 180),
            'priority' => 'medium',
        ])->assertCreated();
    }

    public function test_support_centre_bulk_status_change_is_sent_to_the_gym_node(): void
    {
        config()->set('cluster.node_id', 'admin-node-uuid');

        ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
            'api_token_hash' => bcrypt('admin-cluster-token'),
            'api_token_encrypted' => encrypt('admin-cluster-token'),
        ]);
        $node = ServerNode::query()->create([
            'name' => 'Client Node B',
            'url' => 'https://node-b.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('node-b-token'),
            'api_token_encrypted' => encrypt('node-b-token'),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $assignee = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $nodeGym = Gym::factory()->create(['server_node_id' => $node->id]);
        $nodeOwner = User::factory()->gymOwner()->create(['gym_id' => $nodeGym->id]);
        $localGym = Gym::factory()->create(['server_node_id' => null]);
        $localOwner = User::factory()->gymOwner()->create(['gym_id' => $localGym->id]);

        $makeTicket = fn (Gym $gym, User $owner, string $status): SupportTicket => SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'subject' => 'Door reader offline',
            'status' => $status,
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'category' => 'general',
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
        ]);

        $nodeTicket = $makeTicket($nodeGym, $nodeOwner, SupportTicket::STATUS_OPEN);
        $alreadyClosed = $makeTicket($nodeGym, $nodeOwner, SupportTicket::STATUS_CLOSED);
        $localTicket = $makeTicket($localGym, $localOwner, SupportTicket::STATUS_OPEN);

        Http::fake([
            'https://node-b.example/*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($admin)->patchJson('/api/super-admin/support-centre/tickets/bulk', [
            'ticket_ids' => [$nodeTicket->id],
            'assignee_id' => $assignee->id,
        ])->assertOk();

        Http::assertNothingSent();

        $this->actingAs($admin)->patchJson('/api/super-admin/support-centre/tickets/bulk', [
            'ticket_ids' => [$nodeTicket->id, $alreadyClosed->id, $localTicket->id],
            'status' => 'closed',
        ])->assertOk()
            ->assertJsonPath('updated', 3);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($nodeTicket, $admin): bool {
            return str_contains($request->url(), 'https://node-b.example/api/internal/support-tickets/apply-admin-update')
                && data_get($request->data(), 'ticket_uuid') === (string) $nodeTicket->uuid
                && data_get($request->data(), 'status') === SupportTicket::STATUS_CLOSED
                && data_get($request->data(), 'closed_at') !== null
                && data_get($request->data(), 'closed_by_uuid') === (string) $admin->fresh()->uuid;
        });

        $this->actingAs($admin)->patchJson('/api/super-admin/support-centre/tickets/bulk', [
            'ticket_ids' => [$nodeTicket->id],
            'status' => 'open',
        ])->assertOk();

        Http::assertSentCount(2);
        Http::assertSent(function ($request) use ($nodeTicket): bool {
            return data_get($request->data(), 'ticket_uuid') === (string) $nodeTicket->uuid
                && data_get($request->data(), 'status') === SupportTicket::STATUS_OPEN
                && data_get($request->data(), 'closed_at') === null
                && data_get($request->data(), 'closed_by_uuid') === null;
        });
    }

    public function test_support_centre_api_uses_realistic_low_volume_operational_states(): void
    {
        SupportTicket::query()->platformSupport()->delete();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null, 'name' => 'Software Admin']);
        $gym = Gym::factory()->create([
            'name' => 'Iron Paradise Gym',
            'email' => 'hello@iron.test',
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Mr. Iron',
            'email' => 'owner@iron.test',
        ]);

        $ticket = SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'requester_name' => 'Mr. Iron',
            'requester_email' => 'owner@iron.test',
            'subject' => 'Visual QA support centre ticket',
            'status' => SupportTicket::STATUS_OPEN,
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'category' => 'general',
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
            'created_at' => Carbon::parse('2026-05-23 11:37:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-23 11:48:00', 'UTC'),
        ]);
        $ticket->forceFill([
            'created_at' => Carbon::parse('2026-05-23 11:37:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-23 11:48:00', 'UTC'),
        ])->saveQuietly();

        $ownerMessage = SupportTicketMessage::query()->create([
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'body' => 'Can someone check the support centre layout?',
            'is_admin_reply' => false,
            'created_at' => Carbon::parse('2026-05-23 11:37:00', 'UTC'),
        ]);
        $ownerMessage->forceFill([
            'created_at' => Carbon::parse('2026-05-23 11:37:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-23 11:37:00', 'UTC'),
        ])->saveQuietly();

        $adminMessage = SupportTicketMessage::query()->create([
            'support_ticket_id' => $ticket->id,
            'user_id' => $admin->id,
            'body' => 'We are reviewing it now.',
            'is_admin_reply' => true,
            'created_at' => Carbon::parse('2026-05-23 11:48:00', 'UTC'),
        ]);
        $adminMessage->forceFill([
            'created_at' => Carbon::parse('2026-05-23 11:48:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-23 11:48:00', 'UTC'),
        ])->saveQuietly();

        $response = $this->actingAs($admin)->getJson('/api/super-admin/support-centre');

        $response->assertOk()
            ->assertJsonPath('kpis.0.id', 'total')
            ->assertJsonPath('kpis.0.value', '1')
            ->assertJsonPath('kpis.0.subtext', '1 new this month')
            ->assertJsonPath('kpis.0.trend', null)
            ->assertJsonPath('kpis.0.sparkline', null)
            ->assertJsonPath('kpis.1.subtext', 'Needs first response')
            ->assertJsonPath('kpis.1.sparkline', null)
            ->assertJsonPath('kpis.2.subtext', 'No waiting replies')
            ->assertJsonPath('kpis.2.sparkline', null)
            ->assertJsonPath('kpis.3.subtext', 'No replies sent today')
            ->assertJsonPath('kpis.3.sparkline', null)
            ->assertJsonPath('kpis.4.subtext', 'All clear')
            ->assertJsonPath('kpis.4.sparkline', null)
            ->assertJsonPath('kpis.5.value', '—')
            ->assertJsonPath('kpis.5.subtext', 'Not enough data')
            ->assertJsonPath('kpis.5.sparkline', null)
            ->assertJsonPath('performance.resolutionRate', '—')
            ->assertJsonPath('performance.resolutionHelper', 'No resolved tickets')
            ->assertJsonPath('performance.csatScore', '—')
            ->assertJsonPath('performance.csatHelper', 'No ratings yet')
            ->assertJsonPath('performance.avgResolutionTime', '—')
            ->assertJsonPath('performance.avgResolutionHelper', 'No resolved tickets')
            ->assertJsonPath('performance.backlog', '1')
            ->assertJsonPath('performance.backlogHelper', 'Open ticket')
            ->assertJsonPath('needsAttention.0.reason', 'Unassigned for 23m')
            ->assertJsonPath('needsAttention.0.slaLabel', '7h 37m remaining')
            ->assertJsonPath('needsAttention.0.priorityLabel', 'Medium')
            ->assertJsonPath('tickets.0.rowMeta', 'Iron Paradise Gym · Owner: Mr. Iron · Support / QA · opened 23m ago · 2 replies')
            ->assertJsonPath('recentActivity.0.type', 'reply_sent')
            ->assertJsonPath('recentActivity.0.ticketNumber', '#GS-' . str_pad((string) $ticket->id, 5, '0', STR_PAD_LEFT))
            ->assertJsonPath('recentActivity.0.gymName', 'Iron Paradise Gym')
            ->assertJsonFragment(['type' => 'ticket_created', 'actionText' => 'Iron Paradise Gym created'])
            ->assertJsonFragment(['type' => 'priority_changed', 'actionText' => 'Priority set to Medium'])
            ->assertJsonFragment(['type' => 'unassigned', 'actionText' => 'Ticket assigned to Unassigned queue']);

        $systemEventTimes = collect($response->json('recentActivity'))
            ->whereIn('type', ['ticket_created', 'priority_changed', 'unassigned'])
            ->pluck('time')
            ->values();

        $this->assertGreaterThan(1, $systemEventTimes->unique()->count());
    }
}
