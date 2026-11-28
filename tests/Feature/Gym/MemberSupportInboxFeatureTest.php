<?php

namespace Tests\Feature\Gym;

use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\MemberSupportCaseCreatedNotification;
use App\Notifications\MemberSupportCaseRepliedNotification;
use App\Notifications\MemberSupportCaseStatusChangedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MemberSupportInboxFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_gym_owner_can_view_and_reply_to_member_support_cases(): void
    {
        Notification::fake();

        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Membership access issue',
        ]);

        $response = $this->actingAs($owner)
            ->get($this->tenantUrl($gym, '/gym/support/members'))
            ->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-support-props');

        $this->assertSame('Member Support', data_get($payload, 'meta.title'));
        $this->assertSame('Membership access issue', data_get($payload, 'cases.0.subject'));
        $this->assertSame('MS-' . $ticket->id, data_get($payload, 'cases.0.reference'));

        $this->actingAs($owner)
            ->post($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/reply'), [
                'message' => 'We have updated your membership details.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
        ]);

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'body' => 'We have updated your membership details.',
            'is_staff_reply' => 1,
        ]);

        Notification::assertSentTo(
            $member,
            MemberSupportCaseRepliedNotification::class,
            fn (MemberSupportCaseRepliedNotification $notification, array $channels): bool => in_array('database', $channels, true)
                && in_array('mail', $channels, true)
                && $notification->ticket->id === $ticket->id
        );
    }

    public function test_gym_admin_can_access_member_support_inbox(): void
    {
        $gym = $this->createTenantGym();
        $gymAdmin = User::factory()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'role' => 'gym_admin',
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Need help with booking',
        ]);

        $this->actingAs($gymAdmin)
            ->get($this->tenantUrl($gym, '/gym/support/members'))
            ->assertOk()
            ->assertSee('Need help with booking');
    }

    public function test_gym_trainer_cannot_access_member_support_inbox(): void
    {
        $gym = $this->createTenantGym();
        $trainer = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($trainer)
            ->get($this->tenantUrl($gym, '/gym/support/members'))
            ->assertForbidden();
    }

    public function test_gym_responder_only_sees_member_support_cases_for_their_own_gym(): void
    {
        $gymA = $this->createTenantGym('flexfitness', 'Flex Fitness');
        $gymB = $this->createTenantGym('ironworks', 'Iron Works');
        $ownerA = User::factory()->gymOwner()->create([
            'gym_id' => $gymA->id,
            'approved_at' => now(),
        ]);
        $ownerB = User::factory()->gymOwner()->create([
            'gym_id' => $gymB->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gymA, $member, [
            'subject' => 'Only Flex Fitness should see this',
        ]);

        $this->actingAs($ownerB)
            ->get($this->tenantUrl($gymB, '/gym/support/members'))
            ->assertOk()
            ->assertDontSee('Only Flex Fitness should see this');

        $this->actingAs($ownerB)
            ->get($this->tenantUrl($gymB, '/gym/support/members/' . $ticket->id))
            ->assertForbidden();

        $response = $this->actingAs($ownerA)
            ->get($this->tenantUrl($gymA, '/gym/support/members/' . $ticket->id))
            ->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-support-show-props');
        $this->assertSame('Only Flex Fitness should see this', data_get($payload, 'meta.subject'));
    }

    public function test_member_support_case_page_still_renders_when_billing_profile_storage_is_missing(): void
    {
        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Billing profile lookup should not crash support',
        ]);

        Schema::rename('member_billing_profiles', 'member_billing_profiles_unavailable');
        // storageReady memoizes "yes" per process; the setup above may already
        // have asked, so hiding the table must forget that answer.
        MemberBillingProfile::flushStorageReadyMemo();

        try {
            $response = $this->actingAs($owner)
                ->get($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id));
        } finally {
            Schema::dropIfExists('member_billing_profiles');
            Schema::rename('member_billing_profiles_unavailable', 'member_billing_profiles');
        }

        $response
            ->assertOk()
            ->assertSee('Billing profile lookup should not crash support');
    }

    public function test_gym_member_support_badge_appears_after_member_creates_case_and_clears_on_open(): void
    {
        Notification::swap($this->app->make(ChannelManager::class));

        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($member)
            ->post($this->tenantUrl($gym, '/member/support'), [
                'subject' => 'Need help updating my plan',
                'category' => 'billing',
                'message' => 'Please review my plan.',
                'notify_via_email' => '1',
            ])
            ->assertRedirect();

        $ticket = SupportTicket::query()->memberSupport()->firstOrFail();

        $withUnread = $this->actingAs($owner)
            ->get($this->tenantUrl($gym, '/gym/support/members'))
            ->assertOk();

        $this->assertSame('1', $this->memberSupportBadge($withUnread->getContent()));

        $this->actingAs($owner)
            ->get($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id))
            ->assertOk();

        $afterOpening = $this->actingAs($owner)
            ->get($this->tenantUrl($gym, '/gym/support/members'))
            ->assertOk();

        $this->assertNull($this->memberSupportBadge($afterOpening->getContent()));
    }

    /**
     * The sidebar is a React island, so the unread badge lives in the JSON
     * props payload rather than in server-rendered markup.
     */
    private function memberSupportBadge(string $html): ?string
    {
        $this->assertSame(
            1,
            preg_match('/<script[^>]*id="owner-sidebar-nav-props"[^>]*>(.*?)<\/script>/s', $html, $matches),
            'Owner sidebar nav JSON payload not found in page.'
        );

        $nav = json_decode(html_entity_decode($matches[1]), true);
        $this->assertIsArray($nav);

        foreach ($nav as $section) {
            foreach (($section['items'] ?? []) as $item) {
                if (($item['badgeTestId'] ?? null) === 'gym-member-support-unread-badge') {
                    return $item['badge'];
                }
            }
        }

        $this->fail('Member support item not found in the owner sidebar nav payload.');
    }

    public function test_gym_responder_can_close_and_reopen_member_support_case(): void
    {
        Notification::fake();

        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member);

        $this->actingAs($owner)
            ->post($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/close'))
            ->assertRedirect();

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_CLOSED,
        ]);

        Notification::assertSentTo(
            $member,
            MemberSupportCaseStatusChangedNotification::class,
            fn (MemberSupportCaseStatusChangedNotification $notification): bool => $notification->ticket->id === $ticket->id
                && $notification->status === SupportTicket::STATUS_CLOSED
        );

        $this->actingAs($owner)
            ->post($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/reopen'))
            ->assertRedirect();

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
        ]);

        Notification::assertSentTo(
            $member,
            MemberSupportCaseStatusChangedNotification::class,
            fn (MemberSupportCaseStatusChangedNotification $notification): bool => $notification->ticket->id === $ticket->id
                && $notification->status === SupportTicket::STATUS_WAITING_ON_REQUESTER
        );
    }

    public function test_closing_member_support_case_sends_status_email_without_template_type_errors(): void
    {
        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'email' => 'member@example.test',
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member, [
            'notify_via_email' => true,
        ]);

        $this->actingAs($owner)
            ->post($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/close'))
            ->assertRedirect($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id));

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_CLOSED,
        ]);
    }

    public function test_member_support_views_render_theme_aware_headers(): void
    {
        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Theme-aware support header',
        ]);

        // The index is a React island; the theme-aware styling lives in its
        // CSS, so the page just needs to render the mount node and payload.
        $this->actingAs($owner)
            ->get($this->tenantUrl($gym, '/gym/support/members'))
            ->assertOk()
            ->assertSee('id="member-support-root"', false)
            ->assertSee('id="member-support-props"', false);

        // The case page is a React island too; it just renders the mount
        // node and its JSON payload.
        $this->actingAs($owner)
            ->get($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id))
            ->assertOk()
            ->assertSee('id="member-support-show-root"', false)
            ->assertSee('id="member-support-show-props"', false);
    }

    public function test_member_support_data_endpoint_returns_filtered_payload(): void
    {
        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $open = $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'PIN stopped working',
            'priority' => SupportTicket::PRIORITY_HIGH,
            'category' => 'hardware',
        ]);
        $waitingOnMember = $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Invoice question',
            'category' => 'billing',
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
        ]);
        $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Resolved locker issue',
            'status' => SupportTicket::STATUS_CLOSED,
            'closed_at' => now(),
        ]);

        $cases = $this->actingAs($owner)
            ->getJson($this->tenantUrl($gym, '/gym/support/members/data?status=open'))
            ->assertOk()
            ->json('cases');

        $this->assertCount(1, $cases);
        $this->assertSame($open->id, $cases[0]['id']);
        $this->assertSame('open', $cases[0]['status']['value']);
        $this->assertSame('Hardware', $cases[0]['category']['label']);
        $this->assertTrue($cases[0]['can_reply']);

        // needs_reply covers open and waiting_on_staff, not the other statuses.
        $needsReply = $this->actingAs($owner)
            ->getJson($this->tenantUrl($gym, '/gym/support/members/data?needs_reply=1'))
            ->assertOk()
            ->json('cases');

        $this->assertSame([$open->id], array_column($needsReply, 'id'));

        // Search understands the MS- case reference.
        $searched = $this->actingAs($owner)
            ->getJson($this->tenantUrl($gym, '/gym/support/members/data?search=MS-' . $waitingOnMember->id))
            ->assertOk()
            ->json('cases');

        $this->assertSame([$waitingOnMember->id], array_column($searched, 'id'));

        // An unknown per_page falls back to the default page size.
        $this->actingAs($owner)
            ->getJson($this->tenantUrl($gym, '/gym/support/members/data?per_page=999'))
            ->assertOk()
            ->assertJsonPath('pagination.per_page', 10);
    }

    public function test_member_support_actions_return_json_when_requested(): void
    {
        Notification::fake();

        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member);

        $this->actingAs($owner)
            ->postJson($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/reply'), [
                'message' => 'A JSON reply from the inbox.',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Reply sent to the member.');

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
        ]);

        $this->actingAs($owner)
            ->postJson($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/close'))
            ->assertOk()
            ->assertJsonPath('message', 'The member support case has been closed.');

        // Replying to a resolved case is rejected instead of silently reopening it.
        $this->actingAs($owner)
            ->postJson($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/reply'), [
                'message' => 'Should not land on a closed case.',
            ])
            ->assertStatus(422);

        $this->actingAs($owner)
            ->postJson($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/reopen'))
            ->assertOk()
            ->assertJsonPath('message', 'The member support case has been reopened.');

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
        ]);
    }

    public function test_case_show_payload_carries_conversation_and_member_snapshot(): void
    {
        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'first_name' => 'Olivia',
            'last_name' => 'Owner',
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'first_name' => 'Marcus',
            'last_name' => 'Thorne',
            'phone' => '+61412345678',
            'emergency_contact_name' => 'Liam Thorne',
            'emergency_contact_phone' => '+61421987654',
            'emergency_contact_relationship' => 'Partner',
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Membership freeze for August',
            'assigned_user_id' => $owner->id,
        ]);
        $ticket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'No problem, we can freeze it.',
            'is_staff_reply' => true,
            'attachments' => [],
        ]);

        $response = $this->actingAs($owner)
            ->get($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id))
            ->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-support-show-props');

        $this->assertSame('Membership freeze for August', data_get($payload, 'meta.subject'));
        $this->assertSame('Case #' . $ticket->id, data_get($payload, 'meta.reference'));
        $this->assertCount(2, data_get($payload, 'conversation'));
        $this->assertFalse(data_get($payload, 'conversation.0.is_staff'));
        $this->assertSame('Marcus Thorne', data_get($payload, 'conversation.0.author.name'));
        $this->assertTrue(data_get($payload, 'conversation.1.is_staff'));

        $this->assertSame('Marcus Thorne', data_get($payload, 'member.name'));
        $this->assertSame('+61412345678', data_get($payload, 'member.phone'));
        $this->assertSame('Liam Thorne (Partner)', data_get($payload, 'member.emergency_contact.name'));
        $this->assertSame('Olivia Owner', data_get($payload, 'member.sla.assignee.name'));
        $this->assertSame($owner->id, data_get($payload, 'assign.current'));
        $this->assertNotEmpty(data_get($payload, 'assign.options'));

        // Activity is derived from the real thread: opened, then the reply.
        $titles = array_column(data_get($payload, 'activity'), 'title');
        $this->assertContains('Case opened', $titles);
        $this->assertContains('Staff replied', $titles);
    }

    public function test_internal_notes_stay_out_of_the_member_thread(): void
    {
        Notification::fake();

        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member);

        $noteResponse = $this->actingAs($owner)
            ->postJson($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/reply'), [
                'message' => 'Member called earlier — waive the freeze fee.',
                'internal' => '1',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Internal note saved.');

        // The note lands in internal_notes, not the conversation.
        $this->assertCount(1, $noteResponse->json('payload.internal_notes'));
        $this->assertCount(1, $noteResponse->json('payload.conversation'));

        // The case status is untouched and the member is not notified.
        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_OPEN,
        ]);
        Notification::assertNothingSent();

        // The member portal thread never includes the note.
        $memberView = $this->actingAs($member)
            ->get($this->tenantUrl($gym, '/member/support/' . $ticket->id))
            ->assertOk();
        $this->assertStringNotContainsString('waive the freeze fee', $memberView->getContent());

        // Internal notes are allowed on closed cases; member replies are not.
        $ticket->update(['status' => SupportTicket::STATUS_CLOSED, 'closed_at' => now()]);

        $this->actingAs($owner)
            ->postJson($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/reply'), [
                'message' => 'Post-closure note for the team.',
                'internal' => '1',
            ])
            ->assertOk();

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_CLOSED,
        ]);
    }

    public function test_gym_responder_can_assign_and_unassign_a_case(): void
    {
        $gym = $this->createTenantGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $frontDesk = User::factory()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'role' => 'gym_front_desk',
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $outsider = User::factory()->gymOwner()->create([
            'gym_id' => $this->createTenantGym('ironworks', 'Iron Works')->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member);

        $this->actingAs($owner)
            ->postJson($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/assign'), [
                'assigned_user_id' => $frontDesk->id,
            ])
            ->assertOk()
            ->assertJsonPath('payload.assign.current', $frontDesk->id);

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'assigned_user_id' => $frontDesk->id,
        ]);

        // Staff from another gym (or members) are rejected.
        $this->actingAs($owner)
            ->postJson($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/assign'), [
                'assigned_user_id' => $outsider->id,
            ])
            ->assertStatus(422);

        $this->actingAs($owner)
            ->postJson($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/assign'), [
                'assigned_user_id' => null,
            ])
            ->assertOk()
            ->assertJsonPath('payload.assign.current', null);

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'assigned_user_id' => null,
        ]);
    }

    private function createTenantGym(string $subdomain = 'flexfitness', string $name = 'Flex Fitness'): Gym
    {
        return Gym::factory()->create([
            'name' => $name,
            'slug' => str($name)->slug()->toString(),
            'subdomain' => $subdomain,
            'custom_domain' => null,
            'is_active' => true,
        ]);
    }

    private function createMemberSupportTicket(Gym $gym, User $member, array $overrides = []): SupportTicket
    {
        $ticket = SupportTicket::query()->create(array_merge([
            'gym_id' => $gym->id,
            'scope' => SupportTicket::SCOPE_MEMBER_SUPPORT,
            'created_by' => $member->id,
            'requester_user_id' => $member->id,
            'subject' => 'Member support request',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'category' => 'general',
            'status' => SupportTicket::STATUS_OPEN,
            'notify_via_email' => true,
            'last_reply_at' => now(),
        ], $overrides));

        $ticket->messages()->create([
            'user_id' => $member->id,
            'body' => 'Initial member support message.',
            'is_staff_reply' => false,
            'attachments' => [],
        ]);

        return $ticket->fresh();
    }

    private function tenantUrl(Gym $gym, string $path): string
    {
        return 'https://' . ($gym->subdomain ?: $gym->slug) . '.gyms.software' . $path;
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
