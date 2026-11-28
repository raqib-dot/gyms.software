<?php

namespace Tests\Feature\MemberPortal;

use App\Models\Gym;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\MemberSupportCaseCreatedNotification;
use App\Notifications\MemberSupportCaseRepliedNotification;
use App\Notifications\MemberSupportCaseStatusChangedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MemberSupportCaseFeatureTest extends TestCase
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

    public function test_guest_tenant_request_to_member_support_redirects_to_member_login(): void
    {
        $gym = $this->createTenantGym();

        $this->get($this->tenantUrl($gym, '/member/support'))
            ->assertRedirect($this->tenantUrl($gym, '/member/login'));
    }

    public function test_member_can_create_and_view_their_own_support_case(): void
    {
        Notification::fake();

        $gym = $this->createTenantGym();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $gymAdmin = User::factory()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'role' => 'gym_admin',
        ]);

        $response = $this->actingAs($member)->post($this->tenantUrl($gym, '/member/support'), [
            'subject' => 'Need help with billing',
            'category' => 'billing',
            'message' => 'My renewal looks wrong.',
            'notify_via_email' => '1',
        ]);

        $ticket = SupportTicket::query()->memberSupport()->firstOrFail();

        $response->assertRedirect($this->tenantUrl($gym, '/member/support/' . $ticket->id));

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'gym_id' => $gym->id,
            'scope' => SupportTicket::SCOPE_MEMBER_SUPPORT,
            'requester_user_id' => $member->id,
            'subject' => 'Need help with billing',
            'status' => SupportTicket::STATUS_OPEN,
            'notify_via_email' => 1,
        ]);

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => $member->id,
            'body' => 'My renewal looks wrong.',
            'is_staff_reply' => 0,
        ]);

        $this->actingAs($member)
            ->get($this->tenantUrl($gym, '/member/support/' . $ticket->id))
            ->assertOk()
            ->assertSee('Need help with billing')
            ->assertSee('My renewal looks wrong.');

        Notification::assertSentTo(
            [$owner, $gymAdmin],
            MemberSupportCaseCreatedNotification::class,
            function (MemberSupportCaseCreatedNotification $notification, array $channels) use ($ticket): bool {
                return in_array('database', $channels, true)
                    && in_array('mail', $channels, true)
                    && $notification->ticket->is($ticket);
            }
        );
    }

    public function test_member_can_create_and_view_case_on_legacy_schema_without_scope_columns(): void
    {
        $this->withLegacySupportTicketSchema(function (): void {
            $gym = $this->createTenantGym();
            $member = User::factory()->member()->create([
                'gym_id' => $gym->id,
                'approved_at' => now(),
            ]);

            $response = $this->actingAs($member)->post($this->tenantUrl($gym, '/member/support'), [
                'subject' => 'Legacy schema support issue',
                'category' => 'general',
                'message' => 'Created on a node without scoped support columns.',
                'notify_via_email' => '1',
            ]);

            $ticket = SupportTicket::query()
                ->forRequester($member)
                ->latest('id')
                ->firstOrFail();

            $response->assertRedirect($this->tenantUrl($gym, '/member/support/' . $ticket->id));

            $this->actingAs($member)
                ->get($this->tenantUrl($gym, '/member/support/' . $ticket->id))
                ->assertOk()
                ->assertSee('Legacy schema support issue')
                ->assertSee('Created on a node without scoped support columns.');
        });
    }

    public function test_member_can_only_view_their_own_cases(): void
    {
        $gym = $this->createTenantGym();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $otherMember = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Locked account',
        ]);

        $this->actingAs($otherMember)
            ->get($this->tenantUrl($gym, '/member/support'))
            ->assertOk()
            ->assertDontSee('Locked account');

        $this->actingAs($otherMember)
            ->get($this->tenantUrl($gym, '/member/support/' . $ticket->id))
            ->assertForbidden();
    }

    public function test_member_can_reply_close_and_reopen_their_own_case(): void
    {
        Notification::fake();

        $gym = $this->createTenantGym();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member, [
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
        ]);

        $this->actingAs($member)
            ->post($this->tenantUrl($gym, '/member/support/' . $ticket->id . '/reply'), [
                'message' => 'I still need help with this.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
        ]);

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => $member->id,
            'body' => 'I still need help with this.',
            'is_staff_reply' => 0,
        ]);

        Notification::assertSentTo(
            $owner,
            MemberSupportCaseRepliedNotification::class,
            fn (MemberSupportCaseRepliedNotification $notification, array $channels): bool => in_array('mail', $channels, true)
                && $notification->ticket->id === $ticket->id
        );

        $this->actingAs($member)
            ->post($this->tenantUrl($gym, '/member/support/' . $ticket->id . '/close'))
            ->assertRedirect();

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_CLOSED,
        ]);

        Notification::assertSentTo(
            $owner,
            MemberSupportCaseStatusChangedNotification::class,
            fn (MemberSupportCaseStatusChangedNotification $notification): bool => $notification->ticket->id === $ticket->id
                && $notification->status === SupportTicket::STATUS_CLOSED
        );

        $this->actingAs($member)
            ->post($this->tenantUrl($gym, '/member/support/' . $ticket->id . '/reopen'))
            ->assertRedirect();

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
        ]);

        Notification::assertSentTo(
            $owner,
            MemberSupportCaseStatusChangedNotification::class,
            fn (MemberSupportCaseStatusChangedNotification $notification): bool => $notification->ticket->id === $ticket->id
                && $notification->status === SupportTicket::STATUS_WAITING_ON_STAFF
        );
    }

    public function test_member_turning_off_email_updates_does_not_stop_gym_staff_being_emailed(): void
    {
        Notification::fake();

        $gym = $this->createTenantGym();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $gymAdmin = User::factory()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'role' => 'gym_admin',
        ]);

        $this->actingAs($member)->post($this->tenantUrl($gym, '/member/support'), [
            'subject' => 'Locker key missing',
            'category' => 'general',
            'message' => 'I cannot find my locker key.',
            'notify_via_email' => '0',
        ])->assertRedirect();

        $ticket = SupportTicket::query()->memberSupport()->firstOrFail();
        $this->assertFalse($ticket->notify_via_email);

        Notification::assertSentTo(
            [$owner, $gymAdmin],
            MemberSupportCaseCreatedNotification::class,
            fn (MemberSupportCaseCreatedNotification $notification, array $channels): bool => in_array('mail', $channels, true)
        );

        $this->actingAs($member)
            ->post($this->tenantUrl($gym, '/member/support/' . $ticket->id . '/reply'), [
                'message' => 'Any news on this?',
            ])
            ->assertRedirect();

        Notification::assertSentTo(
            [$owner, $gymAdmin],
            MemberSupportCaseRepliedNotification::class,
            fn (MemberSupportCaseRepliedNotification $notification, array $channels): bool => in_array('mail', $channels, true)
        );

        $this->actingAs($member)
            ->post($this->tenantUrl($gym, '/member/support/' . $ticket->id . '/close'))
            ->assertRedirect();

        Notification::assertSentTo(
            [$owner, $gymAdmin],
            MemberSupportCaseStatusChangedNotification::class,
            fn (MemberSupportCaseStatusChangedNotification $notification, array $channels): bool => in_array('mail', $channels, true)
        );

        // The member's own choice still holds: no email to them about this case.
        $ticket->refresh();
        $reply = $ticket->messages()->latest('id')->firstOrFail();

        $this->assertSame(['database'], (new MemberSupportCaseCreatedNotification($ticket, $reply))->via($member));
        $this->assertSame(['database'], (new MemberSupportCaseRepliedNotification($ticket, $reply))->via($member));
        $this->assertSame(
            ['database'],
            (new MemberSupportCaseStatusChangedNotification($ticket, SupportTicket::STATUS_CLOSED, true))->via($member)
        );
    }

    public function test_member_support_nav_shows_unread_badge_after_gym_reply_and_marks_it_read_on_open(): void
    {
        Notification::swap($this->app->make(ChannelManager::class));

        $gym = $this->createTenantGym();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createMemberSupportTicket($gym, $member);

        $this->actingAs($owner)
            ->post($this->tenantUrl($gym, '/gym/support/members/' . $ticket->id . '/reply'), [
                'message' => 'We have checked your membership record.',
            ])
            ->assertRedirect();

        $indexBefore = $this->actingAs($member)->get($this->tenantUrl($gym, '/member/support'));
        $indexBefore->assertOk();
        $payloadBefore = $this->decodeJsonIslandProps($indexBefore->getContent(), 'member-portal-support-props');
        $this->assertSame(1, $this->supportNavBadge($payloadBefore));
        $this->assertTrue($payloadBefore['cases'][0]['unread']);

        $this->actingAs($member)
            ->get($this->tenantUrl($gym, '/member/support/' . $ticket->id))
            ->assertOk()
            ->assertSee('We have checked your membership record.');

        $indexAfter = $this->actingAs($member)->get($this->tenantUrl($gym, '/member/support'));
        $indexAfter->assertOk();
        $payloadAfter = $this->decodeJsonIslandProps($indexAfter->getContent(), 'member-portal-support-props');
        $this->assertSame(0, $this->supportNavBadge($payloadAfter));
        $this->assertFalse($payloadAfter['cases'][0]['unread']);
    }

    public function test_member_support_create_page_payload_has_form_config_and_shell(): void
    {
        $gym = $this->createTenantGym();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($member)->get($this->tenantUrl($gym, '/member/support/create'));

        $response->assertOk();
        $response->assertSee('id="member-portal-support-root"', false);
        $response->assertSee('id="member-portal-support-props"', false);

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-portal-support-props');

        $this->assertSame('create', $payload['view']);
        $this->assertSame('support', $payload['nav']['active']);
        $this->assertSame(180, $payload['form']['subject_max']);
        $this->assertSame(
            SupportTicket::CATEGORIES,
            array_column($payload['form']['categories'], 'value'),
        );
        $this->assertSame(
            [SupportTicket::PRIORITY_LOW, SupportTicket::PRIORITY_NORMAL, SupportTicket::PRIORITY_HIGH],
            array_column($payload['form']['priorities'], 'value'),
        );
        $this->assertSame('/member/support', $payload['actions']['store']);
        $this->assertNotEmpty($payload['routes']['logout']);
        $this->assertNotEmpty($payload['topics']);
        $this->assertSame('Flex Fitness', $payload['account']['gym_name']);
    }

    public function test_support_pages_say_open_24_hours_when_the_gym_is_set_to_open_around_the_clock(): void
    {
        $gym = $this->createTenantGym();

        // The per-day rows stay stored while "Open 24 hours" is on.
        $hours = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $hours[$day] = ['open' => '06:00', 'close' => '22:00', 'closed' => $day === 'sunday'];
        }
        $gym->forceFill([
            'phone' => '0113 496 0000',
            'opening_hours' => $hours,
            'settings' => array_replace_recursive((array) $gym->settings, ['general' => ['open_24_hours' => true]]),
        ])->save();

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $index = $this->decodeJsonIslandProps(
            $this->actingAs($member)->get($this->tenantUrl($gym, '/member/support'))->assertOk()->getContent(),
            'member-portal-support-props',
        );
        $this->assertSame('Open 24 hours', $index['reception']['hours_label']);

        $create = $this->decodeJsonIslandProps(
            $this->actingAs($member)->get($this->tenantUrl($gym, '/member/support/create'))->assertOk()->getContent(),
            'member-portal-support-props',
        );
        $this->assertSame('Open 24 hours', $create['strip']['hours_label']);
    }

    public function test_support_data_endpoint_filters_by_status_category_and_search(): void
    {
        $gym = $this->createTenantGym();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $billing = $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Refund for double charge',
            'category' => 'billing',
        ]);
        $this->createMemberSupportTicket($gym, $member, [
            'subject' => 'Broken treadmill',
            'category' => 'hardware',
            'status' => SupportTicket::STATUS_CLOSED,
            'closed_at' => now(),
        ]);

        $byCategory = $this->actingAs($member)->getJson($this->tenantUrl($gym, '/member/support/data?category=billing'));
        $byCategory->assertOk();
        $this->assertCount(1, $byCategory->json('cases'));
        $this->assertSame('Refund for double charge', $byCategory->json('cases.0.subject'));

        $byStatus = $this->actingAs($member)->getJson($this->tenantUrl($gym, '/member/support/data?status=closed'));
        $byStatus->assertOk();
        $this->assertCount(1, $byStatus->json('cases'));
        $this->assertSame('Broken treadmill', $byStatus->json('cases.0.subject'));

        $bySearchId = $this->actingAs($member)->getJson($this->tenantUrl($gym, '/member/support/data?search=MS-' . $billing->id));
        $bySearchId->assertOk();
        $this->assertCount(1, $bySearchId->json('cases'));
        $this->assertSame($billing->id, $bySearchId->json('cases.0.id'));

        $stats = collect($byStatus->json('stats'))->keyBy('key');
        $this->assertSame(1, $stats['open_cases']['value']);
        $this->assertSame(1, $stats['resolved_month']['value']);
    }

    public function test_create_page_preselects_a_valid_category_from_the_query_string(): void
    {
        $gym = $this->createTenantGym();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($member)->get($this->tenantUrl($gym, '/member/support/create?category=billing'));
        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-portal-support-props');
        $this->assertSame('billing', $payload['form']['default_category']);

        $invalid = $this->actingAs($member)->get($this->tenantUrl($gym, '/member/support/create?category=bogus'));
        $invalidPayload = $this->decodeJsonIslandProps($invalid->getContent(), 'member-portal-support-props');
        $this->assertSame('general', $invalidPayload['form']['default_category']);
    }

    public function test_member_can_store_case_with_priority_and_json_reply_returns_fresh_payload(): void
    {
        Notification::fake();

        $gym = $this->createTenantGym();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $store = $this->actingAs($member)->postJson($this->tenantUrl($gym, '/member/support'), [
            'subject' => 'Door will not open',
            'category' => 'account',
            'priority' => SupportTicket::PRIORITY_HIGH,
            'message' => 'My card is rejected at the front door.',
            'notify_via_email' => true,
        ]);

        $store->assertOk();
        $ticket = SupportTicket::query()->memberSupport()->firstOrFail();
        $this->assertSame(SupportTicket::PRIORITY_HIGH, $ticket->priority);
        $this->assertSame('/member/support/' . $ticket->id, $store->json('redirect'));

        $reply = $this->actingAs($member)->postJson(
            $this->tenantUrl($gym, '/member/support/' . $ticket->id . '/reply'),
            ['message' => 'Adding more detail here.'],
        );

        $reply->assertOk();
        $this->assertNotEmpty($reply->json('message'));
        $conversation = $reply->json('payload.conversation');
        $this->assertCount(2, $conversation);
        $this->assertSame('Adding more detail here.', $conversation[1]['body']);
        $this->assertSame(
            SupportTicket::STATUS_WAITING_ON_STAFF,
            $reply->json('payload.case.status.key'),
        );
    }

    private function createTenantGym(): Gym
    {
        return Gym::factory()->create([
            'name' => 'Flex Fitness',
            'slug' => 'flex-fitness',
            'subdomain' => 'flexfitness',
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
            'subject' => 'Need support',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'category' => 'billing',
            'status' => SupportTicket::STATUS_OPEN,
            'notify_via_email' => true,
            'last_reply_at' => now(),
        ], $overrides));

        $ticket->messages()->create([
            'user_id' => $member->id,
            'body' => 'Initial member message.',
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
     * @return array<string, mixed>
     */
    private function decodeJsonIslandProps(string $html, string $scriptId): array
    {
        $pattern = '/<script[^>]*\bid="' . preg_quote($scriptId, '/') . '"[^>]*>(.*?)<\/script>/s';
        preg_match($pattern, $html, $matches);

        $this->assertNotEmpty($matches[1] ?? '', 'JSON island ' . $scriptId . ' not found in the response.');

        return json_decode(trim($matches[1]), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function supportNavBadge(array $payload): int
    {
        foreach ($payload['nav']['items'] as $item) {
            if ($item['key'] === 'support') {
                return (int) $item['badge'];
            }
        }

        $this->fail('The support nav item is missing from the shell payload.');
    }

    private function withLegacySupportTicketSchema(callable $callback): void
    {
        $reflection = new \ReflectionClass(SupportTicket::class);
        $property = $reflection->getProperty('columnPresence');
        $property->setAccessible(true);
        $original = $property->getValue();

        $property->setValue(null, [
            'scope' => false,
            'requester_user_id' => false,
            'assigned_user_id' => false,
        ]);

        try {
            $callback();
        } finally {
            $property->setValue(null, $original);
            SupportTicket::flushColumnPresenceCache();
        }
    }
}
