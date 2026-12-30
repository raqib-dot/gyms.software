<?php

namespace Tests\Feature;

use App\Models\ConversationFolder;
use App\Models\Gym;
use App\Models\ReachConversation;
use App\Models\ReachConversationAttachment;
use App\Models\ReachConversationMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminConversationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_conversations_api_returns_paginated_live_data_and_folder_counts(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create(['name' => 'Software Admin']);
        $gym = Gym::factory()->subscribed()->create(['name' => 'Premium Fitness']);

        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'customer_id' => $gym->id,
            'recipient_email' => 'wajidszx@clickshow.co.uk',
            'external_email' => 'hello@premiumfitness.one',
            'external_name' => 'Premium Fitness',
            'subject' => 'Your Premium Fitness kiosk PIN',
            'preview' => 'Your kiosk PIN is ready to use...',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'category' => 'Kiosk Access',
            'assigned_to' => $admin->id,
            'is_read' => false,
            'is_starred' => false,
            'last_message_at' => now()->subMinutes(5),
        ]);

        $conversation->messages()->create([
            'direction' => 'inbound',
            'kind' => 'message',
            'from_name' => 'Premium Fitness',
            'from_email' => 'hello@premiumfitness.one',
            'to_addresses' => [['email' => 'wajidszx@clickshow.co.uk', 'name' => null]],
            'subject' => 'Your Premium Fitness kiosk PIN',
            'text_body' => 'Your kiosk PIN is ready to use.',
            'occurred_at' => now()->subMinutes(5),
        ]);

        ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'wajidszx@clickshow.co.uk',
            'external_email' => 'sent@example.com',
            'subject' => 'Sent thread',
            'folder' => 'sent',
            'status' => 'closed',
            'priority' => 'low',
            'is_read' => true,
            'last_message_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($admin)->getJson('/api/admin/conversations?folder=inbox&per_page=25');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $conversation->id)
            ->assertJsonPath('data.0.conversation_id', 'CONV-'.$conversation->created_at->year.'-'.$conversation->id)
            ->assertJsonPath('data.0.customer_name', 'Premium Fitness')
            ->assertJsonPath('data.0.assigned_to.name', 'Software Admin')
            ->assertJsonPath('data.0.is_read', false)
            ->assertJsonPath('data.0.has_attachments', false)
            ->assertJsonPath('meta.total', 1);

        $folders = $this->actingAs($admin)->getJson('/api/admin/conversation-folders');

        $folders->assertOk()
            ->assertJsonPath('meta.folder_counts.inbox', 1)
            ->assertJsonPath('meta.folder_counts.sent', 1);
    }

    public function test_every_sort_pages_through_each_conversation_exactly_once(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create();
        $sentAt = now()->subHour();

        $ids = collect(range(1, 30))->map(fn (int $number) => ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'reply@gym.software',
            'external_email' => "sender{$number}@example.com",
            'subject' => "Email {$number}",
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'is_read' => false,
            'last_message_at' => $sentAt,
        ])->id);

        foreach (['newest' => true, 'oldest' => false, 'priority' => true, 'unread' => true] as $sort => $newestFirst) {
            $url = "/api/admin/conversations?folder=inbox&per_page=25&sort={$sort}&page=";
            $first = $this->actingAs($admin)->getJson($url.'1')->assertOk()->assertJsonPath('meta.last_page', 2);
            $second = $this->actingAs($admin)->getJson($url.'2')->assertOk()->assertJsonCount(5, 'data');

            $this->assertSame(
                ($newestFirst ? $ids->sortDesc() : $ids->sort())->values()->all(),
                [...$first->json('data.*.id'), ...$second->json('data.*.id')],
                "The {$sort} sort repeated or skipped a conversation.",
            );
        }
    }

    public function test_conversation_metrics_endpoint_returns_live_platform_metrics(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create();

        ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'reply@gym.software',
            'external_email' => 'open@example.com',
            'subject' => 'Open inbox',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'is_read' => false,
            'sla_due_at' => now()->addHours(2),
            'last_message_at' => now()->subMinutes(15),
        ]);
        ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'reply@gym.software',
            'external_email' => 'resolved@example.com',
            'subject' => 'Resolved today',
            'folder' => 'archive',
            'status' => 'closed',
            'priority' => 'low',
            'is_read' => true,
            'first_response_at' => now()->subMinutes(18),
            'last_message_at' => now()->subMinutes(8),
            'updated_at' => now(),
        ]);
        ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'reply@gym.software',
            'external_email' => 'sent@example.com',
            'subject' => 'Sent item',
            'folder' => 'sent',
            'status' => 'pending',
            'priority' => 'medium',
            'is_read' => true,
            'last_message_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($admin)->getJson('/api/admin/conversations/metrics')
            ->assertOk()
            ->assertJsonPath('data.inbox_unread', 1)
            ->assertJsonPath('data.open_conversations', 1)
            ->assertJsonPath('data.resolved_today', 1)
            ->assertJsonPath('data.folder_counts.inbox', 1)
            ->assertJsonPath('data.folder_counts.sent', 1)
            ->assertJsonPath('data.folder_counts.archive', 1)
            ->assertJsonStructure([
                'data' => [
                    'inbox_unread',
                    'sla_compliance',
                    'sla_change',
                    'avg_first_response_minutes',
                    'avg_first_response_change_minutes',
                    'open_conversations',
                    'resolved_today',
                    'resolved_today_change',
                    'folder_counts',
                ],
            ]);
    }

    public function test_conversation_detail_returns_messages_attachments_events_and_customer_snapshot(): void
    {
        config()->set('cluster.node_role', 'admin');
        Storage::fake('local');

        $admin = User::factory()->softwareAdmin()->create(['name' => 'Software Admin']);
        $gym = Gym::factory()->subscribed()->create([
            'name' => 'Premium Fitness',
            'subscription_status' => 'active',
        ]);

        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'customer_id' => $gym->id,
            'recipient_email' => 'wajidszx@clickshow.co.uk',
            'external_email' => 'hello@premiumfitness.one',
            'external_name' => 'Premium Fitness',
            'subject' => 'Your Premium Fitness kiosk PIN',
            'preview' => 'Your kiosk PIN is ready to use...',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'category' => 'Kiosk Access',
            'assigned_to' => $admin->id,
            'sla_due_at' => now()->addHours(8),
            'last_message_at' => now()->subMinutes(5),
        ]);

        $message = $conversation->messages()->create([
            'direction' => 'inbound',
            'kind' => 'message',
            'from_name' => 'Premium Fitness',
            'from_email' => 'hello@premiumfitness.one',
            'to_addresses' => [['email' => 'wajidszx@clickshow.co.uk', 'name' => null]],
            'subject' => 'Your Premium Fitness kiosk PIN',
            'text_body' => 'Hi Team...',
            'html_body' => '<p>Hi Team...</p>',
            'occurred_at' => now()->subMinutes(5),
        ]);

        $attachment = $message->attachments()->create([
            'disk' => 'local',
            'path' => 'reach/conversations/kiosk-guide.pdf',
            'filename' => 'Kiosk_Quick_Start_Guide.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1258291,
            'is_inline' => false,
        ]);

        $conversation->messages()->create([
            'direction' => 'internal',
            'kind' => 'event',
            'event_type' => 'email_opened',
            'from_email' => $admin->email,
            'subject' => 'Email opened',
            'text_body' => 'May 24, 07:11',
            'metadata' => ['label' => 'Email opened', 'description' => 'May 24, 07:11'],
            'occurred_at' => now()->subMinutes(3),
        ]);

        $response = $this->actingAs($admin)->getJson('/api/admin/conversations/'.$conversation->id);

        $response->assertOk()
            ->assertJsonPath('data.id', $conversation->id)
            ->assertJsonPath('data.customer.name', 'Premium Fitness')
            ->assertJsonPath('data.assigned_to.initials', 'SA')
            ->assertJsonPath('data.messages.0.body_html', '<p>Hi Team...</p>')
            ->assertJsonPath('data.messages.0.attachments.0.id', $attachment->id)
            ->assertJsonPath('data.messages.0.attachments.0.file_name', 'Kiosk_Quick_Start_Guide.pdf')
            ->assertJsonPath('data.messages.0.attachments.0.download_url', '/api/admin/conversations/attachments/'.$attachment->id.'/download')
            ->assertJsonPath('data.events.0.type', 'email_received')
            ->assertJsonPath('data.events.1.type', 'email_opened');
    }

    public function test_reply_endpoint_stores_outbound_message_and_updates_the_conversation(): void
    {
        config()->set('cluster.node_role', 'admin');
        Mail::fake();

        $admin = User::factory()->softwareAdmin()->create(['name' => 'Software Admin']);
        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'reply@gym.software',
            'external_email' => 'hello@premiumfitness.one',
            'external_name' => 'Premium Fitness',
            'subject' => 'Need help',
            'preview' => 'Can you help?',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'is_read' => false,
            'last_message_at' => now()->subMinutes(10),
        ]);

        $response = $this->actingAs($admin)->postJson('/api/admin/conversations/'.$conversation->id.'/reply', [
            'body' => 'Thanks, we have checked this for you.',
            'body_html' => '<p>Thanks, we have checked this for you.</p>',
            'internal_note' => false,
            'attachments' => [],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.messages.0.direction', 'outbound')
            ->assertJsonPath('data.messages.0.body_text', 'Thanks, we have checked this for you.');

        $this->assertDatabaseHas('reach_conversation_messages', [
            'reach_conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'text_body' => 'Thanks, we have checked this for you.',
        ]);
        $this->assertDatabaseHas('reach_conversation_messages', [
            'reach_conversation_id' => $conversation->id,
            'kind' => 'event',
            'event_type' => 'email_sent',
        ]);
    }

    public function test_reply_email_quotes_the_previous_message_but_stored_body_stays_clean(): void
    {
        config()->set('cluster.node_role', 'admin');
        Mail::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'reply@gym.software',
            'external_email' => 'hello@premiumfitness.one',
            'external_name' => 'Premium Fitness',
            'subject' => 'Need help',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'is_read' => false,
            'last_message_at' => now()->subMinutes(10),
        ]);
        $conversation->messages()->create([
            'direction' => 'inbound',
            'kind' => 'message',
            'from_name' => 'Premium Fitness',
            'from_email' => 'hello@premiumfitness.one',
            'to_addresses' => [['email' => 'reply@gym.software', 'name' => null]],
            'subject' => 'Need help',
            'text_body' => "Can you help with our kiosk?\nIt stopped working.",
            'occurred_at' => now()->subMinutes(10),
        ]);

        $this->actingAs($admin)->postJson('/api/admin/conversations/'.$conversation->id.'/reply', [
            'body' => 'Sure, here is how to fix it.',
            'internal_note' => false,
        ])->assertOk();

        Mail::assertSent(\App\Mail\ReachConversationReplyMail::class, function ($mail): bool {
            return str_contains((string) $mail->textContent, 'Sure, here is how to fix it.')
                && str_contains((string) $mail->textContent, 'Premium Fitness <hello@premiumfitness.one> wrote:')
                && str_contains((string) $mail->textContent, '> Can you help with our kiosk?')
                && str_contains((string) $mail->textContent, '> It stopped working.')
                && str_contains($mail->htmlContent, '<blockquote');
        });

        $stored = ReachConversationMessage::query()
            ->withoutGlobalScope('gym')
            ->where('reach_conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->firstOrFail();
        $this->assertSame('Sure, here is how to fix it.', $stored->text_body);
        $this->assertStringNotContainsString('wrote:', (string) $stored->html_body);
    }

    public function test_reply_uses_a_conversation_alias_reply_to_instead_of_the_plain_address(): void
    {
        config()->set('cluster.node_role', 'admin');
        Mail::fake();
        \App\Models\Setting::set('mail.mailcow.inbound.platform_domain', 'gym.software');

        $admin = User::factory()->softwareAdmin()->create();
        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'support@gym.software',
            'external_email' => 'member@example.com',
            'subject' => 'Question',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'is_read' => false,
            'last_message_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($admin)->postJson('/api/admin/conversations/'.$conversation->id.'/reply', [
            'body' => 'Happy to help.',
            'internal_note' => false,
        ])->assertOk();

        $conversation->refresh();
        $this->assertStringStartsWith('c-', (string) $conversation->alias_local_part);
        $this->assertSame('gym.software', $conversation->inbound_domain);

        $alias = $conversation->alias_local_part.'@gym.software';
        Mail::assertSent(\App\Mail\ReachConversationReplyMail::class, function ($mail) use ($alias): bool {
            return $mail->hasReplyTo($alias);
        });
    }

    public function test_folder_move_delete_and_restore_endpoints_update_live_counts(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create();
        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'hello@gym.software',
            'external_email' => 'customer@example.com',
            'subject' => 'Billing question',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'last_message_at' => now(),
        ]);

        $folder = ConversationFolder::query()->create([
            'name' => 'Onboarding',
            'slug' => 'onboarding',
            'type' => 'customer',
            'color' => 'blue',
            'description' => 'Gym onboarding pipeline',
            'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)->postJson('/api/admin/conversations/'.$conversation->id.'/move', [
            'folder' => 'custom:'.$folder->id,
        ])->assertOk()
            ->assertJsonPath('data.folder', 'custom:'.$folder->id);

        $this->actingAs($admin)->getJson('/api/admin/conversation-folders')
            ->assertOk()
            ->assertJsonPath('data.0.count', 1);

        $this->actingAs($admin)->deleteJson('/api/admin/conversations/'.$conversation->id)
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->actingAs($admin)->getJson('/api/admin/conversation-folders')
            ->assertOk()
            ->assertJsonPath('meta.folder_counts.inbox', 0);

        $this->actingAs($admin)->postJson('/api/admin/conversations/'.$conversation->id.'/restore')
            ->assertOk()
            ->assertJsonPath('data.id', $conversation->id);
    }

    public function test_deleted_folder_lists_soft_deleted_conversations_with_live_counts_and_detail(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create(['name' => 'Software Admin']);

        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'hello@gym.software',
            'external_email' => 'customer@example.com',
            'external_name' => 'Deleted Customer',
            'subject' => 'Deleted thread',
            'preview' => 'Please restore this later.',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'last_message_at' => now(),
        ]);
        $conversation->messages()->create([
            'direction' => 'inbound',
            'kind' => 'message',
            'from_name' => 'Deleted Customer',
            'from_email' => 'customer@example.com',
            'to_addresses' => [['email' => 'hello@gym.software', 'name' => null]],
            'subject' => 'Deleted thread',
            'text_body' => 'This deleted thread should still be readable.',
            'occurred_at' => now(),
        ]);

        $this->actingAs($admin)->deleteJson('/api/admin/conversations/'.$conversation->id)
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertSoftDeleted('reach_conversations', ['id' => $conversation->id]);
        $this->assertDatabaseHas('reach_conversations', [
            'id' => $conversation->id,
            'deleted_from_folder' => 'inbox',
        ]);

        $this->actingAs($admin)->getJson('/api/admin/conversation-folders')
            ->assertOk()
            ->assertJsonPath('meta.folder_counts.inbox', 0)
            ->assertJsonPath('meta.folder_counts.deleted', 1);

        $this->actingAs($admin)->getJson('/api/admin/conversations?folder=deleted')
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversation->id)
            ->assertJsonPath('data.0.folder', 'deleted')
            ->assertJsonPath('data.0.deleted_from_folder', 'inbox')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonStructure(['data' => [['deleted_at']]]);

        $this->actingAs($admin)->getJson('/api/admin/conversations/'.$conversation->id)
            ->assertOk()
            ->assertJsonPath('data.id', $conversation->id)
            ->assertJsonPath('data.folder', 'deleted')
            ->assertJsonPath('data.deleted_from_folder', 'inbox')
            ->assertJsonPath('data.messages.0.body_text', 'This deleted thread should still be readable.');
    }

    public function test_restore_and_force_delete_deleted_conversations_update_counts(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create();

        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'hello@gym.software',
            'external_email' => 'customer@example.com',
            'subject' => 'Archived before delete',
            'folder' => 'archive',
            'status' => 'open',
            'priority' => 'medium',
            'last_message_at' => now(),
        ]);

        $this->actingAs($admin)->deleteJson('/api/admin/conversations/'.$conversation->id)
            ->assertOk();

        $this->actingAs($admin)->postJson('/api/admin/conversations/'.$conversation->id.'/restore')
            ->assertOk()
            ->assertJsonPath('data.folder', 'archive')
            ->assertJsonPath('data.deleted_from_folder', null);

        $this->assertDatabaseHas('reach_conversations', [
            'id' => $conversation->id,
            'folder' => 'archive',
            'deleted_from_folder' => null,
            'deleted_at' => null,
        ]);

        $this->actingAs($admin)->getJson('/api/admin/conversation-folders')
            ->assertOk()
            ->assertJsonPath('meta.folder_counts.archive', 1)
            ->assertJsonPath('meta.folder_counts.deleted', 0);

        $this->actingAs($admin)->deleteJson('/api/admin/conversations/'.$conversation->id.'/force')
            ->assertStatus(422);

        $this->actingAs($admin)->deleteJson('/api/admin/conversations/'.$conversation->id)
            ->assertOk();

        $this->actingAs($admin)->deleteJson('/api/admin/conversations/'.$conversation->id.'/force')
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertDatabaseMissing('reach_conversations', ['id' => $conversation->id]);
    }

    public function test_restore_endpoint_moves_junk_conversations_back_to_inbox(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create();
        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'hello@gym.software',
            'external_email' => 'sender@example.com',
            'subject' => 'Spam question',
            'folder' => 'junk',
            'category' => 'Spam',
            'status' => 'open',
            'priority' => 'medium',
            'is_read' => false,
            'last_message_at' => now(),
        ]);

        $this->actingAs($admin)->postJson('/api/admin/conversations/'.$conversation->id.'/restore')
            ->assertOk()
            ->assertJsonPath('data.folder', 'inbox')
            ->assertJsonPath('data.is_read', true);

        $this->assertDatabaseHas('reach_conversations', [
            'id' => $conversation->id,
            'folder' => 'inbox',
            'unread_count' => 0,
        ]);
    }

    public function test_block_sender_endpoint_returns_clear_todo_when_no_store_exists(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create();
        $conversation = ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'hello@gym.software',
            'external_email' => 'sender@example.com',
            'subject' => 'Spam question',
            'folder' => 'junk',
            'status' => 'open',
            'priority' => 'medium',
            'last_message_at' => now(),
        ]);

        $this->actingAs($admin)->postJson('/api/admin/conversations/'.$conversation->id.'/block-sender')
            ->assertStatus(501)
            ->assertJsonPath('message', 'Block sender is not configured yet. Add a blocked senders store before enabling this action.');
    }

    public function test_send_endpoint_stores_sent_conversation_and_outbound_message(): void
    {
        config()->set('cluster.node_role', 'admin');
        Mail::fake();

        $admin = User::factory()->softwareAdmin()->create();

        $response = $this->actingAs($admin)->postJson('/api/admin/conversations/send', [
            'to' => ['hello@premiumfitness.one'],
            'cc' => [],
            'bcc' => [],
            'subject' => 'Welcome to Gym Software',
            'body' => 'Plain text body',
            'body_html' => '<p>Plain text body</p>',
            'folder_id' => null,
            'customer_id' => null,
            'template_id' => null,
            'track_opens' => true,
            'track_clicks' => true,
            'schedule_at' => null,
            'attachments' => [],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.folder', 'sent')
            ->assertJsonPath('data.subject', 'Welcome to Gym Software')
            ->assertJsonPath('data.messages.0.direction', 'outbound');

        $this->assertDatabaseHas('reach_conversations', [
            'scope' => 'platform',
            'folder' => 'sent',
            'subject' => 'Welcome to Gym Software',
            'external_email' => 'hello@premiumfitness.one',
        ]);
        $this->assertDatabaseHas('reach_conversation_messages', [
            'direction' => 'outbound',
            'text_body' => 'Plain text body',
        ]);
    }

    public function test_draft_endpoint_stores_draft_conversation_without_sending_mail(): void
    {
        config()->set('cluster.node_role', 'admin');
        Mail::fake();

        $admin = User::factory()->softwareAdmin()->create();

        $response = $this->actingAs($admin)->postJson('/api/admin/conversations/drafts', [
            'to' => ['hello@premiumfitness.one'],
            'subject' => 'Draft welcome',
            'body' => 'This is still a draft.',
            'body_html' => '<p>This is still a draft.</p>',
            'attachments' => [],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.folder', 'drafts')
            ->assertJsonPath('data.subject', 'Draft welcome')
            ->assertJsonPath('data.messages.0.direction', 'outbound');

        Mail::assertNothingSent();
        $this->assertDatabaseHas('reach_conversations', [
            'scope' => 'platform',
            'folder' => 'drafts',
            'subject' => 'Draft welcome',
            'external_email' => 'hello@premiumfitness.one',
        ]);
        $this->actingAs($admin)->getJson('/api/admin/conversation-folders')
            ->assertOk()
            ->assertJsonPath('meta.folder_counts.drafts', 1);
    }

}
