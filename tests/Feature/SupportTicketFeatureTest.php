<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Models\SupportTicket;
use App\Models\User;
use App\Http\Middleware\ValidateInternalApiRequest;
use App\Notifications\SupportTicketOwnerMessageNotification;
use App\Notifications\SupportTicketRepliedNotification;
use App\Notifications\SupportTicketStatusChangedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportTicketFeatureTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function owner_can_create_and_reply_to_a_support_ticket(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $response = $this->actingAs($owner)->post(route('support-tickets.store'), [
            'subject' => 'Cannot access member report',
            'priority' => 'high',
            'message' => 'The report page shows a blank screen after login.',
        ]);

        $ticket = SupportTicket::query()->firstOrFail();

        $response->assertRedirect(route('support-tickets.show', $ticket));

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'scope' => 'platform_support',
            'subject' => 'Cannot access member report',
            'priority' => 'high',
            'status' => 'open',
            'notify_via_email' => 1,
        ]);

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'is_admin_reply' => 0,
            'is_staff_reply' => 0,
        ]);

        $reply = $this->actingAs($owner)->post(route('support-tickets.reply', $ticket), [
            'message' => 'Still happening after cache clear.',
        ]);

        $reply->assertRedirect();

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => 'waiting_on_staff',
        ]);

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'body' => 'Still happening after cache clear.',
            'is_admin_reply' => 0,
            'is_staff_reply' => 0,
        ]);
    }

    #[Test]
    public function legacy_support_urls_are_removed_while_owner_support_tickets_use_neutral_paths(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $this->assertSame('/support-tickets', route('support-tickets.index', [], false));
        $this->assertSame('/support-tickets/create', route('support-tickets.create', [], false));

        $this->actingAs($owner)->get('/help-centre')->assertNotFound();
        $this->actingAs($owner)->get('/help-centre/create')->assertNotFound();
        $this->actingAs($owner)->get('/help-centre/docs')->assertNotFound();
        $this->actingAs($owner)->get('/help-centre/docs/overview/index')->assertNotFound();
        $this->actingAs($owner)->get('/help-centre/docs-assets/dashboard-overview.png')->assertNotFound();
    }

    #[Test]
    public function owner_cannot_view_other_owners_tickets_even_in_same_gym_or_other_gyms(): void
    {
        $gymA = Gym::factory()->create();
        $gymB = Gym::factory()->create();

        $ownerA = User::factory()->gymOwner()->create(['gym_id' => $gymA->id]);
        $ownerSameGym = User::factory()->gymOwner()->create(['gym_id' => $gymA->id]);
        $ownerOtherGym = User::factory()->gymOwner()->create(['gym_id' => $gymB->id]);

        $ticket = SupportTicket::create([
            'gym_id' => $gymA->id,
            'created_by' => $ownerA->id,
            'subject' => 'Billing statement mismatch',
            'priority' => 'normal',
            'status' => 'open',
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => $ownerA->id,
            'body' => 'Invoice amount does not match plan.',
            'is_admin_reply' => false,
        ]);

        $this->actingAs($ownerSameGym)
            ->get(route('support-tickets.show', $ticket))
            ->assertForbidden();

        $this->actingAs($ownerOtherGym)
            ->get(route('support-tickets.show', $ticket))
            ->assertForbidden();
    }

    #[Test]
    public function super_admin_reply_sends_database_notification_with_expected_payload_and_deeplink(): void
    {
        Notification::fake();

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $admin = User::factory()->softwareAdmin()->create();

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Need help with kiosk setup',
            'priority' => 'urgent',
            'status' => 'owner_replied',
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'Kiosk setup page fails on save.',
            'is_admin_reply' => false,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.support-tickets.reply', $ticket), [
            'message' => 'Thanks for the report. We have deployed a fix, please refresh and retry.',
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => $admin->id,
            'is_admin_reply' => 1,
            'is_staff_reply' => 1,
        ]);

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => 'waiting_on_requester',
        ]);

        Notification::assertSentTo(
            $owner,
            SupportTicketRepliedNotification::class,
            function (SupportTicketRepliedNotification $notification, array $channels) use ($owner, $ticket): bool {
                $data = $notification->toDatabase($owner);

                return in_array('database', $channels, true)
                    && ($data['title'] ?? null) === 'New reply to your support ticket'
                    && ($data['action_url'] ?? null) === route('support-tickets.show', $ticket->id)
                    && data_get($data, 'entity.type') === 'support_ticket'
                    && data_get($data, 'entity.id') === $ticket->id;
            }
        );
    }

    #[Test]
    public function gym_owner_cannot_access_super_admin_ticket_queue_routes(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($owner)
            ->get(route('admin.support-tickets.index'))
            ->assertForbidden();
    }

    #[Test]
    public function super_admin_sees_sidebar_badge_for_unread_owner_support_messages(): void
    {
        Notification::swap($this->app->make(\Illuminate\Notifications\ChannelManager::class));

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $admin = User::factory()->softwareAdmin()->create();

        $this->actingAs($owner)->post(route('support-tickets.store'), [
            'subject' => 'Need access fix',
            'priority' => 'normal',
            'message' => 'Owner message for admin unread badge check.',
        ])->assertRedirect();

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $admin->id,
            'type' => SupportTicketOwnerMessageNotification::class,
            'read_at' => null,
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.support-tickets.index'))
            ->assertOk();

        // The admin sidebar is a React island; the unread badge ships in the
        // JSON props payload rather than server-rendered markup.
        $nav = $this->decodeJsonIslandProps($response->getContent(), 'admin-sidebar-nav-props');
        $supportItem = collect($nav)
            ->flatMap(fn (array $section): array => $section['items'] ?? [])
            ->firstWhere('href', route('admin.support-tickets.index'));

        $this->assertNotNull($supportItem, 'Support Tickets item missing from admin sidebar nav payload.');
        $this->assertSame('1', $supportItem['badge'] ?? null);
    }

    #[Test]
    public function owner_sees_header_unread_count_and_dashboard_alert_for_unread_admin_reply(): void
    {
        Notification::swap($this->app->make(\Illuminate\Notifications\ChannelManager::class));

        $package = GymPackage::create([
            'code' => 'support-alerts-plan',
            'name' => 'Support Alerts Plan',
            'description' => 'Package fixture for support unread dashboard alert visibility.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $admin = User::factory()->softwareAdmin()->create();

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Dashboard unread indicator',
            'priority' => 'normal',
            'status' => 'open',
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'Initial owner message.',
            'is_admin_reply' => false,
        ]);

        $this->actingAs($admin)->post(route('admin.support-tickets.reply', $ticket), [
            'message' => 'Admin response to create unread owner notification.',
        ])->assertRedirect();

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $owner->id,
            'type' => SupportTicketRepliedNotification::class,
            'read_at' => null,
        ]);

        // Subscribed owners no longer get a platform-support sidebar badge;
        // the unread count surfaces through the React app-header notifications
        // payload instead.
        $response = $this->actingAs($owner)
            ->get(route('support-tickets.index'))
            ->assertOk();

        $header = $this->decodeJsonIslandProps($response->getContent(), 'app-header-props');
        $this->assertSame(1, data_get($header, 'notifications.count'));
        $this->assertSame('1', data_get($header, 'notifications.countLabel'));

        // The dashboard surfaces the unread reply in its "Needs your attention" list,
        // which the React island reads from the embedded JSON props.
        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSeeText('unread support reply')
            ->assertSeeText('support-tickets');
    }

    #[Test]
    public function owner_can_disable_email_notifications_when_creating_support_ticket(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner)->post(route('support-tickets.store'), [
            'subject' => 'No email please',
            'priority' => 'normal',
            'message' => 'Please keep this in-app only.',
            'notify_via_email' => '0',
        ])->assertRedirect();

        $this->assertDatabaseHas('support_tickets', [
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'No email please',
            'notify_via_email' => 0,
        ]);
    }

    #[Test]
    public function support_tickets_index_shows_create_ticket_cta_even_when_owner_has_existing_tickets(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Existing ticket should not hide create action',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'Initial owner message.',
            'is_admin_reply' => false,
        ]);

        $response = $this->actingAs($owner)->get(route('support-tickets.index'));

        $response->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'support-tickets-props');

        $this->assertSame(route('support-tickets.create'), data_get($payload, 'routes.create'));
        $this->assertSame($ticket->id, data_get($payload, 'tickets.0.id'));
        $this->assertSame('Existing ticket should not hide create action', data_get($payload, 'tickets.0.subject'));
    }

    #[Test]
    public function support_tickets_data_endpoint_returns_filtered_payload(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $open = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Kiosk frozen at check-in',
            'priority' => SupportTicket::PRIORITY_HIGH,
            'status' => SupportTicket::STATUS_OPEN,
            'category' => 'hardware',
            'last_reply_at' => now(),
        ]);

        SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Closed billing question',
            'priority' => SupportTicket::PRIORITY_LOW,
            'status' => SupportTicket::STATUS_CLOSED,
            'category' => 'billing',
            'last_reply_at' => now(),
            'closed_at' => now(),
        ]);

        $response = $this->actingAs($owner)
            ->getJson(route('support-tickets.data', ['status' => 'open']))
            ->assertOk();

        $tickets = $response->json('tickets');

        $this->assertCount(1, $tickets);
        $this->assertSame($open->id, $tickets[0]['id']);
        $this->assertSame('open', $tickets[0]['status']['value']);
        $this->assertSame('Hardware', $tickets[0]['category']['label']);
        $this->assertTrue($tickets[0]['can_reply']);

        $stats = collect($response->json('stats'))->keyBy('key');
        $this->assertSame('1', $stats['open']['value']);
        $this->assertSame('of 2 total', $stats['open']['sub']);

        // Search by ticket reference finds the row regardless of status filter.
        $searched = $this->actingAs($owner)
            ->getJson(route('support-tickets.data', ['search' => '#' . $open->id]))
            ->assertOk()
            ->json('tickets');

        $this->assertCount(1, $searched);
        $this->assertSame($open->id, $searched[0]['id']);
    }

    #[Test]
    public function resolving_a_ticket_counts_as_unread_for_the_owner_until_viewed(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $admin = User::factory()->softwareAdmin()->create();

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Ticket resolved without a final reply',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
            'last_reply_at' => now(),
        ]);

        $this->actingAs($admin)->patch(route('admin.support-tickets.update-status', $ticket), [
            'status' => SupportTicket::STATUS_CLOSED,
        ])->assertRedirect();

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $owner->id,
            'type' => \App\Notifications\SupportTicketStatusChangedNotification::class,
            'read_at' => null,
        ]);

        // The unread resolution shows on the sidebar Support Center badge.
        $response = $this->actingAs($owner)->get(route('support-tickets.index'))->assertOk();
        $nav = $this->decodeJsonIslandProps($response->getContent(), 'owner-sidebar-nav-props');
        $supportCenter = collect($nav)
            ->flatMap(fn (array $section) => $section['items'] ?? [])
            ->firstWhere('href', route('support-tickets.index'));

        $this->assertNotNull($supportCenter);
        $this->assertSame('1', $supportCenter['badge'] ?? null);

        // Viewing the ticket clears it.
        $this->actingAs($owner)->get(route('support-tickets.show', $ticket))->assertOk();

        $this->assertDatabaseMissing('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $owner->id,
            'type' => \App\Notifications\SupportTicketStatusChangedNotification::class,
            'read_at' => null,
        ]);
    }

    #[Test]
    public function owner_can_reply_from_the_tickets_table_via_json(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Answered ticket awaiting the owner',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
            'last_reply_at' => now(),
        ]);

        $this->actingAs($owner)
            ->postJson(route('support-tickets.reply', $ticket), [
                'message' => 'Replying straight from the table.',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Your reply has been added to the ticket.');

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'body' => 'Replying straight from the table.',
        ]);

        $this->assertSame(
            SupportTicket::STATUS_WAITING_ON_STAFF,
            $ticket->fresh()->status,
        );
    }

    #[Test]
    public function support_reply_notification_includes_mail_channel_only_when_ticket_email_notifications_are_enabled(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $emailEnabledTicket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Email enabled ticket',
            'priority' => 'normal',
            'status' => 'open',
            'notify_via_email' => true,
            'last_reply_at' => now(),
        ]);

        $emailEnabledMessage = $emailEnabledTicket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'Admin reply body',
            'is_admin_reply' => true,
        ]);

        $emailEnabledNotification = new SupportTicketRepliedNotification($emailEnabledTicket, $emailEnabledMessage);
        $this->assertSame(['database', 'mail'], $emailEnabledNotification->via($owner));

        $emailDisabledTicket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Email disabled ticket',
            'priority' => 'normal',
            'status' => 'open',
            'notify_via_email' => false,
            'last_reply_at' => now(),
        ]);

        $emailDisabledMessage = $emailDisabledTicket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'Admin reply body',
            'is_admin_reply' => true,
        ]);

        $emailDisabledNotification = new SupportTicketRepliedNotification($emailDisabledTicket, $emailDisabledMessage);
        $this->assertSame(['database'], $emailDisabledNotification->via($owner));
    }

    #[Test]
    public function owner_activity_on_client_node_syncs_support_ticket_to_admin_internal_endpoint(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');

        ServerNode::query()->create([
            'uuid' => 'client-node-uuid',
            'name' => 'Client Node',
            'url' => 'https://client.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('client-token'),
            'api_token_encrypted' => encrypt('client-token'),
        ]);

        ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
        ]);

        Http::fake([
            'https://admin.example/*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($owner)->post(route('support-tickets.store'), [
            'subject' => 'Node sync test ticket',
            'priority' => 'high',
            'message' => 'This ticket should be mirrored to admin.',
        ])->assertRedirect();

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'https://admin.example/api/internal/support-tickets/sync')
                && data_get($request->data(), 'ticket.subject') === 'Node sync test ticket'
                && data_get($request->data(), 'message.body') === 'This ticket should be mirrored to admin.'
                && data_get($request->data(), 'message.is_admin_reply') === false;
        });
    }

    #[Test]
    public function owner_activity_sync_does_not_guess_current_node_identity_from_app_url_when_node_id_is_stale(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://node-local.example');
        config()->set('cluster.node_id', 'stale-node-id');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');
        config()->set('app.url', 'https://node-local.example');

        ServerNode::query()->create([
            'uuid' => 'real-client-node-uuid',
            'name' => 'Client Node Local',
            'url' => 'https://node-local.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('fresh-client-node-token'),
            'api_token_encrypted' => encrypt('fresh-client-node-token'),
        ]);

        ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Master Admin Node',
            'url' => 'https://admin.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
            'api_token_hash' => bcrypt('master-token'),
            'api_token_encrypted' => encrypt('master-token'),
        ]);

        Http::fake([
            'https://admin.example/*' => Http::response(['success' => true], 200),
            'https://node-local.example/*' => Http::response(['success' => false, 'message' => 'should-not-call-local'], 500),
        ]);

        $this->actingAs($owner)->post(route('support-tickets.store'), [
            'subject' => 'Admin URL fallback sync test',
            'priority' => 'normal',
            'message' => 'This should sync to the master admin URL.',
        ])->assertRedirect();

        Http::assertNotSent(function ($request): bool {
            return str_contains($request->url(), '/api/internal/support-tickets/sync');
        });
    }

    #[Test]
    public function owner_activity_syncs_to_admin_when_node_role_is_admin_but_current_node_is_registered_as_client(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');
        config()->set('app.url', 'https://node-1.example');

        ServerNode::query()->create([
            'uuid' => 'client-node-uuid',
            'name' => 'Client Node One',
            'url' => 'https://node-1.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('cluster-token'),
            'api_token_encrypted' => encrypt('cluster-token'),
        ]);

        ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
        ]);

        Http::fake([
            'https://admin.example/*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($owner)->post(route('support-tickets.store'), [
            'subject' => 'Role mismatch sync test ticket',
            'priority' => 'high',
            'message' => 'This ticket should still mirror to admin.',
        ])->assertRedirect();

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'https://admin.example/api/internal/support-tickets/sync')
                && data_get($request->data(), 'ticket.subject') === 'Role mismatch sync test ticket'
                && data_get($request->data(), 'message.body') === 'This ticket should still mirror to admin.';
        });
    }

    #[Test]
    public function internal_support_ticket_sync_creates_admin_queue_ticket_for_remote_gym(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $node = ServerNode::query()->create([
            'name' => 'Client Node A',
            'url' => 'https://node-a.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('node-a-token'),
            'api_token_encrypted' => encrypt('node-a-token'),
        ]);

        $gym = Gym::factory()->create([
            'uuid' => '11111111-1111-1111-1111-111111111111',
            'name' => 'Remote Gym Alpha',
            'server_node_id' => $node->id,
        ]);

        $admin = User::factory()->softwareAdmin()->create();

        $payload = [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'slug' => $gym->slug,
                'email' => $gym->email,
                'phone' => $gym->phone,
                'is_active' => true,
            ],
            'ticket' => [
                'uuid' => '22222222-2222-2222-2222-222222222222',
                'gym_uuid' => $gym->uuid,
                'created_by_uuid' => null,
                'closed_by_uuid' => null,
                'subject' => 'Node-hosted queue visibility',
                'status' => SupportTicket::STATUS_OPEN,
                'priority' => SupportTicket::PRIORITY_HIGH,
                'notify_via_email' => true,
                'last_reply_at' => now()->toIso8601String(),
                'closed_at' => null,
                'created_at' => now()->subMinute()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
            'message' => [
                'user_uuid' => null,
                'body' => 'Owner opened this from a client node.',
                'is_admin_reply' => false,
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
        ];

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('support_tickets', [
            'uuid' => '22222222-2222-2222-2222-222222222222',
            'gym_id' => $gym->id,
            'subject' => 'Node-hosted queue visibility',
            'status' => SupportTicket::STATUS_OPEN,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.support-tickets.index'))
            ->assertOk()
            ->assertSee('Node-hosted queue visibility');

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $admin->id,
            'type' => SupportTicketOwnerMessageNotification::class,
            'read_at' => null,
        ]);
    }

    #[Test]
    public function internal_support_ticket_sync_creates_shadow_creator_user_when_creator_uuid_is_missing_locally(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $hostNode = $this->makeClientNode('Shadow Owner Host');

        $gym = Gym::factory()->create([
            'uuid' => '99111111-1111-1111-1111-111111111111',
            'name' => 'Remote Gym Shadow Owner',
            'server_node_id' => $hostNode->id,
        ]);

        $this->app->instance('cluster_caller', $hostNode);

        $creatorUuid = '99222222-2222-2222-2222-222222222222';
        $ticketUuid = '99333333-3333-3333-3333-333333333333';

        $payload = [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'slug' => $gym->slug,
                'email' => $gym->email,
                'phone' => $gym->phone,
                'is_active' => true,
            ],
            'ticket' => [
                'uuid' => $ticketUuid,
                'gym_uuid' => $gym->uuid,
                'created_by_uuid' => $creatorUuid,
                'closed_by_uuid' => null,
                'subject' => 'Shadow owner sync',
                'status' => SupportTicket::STATUS_OPEN,
                'priority' => SupportTicket::PRIORITY_NORMAL,
                'notify_via_email' => true,
                'last_reply_at' => now()->toIso8601String(),
                'closed_at' => null,
                'created_at' => now()->subMinutes(2)->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
            'message' => [
                'user_uuid' => $creatorUuid,
                'body' => 'Owner message from a remote node where user is not replicated yet.',
                'is_admin_reply' => false,
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
            'users' => [
                'creator' => [
                    'uuid' => $creatorUuid,
                    'name' => 'Node Owner',
                    'first_name' => 'Node',
                    'last_name' => 'Owner',
                    'email' => 'node.owner@example.test',
                    'role' => 'gym_owner',
                    'is_active' => true,
                ],
                'message_author' => [
                    'uuid' => $creatorUuid,
                    'name' => 'Node Owner',
                    'first_name' => 'Node',
                    'last_name' => 'Owner',
                    'email' => 'node.owner@example.test',
                    'role' => 'gym_owner',
                    'is_active' => true,
                ],
            ],
        ];

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $shadowUser = User::query()
            ->withoutGlobalScope('gym')
            ->where('uuid', $creatorUuid)
            ->first();

        $this->assertNotNull($shadowUser);
        $this->assertSame('Node Owner', $shadowUser->name);
        $this->assertSame('node.owner@example.test', $shadowUser->email);
        $this->assertSame('gym_owner', $shadowUser->role);

        $this->assertDatabaseHas('support_tickets', [
            'uuid' => $ticketUuid,
            'created_by' => $shadowUser->id,
            'subject' => 'Shadow owner sync',
        ]);

        $ticket = SupportTicket::query()->where('uuid', $ticketUuid)->firstOrFail();
        $ticket->load('creator');

        $this->assertNotNull($ticket->creator);
        $this->assertSame('Node Owner', $ticket->creator->full_name);
    }

    #[Test]
    public function a_ticket_from_a_node_that_no_longer_hosts_the_gym_does_not_move_the_gym(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $oldNode = $this->makeClientNode('Old Node A');
        $newNode = $this->makeClientNode('New Node B');

        // The gym was moved to B. A's queued reply from before the move, or an
        // owner on the copy the move left on A, reaches the admin afterwards.
        $gym = Gym::factory()->create([
            'uuid' => '12121212-1212-1212-1212-121212121212',
            'name' => 'Moved Gym',
            'phone' => '01000 000000',
            'is_active' => true,
            'server_node_id' => $newNode->id,
        ]);

        $this->app->instance('cluster_caller', $oldNode);

        $creatorUuid = '12343434-3434-3434-3434-343434343434';
        $payload = $this->ticketSyncPayload($gym, '12565656-5656-5656-5656-565656565656', [
            'name' => 'Stale Copy Name',
            'phone' => '09999 999999',
            'is_active' => false,
        ], $creatorUuid);

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $gym->refresh();
        $this->assertSame((int) $newNode->id, (int) $gym->server_node_id);
        $this->assertSame('Moved Gym', $gym->name);
        $this->assertSame('01000 000000', $gym->phone);
        $this->assertTrue((bool) $gym->is_active);

        // The owner's message still reaches the support queue.
        $this->assertDatabaseHas('support_tickets', [
            'uuid' => '12565656-5656-5656-5656-565656565656',
            'gym_id' => $gym->id,
        ]);

        // A node that does not host the gym adds nobody to it, not even the
        // gym owner account its copy of the ticket names.
        $this->assertFalse(User::query()->withoutGlobalScope('gym')->withTrashed()->where('uuid', $creatorUuid)->exists());
        $this->assertFalse(User::query()->withoutGlobalScope('gym')->withTrashed()->where('email', 'node.person.1234@example.test')->exists());
    }

    #[Test]
    public function a_queued_reply_from_a_node_that_no_longer_hosts_the_gym_does_not_reopen_a_closed_ticket(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $oldNode = $this->makeClientNode('Old Node A');
        $newNode = $this->makeClientNode('New Node B');

        $gym = Gym::factory()->create([
            'uuid' => '15151515-1515-1515-1515-151515151515',
            'server_node_id' => $newNode->id,
        ]);

        // The admin closed the ticket after the gym moved to B.
        $closedAt = now()->subMinutes(5)->startOfSecond();
        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'subject' => 'Card reader will not pair',
            'status' => SupportTicket::STATUS_CLOSED,
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'last_reply_at' => now()->subHours(2),
            'closed_at' => $closedAt,
        ]);
        $ticket->forceFill(['uuid' => '15565656-5656-5656-5656-565656565656'])->save();

        $this->app->instance('cluster_caller', $oldNode);

        // A's copy still has the ticket open, under its old subject.
        $payload = $this->ticketSyncPayload($gym, '15565656-5656-5656-5656-565656565656');
        $payload['ticket']['subject'] = 'Old subject on the stale copy';
        $payload['ticket']['priority'] = SupportTicket::PRIORITY_URGENT;

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => true]);

        $ticket->refresh();
        $this->assertSame(SupportTicket::STATUS_CLOSED, $ticket->status);
        $this->assertNotNull($ticket->closed_at);
        $this->assertSame('Card reader will not pair', $ticket->subject);
        $this->assertSame(SupportTicket::PRIORITY_NORMAL, $ticket->priority);
        $this->assertSame((int) $gym->id, (int) $ticket->gym_id);

        // The owner's words are still on the ticket for the support team.
        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'body' => 'Owner wrote this on a node.',
        ]);
    }

    #[Test]
    public function a_ticket_from_a_node_that_does_not_host_a_deleted_gym_does_not_restore_it(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $otherNode = $this->makeClientNode('Other Node');
        $hostNode = $this->makeClientNode('Host Node');

        $gym = Gym::factory()->create([
            'uuid' => '13131313-1313-1313-1313-131313131313',
            'server_node_id' => $hostNode->id,
        ]);
        $gym->delete();

        $this->app->instance('cluster_caller', $otherNode);

        $this->postJson('/api/internal/support-tickets/sync', $this->ticketSyncPayload($gym, '13575757-5757-5757-5757-575757575757'))
            ->assertOk()
            ->assertJson(['success' => true]);

        $gym = Gym::query()->withTrashed()->findOrFail($gym->id);
        $this->assertTrue($gym->trashed());
        $this->assertSame((int) $hostNode->id, (int) $gym->server_node_id);
    }

    #[Test]
    public function a_ticket_from_the_gyms_own_node_updates_the_gym_but_never_creates_a_platform_admin(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $hostNode = $this->makeClientNode('Host Node');

        $gym = Gym::factory()->create([
            'uuid' => '14141414-1414-1414-1414-141414141414',
            'name' => 'Hosted Gym',
            'server_node_id' => $hostNode->id,
        ]);

        $this->app->instance('cluster_caller', $hostNode);

        $creatorUuid = '14343434-3434-3434-3434-343434343434';
        $payload = $this->ticketSyncPayload($gym, '14565656-5656-5656-5656-565656565656', [
            'name' => 'Hosted Gym Renamed',
        ], $creatorUuid);
        $payload['users']['creator']['role'] = 'software_admin';

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $gym->refresh();
        $this->assertSame('Hosted Gym Renamed', $gym->name);
        $this->assertSame((int) $hostNode->id, (int) $gym->server_node_id);

        $this->assertFalse(User::query()
            ->withoutGlobalScope('gym')
            ->withTrashed()
            ->where('uuid', $creatorUuid)
            ->where('role', 'software_admin')
            ->exists());
        $this->assertFalse(User::query()
            ->withoutGlobalScope('gym')
            ->where('email', 'node.person.1434@example.test')
            ->exists());
        $this->assertDatabaseHas('support_tickets', [
            'uuid' => '14565656-5656-5656-5656-565656565656',
            'created_by' => null,
        ]);
    }

    #[Test]
    public function owner_closing_and_reopening_a_ticket_on_a_client_node_sends_the_status_to_the_admin(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');

        ServerNode::query()->create([
            'uuid' => 'client-node-uuid',
            'name' => 'Client Node',
            'url' => 'https://client.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('client-token'),
            'api_token_encrypted' => encrypt('client-token'),
        ]);

        ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
        ]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'subject' => 'Door reader stopped working',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_ANSWERED,
            'last_reply_at' => now()->subHour(),
        ]);

        Http::fake([
            'https://admin.example/*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($owner)
            ->post(route('support-tickets.close', $ticket))
            ->assertRedirect();

        Http::assertSent(function ($request) use ($ticket, $owner): bool {
            return str_contains($request->url(), 'https://admin.example/api/internal/support-tickets/sync')
                && data_get($request->data(), 'ticket.uuid') === (string) $ticket->uuid
                && data_get($request->data(), 'ticket.status') === SupportTicket::STATUS_CLOSED
                && data_get($request->data(), 'ticket.closed_at') !== null
                && data_get($request->data(), 'ticket.closed_by_uuid') === (string) $owner->uuid
                && data_get($request->data(), 'users.closer.uuid') === (string) $owner->uuid
                && ! array_key_exists('message', $request->data());
        });

        $this->actingAs($owner)
            ->post(route('support-tickets.reopen', $ticket))
            ->assertRedirect();

        Http::assertSent(function ($request) use ($ticket): bool {
            return str_contains($request->url(), 'https://admin.example/api/internal/support-tickets/sync')
                && data_get($request->data(), 'ticket.uuid') === (string) $ticket->uuid
                && data_get($request->data(), 'ticket.status') === SupportTicket::STATUS_WAITING_ON_STAFF
                && data_get($request->data(), 'ticket.closed_at') === null
                && data_get($request->data(), 'ticket.closed_by_uuid') === null
                && ! array_key_exists('message', $request->data());
        });
    }

    #[Test]
    public function a_status_change_from_the_gyms_own_node_closes_and_reopens_the_admin_copy_without_a_message(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $hostNode = $this->makeClientNode('Host Node');

        $gym = Gym::factory()->create([
            'uuid' => '16161616-1616-1616-1616-161616161616',
            'server_node_id' => $hostNode->id,
        ]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $admin = User::factory()->softwareAdmin()->create();

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'subject' => 'Queued reply from a node',
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'last_reply_at' => now()->subHours(2),
        ]);
        $ticket->forceFill(['uuid' => '16565656-5656-5656-5656-565656565656'])->save();

        $this->app->instance('cluster_caller', $hostNode);

        // The owner closed the ticket on the node.
        $payload = $this->ticketSyncPayload($gym, '16565656-5656-5656-5656-565656565656', [], (string) $owner->uuid);
        unset($payload['message'], $payload['users']);
        $payload['ticket']['status'] = SupportTicket::STATUS_CLOSED;
        $payload['ticket']['closed_at'] = now()->toIso8601String();
        $payload['ticket']['closed_by_uuid'] = (string) $owner->uuid;

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => false]);

        $ticket->refresh();
        $this->assertSame(SupportTicket::STATUS_CLOSED, $ticket->status);
        $this->assertNotNull($ticket->closed_at);
        $this->assertSame((int) $owner->id, (int) $ticket->closed_by);

        // Then reopened it without writing a reply.
        $payload['ticket']['status'] = SupportTicket::STATUS_WAITING_ON_STAFF;
        $payload['ticket']['closed_at'] = null;
        $payload['ticket']['closed_by_uuid'] = null;

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => false]);

        $ticket->refresh();
        $this->assertSame(SupportTicket::STATUS_WAITING_ON_STAFF, $ticket->status);
        $this->assertNull($ticket->closed_at);
        $this->assertNull($ticket->closed_by);

        $this->assertDatabaseCount('support_ticket_messages', 0);
        $this->assertDatabaseMissing('notifications', [
            'notifiable_id' => $admin->id,
            'type' => SupportTicketOwnerMessageNotification::class,
        ]);
    }

    #[Test]
    public function a_status_change_without_a_message_does_not_create_a_ticket_or_let_another_node_close_one(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $otherNode = $this->makeClientNode('Other Node');
        $hostNode = $this->makeClientNode('Host Node');

        $gym = Gym::factory()->create([
            'uuid' => '17171717-1717-1717-1717-171717171717',
            'server_node_id' => $hostNode->id,
        ]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'subject' => 'Card reader will not pair',
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'last_reply_at' => now()->subHours(2),
        ]);
        $ticket->forceFill(['uuid' => '17565656-5656-5656-5656-565656565656'])->save();

        // A node that does not host the gym cannot close the admin's ticket.
        $this->app->instance('cluster_caller', $otherNode);

        $payload = $this->ticketSyncPayload($gym, '17565656-5656-5656-5656-565656565656');
        unset($payload['message']);
        $payload['ticket']['status'] = SupportTicket::STATUS_CLOSED;
        $payload['ticket']['closed_at'] = now()->toIso8601String();

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $ticket->refresh();
        $this->assertSame(SupportTicket::STATUS_WAITING_ON_STAFF, $ticket->status);
        $this->assertNull($ticket->closed_at);

        // A status change for a ticket the admin never received has nothing to
        // show the support team, so it is refused and the node tries again.
        $this->app->instance('cluster_caller', $hostNode);

        $unknown = $this->ticketSyncPayload($gym, '17575757-5757-5757-5757-575757575757');
        unset($unknown['message']);
        $unknown['ticket']['status'] = SupportTicket::STATUS_CLOSED;

        $this->postJson('/api/internal/support-tickets/sync', $unknown)
            ->assertStatus(404)
            ->assertJson(['success' => false]);

        $this->assertDatabaseMissing('support_tickets', [
            'uuid' => '17575757-5757-5757-5757-575757575757',
        ]);
    }

    #[Test]
    public function times_sent_by_a_node_in_the_gyms_timezone_are_stored_in_the_admins_own(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $hostNode = $this->makeClientNode('Host Node');

        $gym = Gym::factory()->create([
            'uuid' => '18181818-1818-1818-1818-181818181818',
            'server_node_id' => $hostNode->id,
        ]);

        $this->app->instance('cluster_caller', $hostNode);

        // A UK gym in summer: the node writes its times an hour ahead of UTC.
        $payload = $this->ticketSyncPayload($gym, '18565656-5656-5656-5656-565656565656');
        $payload['ticket']['status'] = SupportTicket::STATUS_CLOSED;
        $payload['ticket']['created_at'] = '2026-07-01T09:58:00+01:00';
        $payload['ticket']['updated_at'] = '2026-07-01T10:05:00+01:00';
        $payload['ticket']['last_reply_at'] = '2026-07-01T10:00:00+01:00';
        $payload['ticket']['closed_at'] = '2026-07-01T10:05:00+01:00';
        $payload['message']['created_at'] = '2026-07-01T10:00:00+01:00';
        $payload['message']['updated_at'] = '2026-07-01T10:00:00+01:00';

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => true]);

        $ticket = DB::table('support_tickets')->where('uuid', '18565656-5656-5656-5656-565656565656')->first();
        $this->assertSame('2026-07-01 08:58:00', (string) $ticket->created_at);
        $this->assertSame('2026-07-01 09:05:00', (string) $ticket->updated_at);
        $this->assertSame('2026-07-01 09:00:00', (string) $ticket->last_reply_at);
        $this->assertSame('2026-07-01 09:05:00', (string) $ticket->closed_at);

        $message = DB::table('support_ticket_messages')->where('support_ticket_id', $ticket->id)->first();
        $this->assertSame('2026-07-01 09:00:00', (string) $message->created_at);
        $this->assertSame('2026-07-01 09:00:00', (string) $message->updated_at);

        // The node sending the same message again does not add it twice.
        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => false]);

        $this->assertDatabaseCount('support_ticket_messages', 1);
    }

    #[Test]
    public function a_message_stored_an_hour_out_by_older_code_is_not_added_again_when_the_node_resends_it(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $hostNode = $this->makeClientNode('Host Node');

        $gym = Gym::factory()->create([
            'uuid' => '19191919-1919-1919-1919-191919191919',
            'server_node_id' => $hostNode->id,
        ]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'subject' => 'Queued reply from a node',
            'status' => SupportTicket::STATUS_OPEN,
            'priority' => SupportTicket::PRIORITY_NORMAL,
        ]);
        $ticket->forceFill(['uuid' => '19565656-5656-5656-5656-565656565656'])->save();

        // Sent at 10:00 +01:00 and stored as 10:00, not 09:00.
        $stored = $ticket->messages()->create([
            'body' => 'Owner wrote this on a node.',
            'is_admin_reply' => false,
        ]);
        DB::table('support_ticket_messages')->where('id', $stored->id)->update([
            'created_at' => '2026-07-01 10:00:00',
            'updated_at' => '2026-07-01 10:00:00',
        ]);

        $this->app->instance('cluster_caller', $hostNode);

        $payload = $this->ticketSyncPayload($gym, '19565656-5656-5656-5656-565656565656');
        $payload['message']['created_at'] = '2026-07-01T10:00:00+01:00';
        $payload['message']['updated_at'] = '2026-07-01T10:00:00+01:00';

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => false]);

        $this->assertDatabaseCount('support_ticket_messages', 1);
    }

    private function makeClientNode(string $name): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://'.Str::slug($name).'.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('token-'.$name),
            'api_token_encrypted' => encrypt('token-'.$name),
        ]);
    }

    /**
     * @param  array<string, mixed>  $gymOverrides
     * @return array<string, mixed>
     */
    private function ticketSyncPayload(Gym $gym, string $ticketUuid, array $gymOverrides = [], ?string $creatorUuid = null): array
    {
        $payload = [
            'gym' => array_merge([
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'slug' => $gym->slug,
                'email' => $gym->email,
                'phone' => $gym->phone,
                'is_active' => true,
            ], $gymOverrides),
            'ticket' => [
                'uuid' => $ticketUuid,
                'gym_uuid' => $gym->uuid,
                'created_by_uuid' => $creatorUuid,
                'closed_by_uuid' => null,
                'subject' => 'Queued reply from a node',
                'status' => SupportTicket::STATUS_OPEN,
                'priority' => SupportTicket::PRIORITY_NORMAL,
                'notify_via_email' => true,
                'last_reply_at' => now()->toIso8601String(),
                'closed_at' => null,
                'created_at' => now()->subMinute()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
            'message' => [
                'user_uuid' => $creatorUuid,
                'body' => 'Owner wrote this on a node.',
                'is_admin_reply' => false,
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
        ];

        if ($creatorUuid !== null) {
            $payload['users'] = [
                'creator' => [
                    'uuid' => $creatorUuid,
                    'name' => 'Node Person',
                    'first_name' => 'Node',
                    'last_name' => 'Person',
                    'email' => 'node.person.'.substr($creatorUuid, 0, 4).'@example.test',
                    'role' => 'gym_owner',
                    'is_active' => true,
                ],
            ];
        }

        return $payload;
    }

    #[Test]
    public function internal_support_ticket_sync_handles_slug_collision_and_non_email_gym_contact_value(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        Gym::factory()->create([
            'slug' => 'remote-gym-alpha',
        ]);

        $gymUuid = '77777777-7777-7777-7777-777777777777';
        $gymName = 'Remote Gym Alpha';
        $gymSlug = 'remote-gym-alpha';

        $payload = [
            'gym' => [
                'uuid' => $gymUuid,
                'name' => $gymName,
                'slug' => $gymSlug,
                'email' => 'not-an-email-value',
                'phone' => null,
                'is_active' => true,
            ],
            'ticket' => [
                'uuid' => '88888888-8888-8888-8888-888888888888',
                'gym_uuid' => $gymUuid,
                'created_by_uuid' => null,
                'closed_by_uuid' => null,
                'subject' => 'Sync should survive slug collisions',
                'status' => SupportTicket::STATUS_OPEN,
                'priority' => SupportTicket::PRIORITY_HIGH,
                'notify_via_email' => true,
                'last_reply_at' => now()->toIso8601String(),
                'closed_at' => null,
                'created_at' => now()->subMinute()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
            'message' => [
                'user_uuid' => null,
                'body' => 'Owner opened this from a client node with conflicting slug.',
                'is_admin_reply' => false,
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
        ];

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('support_tickets', [
            'uuid' => '88888888-8888-8888-8888-888888888888',
            'subject' => 'Sync should survive slug collisions',
            'status' => SupportTicket::STATUS_OPEN,
        ]);

        $syncedGym = Gym::query()->where('uuid', '77777777-7777-7777-7777-777777777777')->firstOrFail();
        $this->assertNotSame('remote-gym-alpha', $syncedGym->slug);
        $this->assertSame('not-an-email-value', $syncedGym->email);
    }

    #[Test]
    public function internal_support_ticket_sync_rejects_node_id_mismatch_even_when_signature_uses_a_registered_node_token(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.api_token', null);

        $nodeToken = 'node-c-shared-secret-token';

        $node = ServerNode::query()->create([
            'uuid' => '44444444-4444-4444-4444-444444444444',
            'name' => 'Client Node C',
            'url' => 'https://node-c.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt($nodeToken),
            'api_token_encrypted' => encrypt($nodeToken),
        ]);

        $gym = Gym::factory()->create([
            'uuid' => '55555555-5555-5555-5555-555555555555',
            'name' => 'Remote Gym Mismatch Node Id',
            'server_node_id' => $node->id,
        ]);

        $payload = [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'slug' => $gym->slug,
                'email' => $gym->email,
                'phone' => $gym->phone,
                'is_active' => true,
            ],
            'ticket' => [
                'uuid' => '66666666-6666-6666-6666-666666666666',
                'gym_uuid' => $gym->uuid,
                'created_by_uuid' => null,
                'closed_by_uuid' => null,
                'subject' => 'Node ID mismatch support sync',
                'status' => SupportTicket::STATUS_OPEN,
                'priority' => SupportTicket::PRIORITY_HIGH,
                'notify_via_email' => true,
                'last_reply_at' => now()->toIso8601String(),
                'closed_at' => null,
                'created_at' => now()->subMinute()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
            'message' => [
                'user_uuid' => null,
                'body' => 'Owner opened this while NODE_ID drifted.',
                'is_admin_reply' => false,
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ],
        ];

        $jsonPayload = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $nonce = Str::random(32);
        $path = '/api/internal/support-tickets/sync';

        $signaturePayload = implode('.', [
            'POST',
            $path,
            hash('sha256', $jsonPayload),
            $timestamp,
            $nonce,
        ]);
        $signature = hash_hmac('sha256', $signaturePayload, $nodeToken);

        $this->call(
            'POST',
            $path,
            [],
            [],
            [],
            [
                'HTTP_X_CLUSTER_NODE_ID' => 'stale-node-id-that-does-not-match-db-uuid',
                'HTTP_X_CLUSTER_TIMESTAMP' => $timestamp,
                'HTTP_X_CLUSTER_NONCE' => $nonce,
                'HTTP_X_CLUSTER_SIGNATURE' => $signature,
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            $jsonPayload,
        )
            // ValidateInternalApiRequest now rejects unknown node ids before
            // the controller runs, as a generic 401 that does not reveal
            // whether the node exists.
            ->assertStatus(401)
            ->assertJson([
                'success' => false,
                'message' => 'Invalid cluster authentication.',
            ]);

        $this->assertDatabaseMissing('support_tickets', [
            'uuid' => '66666666-6666-6666-6666-666666666666',
        ]);
    }

    #[Test]
    public function admin_reply_on_remote_ticket_back_syncs_to_source_node(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.node_id', 'admin-node-uuid');

        $node = ServerNode::query()->create([
            'name' => 'Client Node B',
            'url' => 'https://node-b.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('node-b-token'),
            'api_token_encrypted' => encrypt('node-b-token'),
        ]);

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

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $admin = User::factory()->softwareAdmin()->create();

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Back-sync check',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'Initial owner message.',
            'is_admin_reply' => false,
        ]);

        Http::fake([
            'https://node-b.example/*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($admin)->post(route('admin.support-tickets.reply', $ticket), [
            'message' => 'Admin reply for remote sync.',
        ])->assertRedirect();

        Http::assertSent(function ($request) use ($ticket): bool {
            return str_contains($request->url(), 'https://node-b.example/api/internal/support-tickets/apply-admin-update')
                && data_get($request->data(), 'ticket_uuid') === (string) $ticket->uuid
                && data_get($request->data(), 'status') === SupportTicket::STATUS_ANSWERED
                && data_get($request->data(), 'message.body') === 'Admin reply for remote sync.'
                && data_get($request->data(), 'message.is_admin_reply') === true;
        });
    }

    #[Test]
    public function admin_node_leaves_the_owner_notification_to_the_gyms_own_node(): void
    {
        Notification::fake();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.node_id', 'admin-node-uuid');

        $node = ServerNode::query()->create([
            'name' => 'Client Node C',
            'url' => 'https://node-c.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('node-c-token'),
            'api_token_encrypted' => encrypt('node-c-token'),
        ]);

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

        $gym = Gym::factory()->create(['server_node_id' => $node->id]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $admin = User::factory()->softwareAdmin()->create();

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Hosted on another node',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        Http::fake([
            'https://node-c.example/*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($admin)->post(route('admin.support-tickets.reply', $ticket), [
            'message' => 'Reply the gym node will pass on.',
        ])->assertRedirect();

        $this->actingAs($admin)->patch(route('admin.support-tickets.update-status', $ticket), [
            'status' => SupportTicket::STATUS_CLOSED,
        ])->assertRedirect();

        $this->actingAs($admin)->patchJson('/api/super-admin/support-centre/tickets/bulk', [
            'ticket_ids' => [$ticket->id],
            'status' => 'open',
        ])->assertOk()->assertJson(['updated' => 1]);

        // Each change still reaches the gym's node, which tells the owner.
        Http::assertSentCount(3);
        Notification::assertNothingSentTo($owner);
    }

    #[Test]
    public function admin_node_still_notifies_the_owner_of_a_gym_it_hosts_itself(): void
    {
        Notification::fake();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.node_id', 'admin-node-uuid');

        $adminNode = ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
            'api_token_hash' => bcrypt('admin-cluster-token'),
            'api_token_encrypted' => encrypt('admin-cluster-token'),
        ]);

        $gym = Gym::factory()->create(['server_node_id' => $adminNode->id]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $admin = User::factory()->softwareAdmin()->create();

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Hosted on the admin node',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        Http::fake();

        $this->actingAs($admin)->post(route('admin.support-tickets.reply', $ticket), [
            'message' => 'Reply sent from the node that hosts the gym.',
        ])->assertRedirect();

        $this->actingAs($admin)->patch(route('admin.support-tickets.update-status', $ticket), [
            'status' => SupportTicket::STATUS_CLOSED,
        ])->assertRedirect();

        Http::assertNothingSent();
        Notification::assertSentTo($owner, SupportTicketRepliedNotification::class);
        Notification::assertSentTo($owner, SupportTicketStatusChangedNotification::class);
    }

    #[Test]
    public function applying_admin_update_on_client_node_is_idempotent_and_notifies_owner_once(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Client update idempotency',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'Initial owner side message.',
            'is_admin_reply' => false,
        ]);

        $createdAt = now()->toIso8601String();
        $payload = [
            'ticket_uuid' => (string) $ticket->uuid,
            'status' => SupportTicket::STATUS_ANSWERED,
            'closed_at' => null,
            'closed_by_uuid' => null,
            'message' => [
                'user_uuid' => null,
                'body' => 'Admin mirrored response.',
                'is_admin_reply' => true,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ],
        ];

        $this->postJson('/api/internal/support-tickets/apply-admin-update', $payload)
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message_created' => true,
            ]);

        $this->postJson('/api/internal/support-tickets/apply-admin-update', $payload)
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message_created' => false,
            ]);

        $this->assertDatabaseCount('support_ticket_messages', 2);

        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $owner->id,
            'type' => SupportTicketRepliedNotification::class,
            'read_at' => null,
        ]);
    }

    #[Test]
    public function owner_ticket_on_a_client_node_sends_its_category_and_files_to_admin(): void
    {
        Storage::fake('public', ['url' => 'https://client.example/storage']);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');

        ServerNode::query()->create([
            'uuid' => 'client-node-uuid',
            'name' => 'Client Node',
            'url' => 'https://client.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'api_token_hash' => bcrypt('client-token'),
            'api_token_encrypted' => encrypt('client-token'),
        ]);

        ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example',
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
        ]);

        Http::fake([
            'https://admin.example/*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($owner)->post(route('support-tickets.store'), [
            'subject' => 'Card payment failed',
            'priority' => 'high',
            'category' => 'billing',
            'impact_level' => 'blocker',
            'message' => 'Screenshot of the error attached.',
            'attachments' => [UploadedFile::fake()->create('error.png', 12, 'image/png')],
        ])->assertRedirect();

        Http::assertSent(function ($request): bool {
            $file = data_get($request->data(), 'message.attachments.0');

            return str_contains($request->url(), 'https://admin.example/api/internal/support-tickets/sync')
                && data_get($request->data(), 'ticket.category') === 'billing'
                && data_get($request->data(), 'ticket.impact_level') === 'blocker'
                && is_array($file)
                && $file['original_name'] === 'error.png'
                && str_starts_with((string) $file['url'], 'https://client.example/storage/support-tickets/')
                && !array_key_exists('path', $file)
                && !array_key_exists('disk', $file);
        });
    }

    #[Test]
    public function admin_keeps_the_category_and_files_of_a_ticket_synced_from_a_client_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $node = $this->makeClientNode('Node Files');
        $gym = Gym::factory()->create(['server_node_id' => $node->id]);
        app()->instance('cluster_caller', $node);

        $payload = $this->ticketSyncPayload($gym, '16565656-5656-5656-5656-565656565656');
        $payload['ticket']['category'] = 'billing';
        $payload['ticket']['impact_level'] = 'blocker';
        $payload['message']['attachments'] = [
            [
                'disk' => 'public',
                'path' => 'support-tickets/7/messages/9/abc.png',
                'url' => 'https://node-files.example/storage/support-tickets/7/messages/9/abc.png',
                'original_name' => 'error.png',
                'mime_type' => 'image/png',
                'size' => 12288,
                'human_size' => '12 KB',
            ],
            [
                'url' => 'javascript:alert(1)',
                'original_name' => 'notes.txt',
            ],
        ];

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => true]);

        $ticket = SupportTicket::query()->where('uuid', '16565656-5656-5656-5656-565656565656')->firstOrFail();
        $this->assertSame('billing', $ticket->category);
        $this->assertSame('blocker', $ticket->impact_level);

        $files = $ticket->messages()->firstOrFail()->attachments;
        $this->assertCount(2, $files);
        $this->assertSame('https://node-files.example/storage/support-tickets/7/messages/9/abc.png', $files[0]['url']);
        $this->assertSame('error.png', $files[0]['original_name']);
        $this->assertSame('12 KB', $files[0]['human_size']);
        // The file is on the client node. A path kept here would name a file
        // on this node's own disk, which a gym purge or move would then act on.
        $this->assertArrayNotHasKey('path', $files[0]);
        $this->assertArrayNotHasKey('disk', $files[0]);
        // Only web links are kept; the file is still listed by name.
        $this->assertNull($files[1]['url']);
        $this->assertSame('notes.txt', $files[1]['original_name']);

        // A node on older code sends no category: the admin's value stays.
        unset($payload['ticket']['category'], $payload['ticket']['impact_level'], $payload['message']['attachments']);
        $payload['message']['body'] = 'A second message without files.';

        $this->postJson('/api/internal/support-tickets/sync', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => true]);

        $this->assertSame('billing', $ticket->fresh()->category);
    }

    #[Test]
    public function admin_reply_with_a_file_sends_the_file_link_to_the_source_node(): void
    {
        Storage::fake('public', ['url' => 'https://admin.example/storage']);

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.node_id', 'admin-node-uuid');

        $node = $this->makeClientNode('Node Reply Files');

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

        $gym = Gym::factory()->create(['server_node_id' => $node->id]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $admin = User::factory()->softwareAdmin()->create();

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Invoice copy',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        Http::fake([
            'https://node-reply-files.example/*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($admin)->post(route('admin.support-tickets.reply', $ticket), [
            'message' => 'Your invoice is attached.',
            'attachments' => [UploadedFile::fake()->create('invoice.pdf', 20, 'application/pdf')],
        ])->assertRedirect();

        Http::assertSent(function ($request): bool {
            $file = data_get($request->data(), 'message.attachments.0');

            return str_contains($request->url(), 'https://node-reply-files.example/api/internal/support-tickets/apply-admin-update')
                && is_array($file)
                && $file['original_name'] === 'invoice.pdf'
                && str_starts_with((string) $file['url'], 'https://admin.example/storage/support-tickets/')
                && !array_key_exists('path', $file);
        });
    }

    #[Test]
    public function client_node_keeps_the_files_on_an_admin_reply(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Invoice copy',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        $createdAt = now()->toIso8601String();

        $this->postJson('/api/internal/support-tickets/apply-admin-update', [
            'ticket_uuid' => (string) $ticket->uuid,
            'status' => SupportTicket::STATUS_ANSWERED,
            'closed_at' => null,
            'closed_by_uuid' => null,
            'message' => [
                'user_uuid' => null,
                'body' => 'Your invoice is attached.',
                'is_admin_reply' => true,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
                'attachments' => [[
                    'path' => 'support-tickets/3/messages/4/xyz.pdf',
                    'url' => 'https://admin.example/storage/support-tickets/3/messages/4/xyz.pdf',
                    'original_name' => 'invoice.pdf',
                    'human_size' => '20 KB',
                ]],
            ],
        ])->assertOk()->assertJson(['success' => true, 'message_created' => true]);

        $files = $ticket->messages()->firstOrFail()->attachments;
        $this->assertCount(1, $files);
        $this->assertSame('https://admin.example/storage/support-tickets/3/messages/4/xyz.pdf', $files[0]['url']);
        $this->assertSame('invoice.pdf', $files[0]['original_name']);
        $this->assertArrayNotHasKey('path', $files[0]);

        $shown = app(\App\Services\SupportTicketShowPayload::class)->build($owner, $ticket->fresh());
        $this->assertStringContainsString('invoice.pdf', json_encode($shown));
    }

    #[Test]
    public function client_node_creates_a_ticket_platform_support_opened_and_gives_it_to_the_owner(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $firstOwner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'email' => 'owner@bodytech.test']);

        $ticketUuid = (string) Str::uuid();
        $createdAt = now()->subMinutes(5)->toIso8601String();
        $payload = [
            'ticket_uuid' => $ticketUuid,
            'status' => SupportTicket::STATUS_OPEN,
            'closed_at' => null,
            'closed_by_uuid' => null,
            'ticket' => [
                'gym_uuid' => (string) $gym->uuid,
                'subject' => 'We refunded your May invoice',
                'priority' => SupportTicket::PRIORITY_URGENT,
                'category' => 'billing',
                'requester_name' => 'Morgan Owner',
                'requester_email' => 'Owner@bodytech.test',
                'created_at' => $createdAt,
            ],
            'message' => [
                'user_uuid' => null,
                'body' => 'The duplicate charge has been refunded.',
                'is_admin_reply' => true,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ],
        ];

        $this->postJson('/api/internal/support-tickets/apply-admin-update', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => true]);

        // A second delivery of the same update adds nothing.
        $this->postJson('/api/internal/support-tickets/apply-admin-update', $payload)
            ->assertOk()
            ->assertJson(['success' => true, 'message_created' => false]);

        $this->assertSame(1, SupportTicket::query()->where('uuid', $ticketUuid)->count());
        $ticket = SupportTicket::query()->where('uuid', $ticketUuid)->firstOrFail();

        $this->assertSame($gym->id, $ticket->gym_id);
        $this->assertSame($owner->id, $ticket->requester_user_id);
        $this->assertSame('We refunded your May invoice', $ticket->subject);
        $this->assertSame(SupportTicket::PRIORITY_URGENT, $ticket->priority);
        $this->assertSame('billing', $ticket->category);
        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->status);
        $this->assertTrue($ticket->isPlatformSupport());
        $this->assertSame(1, $ticket->messages()->count());

        $this->assertTrue(SupportTicket::query()->forOwner($owner)->whereKey($ticket->id)->exists());
        $this->assertTrue($owner->can('view', $ticket));
        $this->assertTrue($owner->can('reply', $ticket));

        $this->assertSame(1, $owner->notifications()->where('type', SupportTicketRepliedNotification::class)->count());
        $this->assertSame(0, $firstOwner->notifications()->count());
    }

    #[Test]
    public function client_node_still_refuses_an_admin_update_for_a_ticket_it_cannot_create(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        // A gym with no owner account on this node.
        $gym = Gym::factory()->create();

        $base = [
            'status' => SupportTicket::STATUS_OPEN,
            'closed_at' => null,
            'closed_by_uuid' => null,
        ];

        // No ticket details: only a status change for a ticket this node never had.
        $this->postJson('/api/internal/support-tickets/apply-admin-update', $base + [
            'ticket_uuid' => (string) Str::uuid(),
        ])->assertStatus(404);

        $this->postJson('/api/internal/support-tickets/apply-admin-update', $base + [
            'ticket_uuid' => (string) Str::uuid(),
            'ticket' => [
                'gym_uuid' => (string) $gym->uuid,
                'subject' => 'Nobody here to read this',
                'priority' => SupportTicket::PRIORITY_NORMAL,
            ],
        ])->assertStatus(404);

        $this->postJson('/api/internal/support-tickets/apply-admin-update', $base + [
            'ticket_uuid' => (string) Str::uuid(),
            'ticket' => [
                'gym_uuid' => (string) Str::uuid(),
                'subject' => 'A gym this node does not host',
                'priority' => SupportTicket::PRIORITY_NORMAL,
            ],
        ])->assertStatus(404);

        $this->assertSame(0, SupportTicket::query()->count());
    }

    #[Test]
    public function new_ticket_page_links_back_to_the_ticket_list(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner)
            ->get(route('support-tickets.create'))
            ->assertOk()
            ->assertSee('Back to Support Tickets');
    }

    /**
     * Decode the JSON props payload of a React island rendered as
     * <script type="application/json" id="...">{...}</script>.
     *
     * @return array<mixed>
     */
    private function decodeJsonIslandProps(string $html, string $scriptId): array
    {
        $pattern = '/<script[^>]*\bid="' . preg_quote($scriptId, '/') . '"[^>]*>(.*?)<\/script>/s';

        $this->assertMatchesRegularExpression(
            $pattern,
            $html,
            "JSON island script tag #{$scriptId} not found in response."
        );

        preg_match($pattern, $html, $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
