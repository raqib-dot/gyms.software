<?php

namespace Tests\Unit;

use App\Models\ReachConversation;
use App\Services\ReachConversationMailboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReachConversationMailboxServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_preferred_reply_subject_uses_the_latest_inbound_subject_instead_of_a_fallback_thread_subject(): void
    {
        $conversation = $this->makeConversation(subject: 'Update from i4i Gym');

        $conversation->messages()->create([
            'direction' => 'outbound',
            'kind' => 'message',
            'subject' => 'Update from i4i Gym',
            'occurred_at' => now()->subMinutes(10),
        ]);

        $conversation->messages()->create([
            'direction' => 'inbound',
            'kind' => 'message',
            'subject' => 'Membership cancellation request',
            'occurred_at' => now()->subMinute(),
        ]);

        $subject = app(ReachConversationMailboxService::class)->preferredReplySubject($conversation);

        $this->assertSame('Re: Membership cancellation request', $subject);
    }

    public function test_finalize_sent_message_keeps_the_latest_inbound_subject_on_the_thread(): void
    {
        $conversation = $this->makeConversation(subject: 'Update from i4i Gym');

        $conversation->messages()->create([
            'direction' => 'inbound',
            'kind' => 'message',
            'subject' => 'Membership cancellation request',
            'occurred_at' => now()->subMinutes(5),
        ]);

        $mailbox = app(ReachConversationMailboxService::class);

        $draft = $mailbox->createDraftOutboundMessage($conversation, [
            'subject' => 'Re: Membership cancellation request',
            'text_body' => 'We can help with that.',
            'html_body' => '<p>We can help with that.</p>',
        ]);

        $mailbox->finalizeSentMessage(
            (string) $conversation->uuid,
            (string) $draft->uuid,
            (string) $conversation->scope,
            $conversation->gym_id,
            [
                'subject' => 'Re: Membership cancellation request',
                'text_body' => 'We can help with that.',
                'html_body' => '<p>We can help with that.</p>',
                'provider_message_id' => '<reply-1@example.test>',
                'message_id_header' => '<reply-1@example.test>',
            ]
        );

        $this->assertSame('Membership cancellation request', $conversation->fresh()->subject);
    }

    public function test_finalize_sent_message_uses_the_sent_subject_when_the_thread_subject_is_blank(): void
    {
        $conversation = $this->makeConversation(subject: null);

        $mailbox = app(ReachConversationMailboxService::class);

        $draft = $mailbox->createDraftOutboundMessage($conversation, [
            'subject' => 'Welcome to the gym',
            'text_body' => 'Hello there.',
            'html_body' => '<p>Hello there.</p>',
        ]);

        $mailbox->finalizeSentMessage(
            (string) $conversation->uuid,
            (string) $draft->uuid,
            (string) $conversation->scope,
            $conversation->gym_id,
            [
                'subject' => 'Welcome to the gym',
                'text_body' => 'Hello there.',
                'html_body' => '<p>Hello there.</p>',
                'provider_message_id' => '<welcome-1@example.test>',
                'message_id_header' => '<welcome-1@example.test>',
            ]
        );

        $this->assertSame('Welcome to the gym', $conversation->fresh()->subject);
    }

    public function test_finalize_sent_message_uses_a_customized_reply_subject_when_the_sender_changes_it(): void
    {
        $conversation = $this->makeConversation(subject: 'Membership cancellation request');

        $conversation->messages()->create([
            'direction' => 'inbound',
            'kind' => 'message',
            'subject' => 'Membership cancellation request',
            'occurred_at' => now()->subMinutes(5),
        ]);

        $mailbox = app(ReachConversationMailboxService::class);

        $draft = $mailbox->createDraftOutboundMessage($conversation, [
            'subject' => 'Re: Membership cancellation request for summer pause',
            'text_body' => 'We can pause this for summer.',
            'html_body' => '<p>We can pause this for summer.</p>',
            'metadata' => [
                'subject_was_customized' => true,
            ],
        ]);

        $mailbox->finalizeSentMessage(
            (string) $conversation->uuid,
            (string) $draft->uuid,
            (string) $conversation->scope,
            $conversation->gym_id,
            [
                'subject' => 'Re: Membership cancellation request for summer pause',
                'text_body' => 'We can pause this for summer.',
                'html_body' => '<p>We can pause this for summer.</p>',
                'provider_message_id' => '<reply-2@example.test>',
                'message_id_header' => '<reply-2@example.test>',
            ]
        );

        $this->assertSame('Re: Membership cancellation request for summer pause', $conversation->fresh()->subject);
    }

    public function test_persist_inbound_payload_stores_clean_preview_for_html_marketing_email(): void
    {
        $mailbox = app(ReachConversationMailboxService::class);

        $conversation = $mailbox->persistInboundPayload([
            'scope' => ReachConversationMailboxService::SCOPE_PLATFORM,
            'recipient_email' => 'admin@gyms.software',
            'from_email' => 'training@example.com',
            'from_name' => 'Training Updates',
            'subject' => 'Training resources',
            'text_body' => '',
            'html_body' => '<html><head><style>#outlook a { padding:0; } body { margin:0; }</style></head><body><p>Advance your AWS expertise with Training &amp; Certification resources.</p></body></html>',
        ]);

        $this->assertNotNull($conversation);
        $this->assertSame(
            'Advance your AWS expertise with Training & Certification resources.',
            $conversation->fresh()->preview
        );
    }

    private function makeConversation(?string $subject): ReachConversation
    {
        return ReachConversation::query()->create([
            'scope' => ReachConversationMailboxService::SCOPE_PLATFORM,
            'inbound_mode' => 'platform',
            'inbound_domain' => 'reply.gyms.software',
            'recipient_email' => 'thread-'.Str::lower(Str::random(8)).'@reply.gyms.software',
            'alias_local_part' => 'thread-'.Str::lower(Str::random(8)),
            'external_email' => 'member@example.com',
            'external_name' => 'Member Example',
            'subject' => $subject,
            'is_open' => true,
        ]);
    }
}
