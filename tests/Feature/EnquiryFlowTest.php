<?php

namespace Tests\Feature;

use App\Mail\EnquiryAcknowledgementMail;
use App\Mail\EnquiryReplyMail;
use App\Models\Enquiry;
use App\Models\EnquiryMessage;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\EnquiryInboundMailRouter;
use App\Services\ReachIncomingEmailParser;
use App\Services\ReachInboundEmailIngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EnquiryFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_node_uuid', 'contact-admin-node');

        // The public contact page only exists on the master host, which
        // TenantHostContext resolves from the admin node row.
        ServerNode::query()->create([
            'uuid' => 'contact-admin-node',
            'name' => 'Admin Node',
            'url' => 'http://127.0.0.1:8000',
            'region' => 'local',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Mail::fake();
    }

    // -------------------------------------------------------- public form ---

    public function test_contact_page_renders_the_react_island_and_its_props(): void
    {
        $this->get(route('contact.localized', ['locale' => 'en']))
            ->assertOk()
            ->assertSee('id="contact-page-root"', false)
            ->assertSee('id="contact-page-props"', false)
            ->assertSee('data-contact-page-entry="resources/js/contact-page/index.jsx"', false)
            // The noscript fallback keeps the page readable without JavaScript.
            ->assertSee('We’re here', false)
            // The FAQ section is gone from the design, so its structured data
            // must not linger and misdescribe the page to search engines.
            ->assertDontSee('FAQPage', false);
    }

    public function test_a_submission_becomes_an_enquiry_with_its_opening_message(): void
    {
        $this->get(route('contact.localized', ['locale' => 'en']))->assertOk();

        $response = $this->postJson(route('contact.submit.localized', ['locale' => 'en']), [
            'submission_token' => session('contact_submit_token'),
            'first_name' => 'Dana',
            'last_name' => 'Reeves',
            'email' => 'DANA@northgate.test',
            'topic' => Enquiry::TOPIC_PRODUCT_SUPPORT,
            'message' => 'We want two turnstiles and a kiosk on the front desk.',
        ]);

        $response->assertOk();

        $enquiry = Enquiry::query()->firstOrFail();

        // Auto-increment ids carry across tests in a run, so compare against
        // the row rather than a hard-coded number.
        $response->assertJsonPath('reference', $enquiry->reference());

        $this->assertSame('Dana Reeves', $enquiry->full_name, 'The two name fields are stored as one column.');
        $this->assertSame('dana@northgate.test', $enquiry->email, 'The email should be stored lower case.');
        $this->assertSame(Enquiry::TOPIC_PRODUCT_SUPPORT, $enquiry->topic);
        $this->assertSame(Enquiry::STATUS_NEW, $enquiry->status);
        $this->assertSame('Product support', $enquiry->subject);
        $this->assertNotNull($enquiry->awaiting_reply_at, 'A new submission is waiting on us.');
        $this->assertNotEmpty($enquiry->uuid);

        $this->assertSame(1, $enquiry->messages()->count());
        $this->assertSame(
            'We want two turnstiles and a kiosk on the front desk.',
            $enquiry->messages()->first()->body,
        );

        Mail::assertSent(EnquiryAcknowledgementMail::class, 1);
    }

    public function test_a_submission_without_a_message_still_records_the_enquiry(): void
    {
        $this->get(route('contact.localized', ['locale' => 'en']))->assertOk();

        $this->postJson(route('contact.submit.localized', ['locale' => 'en']), [
            'submission_token' => session('contact_submit_token'),
            'first_name' => 'Sam',
            'last_name' => 'Ortiz',
            'email' => 'sam@bell.test',
            'topic' => Enquiry::TOPIC_PARTNERSHIPS,
        ])->assertOk();

        $enquiry = Enquiry::query()->firstOrFail();

        $this->assertSame(0, $enquiry->messages()->count());
        $this->assertSame('Partnerships', $enquiry->subject);
    }

    public function test_the_form_rejects_an_unknown_topic(): void
    {
        $this->get(route('contact.localized', ['locale' => 'en']))->assertOk();

        $this->postJson(route('contact.submit.localized', ['locale' => 'en']), [
            'submission_token' => session('contact_submit_token'),
            'first_name' => 'No',
            'last_name' => 'Topic',
            'email' => 'no-topic@example.test',
            'topic' => 'not-a-real-topic',
            'message' => 'Hello there.',
        ])->assertStatus(422)->assertJsonValidationErrors('topic');

        $this->assertSame(0, Enquiry::query()->count());
    }

    public function test_turnstile_is_absent_until_it_is_configured(): void
    {
        // No keys set, so the form must not reference the widget at all.
        $this->get(route('contact.localized', ['locale' => 'en']))
            ->assertOk()
            ->assertDontSee('challenges.cloudflare.com', false);
    }

    public function test_the_page_loads_the_turnstile_script_once_it_is_switched_on(): void
    {
        // ContactController gates the widget on env as well as config (the same
        // way Auth\LoginRequest does), which no test env can satisfy, so render
        // the view directly to prove the branch.
        $html = view('legal.contact', [
            // Normally shared by ShareErrorsFromSession, which is not in play
            // when the view is rendered outside a request.
            'errors' => new \Illuminate\Support\ViewErrorBag,
            'contactSubmitToken' => (string) \Illuminate\Support\Str::uuid(),
            'contactPayload' => [
                'submitUrl' => route('contact.submit.localized', ['locale' => 'en'], absolute: false),
                'submitToken' => 'token',
                'locale' => 'en',
                'messageMaxLength' => 500,
                'topics' => [['value' => Enquiry::TOPIC_SALES, 'label' => 'Sales / book a demo']],
                'turnstile' => ['enabled' => true, 'sitekey' => '0xTESTSITEKEY'],
                'urls' => [],
                'csrf' => csrf_token(),
            ],
        ])->render();

        $this->assertStringContainsString('https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', $html);
        $this->assertStringContainsString('0xTESTSITEKEY', $html);
    }

    // --------------------------------------------------------- admin queue ---

    public function test_the_admin_enquiries_page_bootstraps_its_react_payload(): void
    {
        $enquiry = $this->makeEnquiry();

        $this->actingAs($this->softwareAdmin())
            ->get(route('admin.enquiries.index'))
            ->assertOk()
            ->assertSee('id="admin-enquiries-root"', false)
            ->assertSee('id="admin-enquiries-props"', false)
            ->assertSee('data-admin-enquiries-entry="resources/js/admin-enquiries/index.jsx"', false)
            ->assertSee($enquiry->reference(), false);
    }

    public function test_the_data_endpoint_filters_and_paginates(): void
    {
        $this->makeEnquiry(['full_name' => 'Alice Adams', 'email' => 'alice@one.test']);
        $this->makeEnquiry([
            'full_name' => 'Bob Brown',
            'email' => 'bob@two.test',
            'topic' => Enquiry::TOPIC_PRODUCT_SUPPORT,
            'status' => Enquiry::STATUS_CLOSED,
        ]);

        $admin = $this->softwareAdmin();

        $this->actingAs($admin)
            ->getJson(route('admin.enquiries.data', ['search' => 'alice']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('enquiries.0.name', 'Alice Adams');

        $this->actingAs($admin)
            ->getJson(route('admin.enquiries.data', ['status' => Enquiry::STATUS_CLOSED]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('enquiries.0.name', 'Bob Brown');

        $this->actingAs($admin)
            ->getJson(route('admin.enquiries.data', ['topic' => Enquiry::TOPIC_PRODUCT_SUPPORT]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
    }

    public function test_opening_a_new_enquiry_marks_it_as_in_progress(): void
    {
        $enquiry = $this->makeEnquiry();

        $this->actingAs($this->softwareAdmin())
            ->getJson(route('admin.enquiries.show', $enquiry))
            ->assertOk()
            ->assertJsonPath('enquiry.reference', $enquiry->reference())
            ->assertJsonPath('enquiry.status.value', Enquiry::STATUS_OPEN);

        $this->assertSame(Enquiry::STATUS_OPEN, $enquiry->fresh()->status);
    }

    public function test_a_reply_is_emailed_to_the_sender_and_marks_the_enquiry_answered(): void
    {
        $enquiry = $this->makeEnquiry();

        $this->actingAs($this->softwareAdmin())
            ->postJson(route('admin.enquiries.reply', $enquiry), [
                'message' => 'Happy to walk you through it on Thursday.',
            ])
            ->assertOk()
            ->assertJsonPath('emailed', true)
            ->assertJsonPath('payload.enquiry.status.value', Enquiry::STATUS_ANSWERED);

        $enquiry->refresh();

        $this->assertSame(Enquiry::STATUS_ANSWERED, $enquiry->status);
        $this->assertNotNull($enquiry->first_replied_at);
        $this->assertNotNull($enquiry->last_reply_at);
        $this->assertNull($enquiry->awaiting_reply_at, 'Answering clears the waiting-on-us flag.');

        Mail::assertSent(EnquiryReplyMail::class, 1);
    }

    public function test_an_internal_note_is_hidden_from_the_conversation_and_sends_nothing(): void
    {
        $enquiry = $this->makeEnquiry();

        $this->actingAs($this->softwareAdmin())
            ->postJson(route('admin.enquiries.reply', $enquiry), [
                'message' => 'Chased twice already, watch this one.',
                'internal' => true,
            ])
            ->assertOk()
            ->assertJsonPath('payload.internalNotes.0.body', 'Chased twice already, watch this one.')
            ->assertJsonCount(1, 'payload.conversation');

        // Still new: a note is not an answer.
        $this->assertSame(Enquiry::STATUS_NEW, $enquiry->fresh()->status);

        Mail::assertNothingSent();
    }

    public function test_status_priority_and_assignee_can_be_changed(): void
    {
        $enquiry = $this->makeEnquiry();
        $admin = $this->softwareAdmin();

        $this->actingAs($admin)
            ->patchJson(route('admin.enquiries.update', $enquiry), [
                'status' => Enquiry::STATUS_CLOSED,
                'priority' => Enquiry::PRIORITY_HIGH,
                'assigned_user_id' => $admin->id,
            ])
            ->assertOk()
            ->assertJsonPath('payload.enquiry.status.value', Enquiry::STATUS_CLOSED);

        $enquiry->refresh();

        $this->assertSame(Enquiry::STATUS_CLOSED, $enquiry->status);
        $this->assertSame(Enquiry::PRIORITY_HIGH, $enquiry->priority);
        $this->assertSame($admin->id, $enquiry->assigned_user_id);
        $this->assertNotNull($enquiry->closed_at);
        $this->assertSame($admin->id, $enquiry->closed_by);
    }

    public function test_bulk_close_updates_every_selected_enquiry(): void
    {
        $first = $this->makeEnquiry();
        $second = $this->makeEnquiry(['email' => 'second@example.test']);

        $this->actingAs($this->softwareAdmin())
            ->postJson(route('admin.enquiries.bulk'), [
                'ids' => [$first->id, $second->id],
                'status' => Enquiry::STATUS_CLOSED,
            ])
            ->assertOk()
            ->assertJsonPath('updated', 2);

        $this->assertSame(Enquiry::STATUS_CLOSED, $first->fresh()->status);
        $this->assertSame(Enquiry::STATUS_CLOSED, $second->fresh()->status);
    }

    public function test_an_internal_note_never_becomes_the_row_preview(): void
    {
        $enquiry = $this->makeEnquiry();

        $enquiry->messages()->create([
            'user_id' => $this->softwareAdmin()->id,
            'body' => 'Internal only, must never show as the preview.',
            'is_staff_reply' => false,
            'is_internal_note' => true,
        ]);

        $admin = $this->softwareAdmin();

        $this->actingAs($admin)
            ->getJson(route('admin.enquiries.data'))
            ->assertOk()
            ->assertJsonPath('enquiries.0.preview', 'We run two sites and would like to see the platform.');

        // The detail endpoint loads the whole thread, so it has its own path
        // to the preview line and needs the same guard.
        $this->actingAs($admin)
            ->getJson(route('admin.enquiries.show', $enquiry))
            ->assertOk()
            ->assertJsonPath('enquiry.preview', 'We run two sites and would like to see the platform.');
    }

    public function test_the_export_neutralises_spreadsheet_formulas(): void
    {
        $enquiry = $this->makeEnquiry([
            'full_name' => '=1+1',
            'email' => 'formula@example.test',
            'phone' => '+44 7123 456789',
        ]);

        $enquiry->messages()->first()->update(['body' => '=cmd|calc']);

        $csv = $this->actingAs($this->softwareAdmin())
            ->get(route('admin.enquiries.export'))
            ->assertOk()
            ->streamedContent();

        // Anyone can type into the public form, so a leading = + - or @ must
        // reach the spreadsheet as text. fputcsv only quotes when it has to,
        // so assert on the escaped value rather than on the quoting.
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringContainsString("'=cmd|calc", $csv);
        $this->assertStringContainsString("'+44 7123 456789", $csv);
        $this->assertStringNotContainsString(',=1+1,', $csv);
        $this->assertStringNotContainsString(',=cmd|calc', $csv);
    }

    public function test_the_export_streams_a_csv(): void
    {
        $enquiry = $this->makeEnquiry();

        $response = $this->actingAs($this->softwareAdmin())->get(route('admin.enquiries.export'));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString($enquiry->reference(), $response->streamedContent());
    }

    // ------------------------------------------------------ inbound replies ---

    public function test_a_reply_to_an_enquiry_email_lands_on_the_enquiry_not_in_reach(): void
    {
        $enquiry = $this->makeEnquiry();

        // Answer it first, so the reply has something to reopen.
        $enquiry->forceFill([
            'status' => Enquiry::STATUS_ANSWERED,
            'awaiting_reply_at' => null,
        ])->save();

        $result = app(ReachInboundEmailIngestService::class)->ingest($this->rawReply(
            'dana@northgate.test',
            'Re: Sales enquiry (' . $enquiry->reference() . ')',
            "Thursday works for us.\n\nOn 9 Sep 2026, at 10:26, Gyms Software wrote:\n> Happy to help.",
        ));

        // Not queued for Reach: it was threaded onto the enquiry instead.
        $this->assertFalse($result['queued']);
        $this->assertStringContainsString($enquiry->reference(), $result['message']);
        $this->assertSame('routed_to_enquiry', $result['event']->event_type);

        $enquiry->refresh();

        $this->assertSame(Enquiry::STATUS_OPEN, $enquiry->status, 'A reply puts the enquiry back in the queue.');
        $this->assertNotNull($enquiry->awaiting_reply_at);
        $this->assertNotNull($enquiry->last_reply_at);

        // messages() is already ordered by created_at, oldest first, so a
        // bare orderByDesc('id') only broke ties within the same second and
        // this read the original message whenever the two straddled one.
        $latest = $enquiry->messages()->reorder()->orderByDesc('id')->first();

        $this->assertSame('Thursday works for us.', $latest->body, 'The quoted history is trimmed off.');
        $this->assertFalse($latest->isStaffReply());
        $this->assertFalse($latest->isInternalNote());
        $this->assertNull($latest->user_id);
    }

    public function test_a_cold_email_to_the_contact_address_opens_a_new_enquiry(): void
    {
        // The "Email us" card advertises this address. It has no mailbox of its
        // own - the domain catch-all delivers it - so the recipient header is
        // what identifies it.
        $inbox = (string) config('services.enquiries.reply_to');

        $result = app(ReachInboundEmailIngestService::class)->ingest($this->rawReply(
            'nadia@fitspace.test',
            'Do you support multi-site billing?',
            'We run four sites and want one bill. Is that possible?',
            $inbox,
        ));

        $this->assertFalse($result['queued'], 'It must not become a Reach conversation.');
        $this->assertSame('routed_to_enquiry', $result['event']->event_type);

        $enquiry = Enquiry::query()->where('email', 'nadia@fitspace.test')->firstOrFail();

        $this->assertSame('Do you support multi-site billing?', $enquiry->subject);
        $this->assertSame(Enquiry::TOPIC_GENERAL, $enquiry->topic);
        $this->assertSame(Enquiry::STATUS_NEW, $enquiry->status);
        $this->assertNotNull($enquiry->awaiting_reply_at);
        $this->assertSame('We run four sites and want one bill. Is that possible?', $enquiry->messages()->first()->body);

        // Nobody gets auto-replied to: they emailed a person, and answering
        // inbound mail automatically is how mail loops start.
        Mail::assertNothingSent();
    }

    public function test_mail_to_an_address_we_do_not_advertise_is_left_for_reach(): void
    {
        $parsed = app(ReachIncomingEmailParser::class)->parse($this->rawReply(
            'someone@example.test',
            'Invoice attached',
            'Please find our invoice attached.',
            'accounts@gyms.software',
        ));

        $this->assertNull(app(EnquiryInboundMailRouter::class)->handle($parsed));
        $this->assertSame(0, Enquiry::query()->count());
    }

    public function test_re_ingesting_the_same_message_does_not_post_it_twice(): void
    {
        $enquiry = $this->makeEnquiry();
        $before = $enquiry->messages()->count();

        // The puller only deletes a message once ingest returns, so a crash in
        // between brings the same mail round again.
        $raw = $this->rawReply(
            'dana@northgate.test',
            'Re: Sales enquiry (' . $enquiry->reference() . ')',
            'Any update on this?',
        );

        $ingest = app(ReachInboundEmailIngestService::class);
        $ingest->ingest($raw);
        $second = $ingest->ingest($raw);

        $this->assertFalse($second['queued']);
        $this->assertSame('Already added to an enquiry.', $second['message']);
        $this->assertSame($before + 1, $enquiry->messages()->count());
    }

    public function test_a_reference_quoted_by_someone_else_is_not_threaded_onto_the_enquiry(): void
    {
        $enquiry = $this->makeEnquiry();
        $before = $enquiry->messages()->count();

        // Anyone can put a reference in a subject line, so the sender has to
        // match the address that opened the enquiry.
        $parsed = app(ReachIncomingEmailParser::class)->parse($this->rawReply(
            'stranger@example.test',
            'Re: Sales enquiry (' . $enquiry->reference() . ')',
            'Let me into that thread please.',
        ));

        $this->assertNull(app(EnquiryInboundMailRouter::class)->handle($parsed));
        $this->assertSame($before, $enquiry->messages()->count());
    }

    public function test_an_auto_reply_is_not_threaded_onto_the_enquiry(): void
    {
        $enquiry = $this->makeEnquiry();
        $before = $enquiry->messages()->count();

        $raw = "From: Dana Reeves <dana@northgate.test>\r\n"
            . 'To: hello@gyms.software' . "\r\n"
            . 'Subject: Re: Sales enquiry (' . $enquiry->reference() . ')' . "\r\n"
            . "Auto-Submitted: auto-replied\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n\r\n"
            . "I am on holiday until Monday.\r\n";

        $parsed = app(ReachIncomingEmailParser::class)->parse($raw);

        $this->assertNull(app(EnquiryInboundMailRouter::class)->handle($parsed));
        $this->assertSame($before, $enquiry->messages()->count());
    }

    public function test_the_sidebar_shows_a_badge_for_enquiries_nobody_has_opened(): void
    {
        $this->makeEnquiry();
        $this->makeEnquiry(['email' => 'second@example.test']);

        $html = $this->actingAs($this->softwareAdmin())
            ->get(route('admin.enquiries.index'))
            ->assertOk()
            ->getContent();

        $nav = $this->decodeJsonIslandProps($html, 'admin-sidebar-nav-props');

        $item = collect($nav)
            ->flatMap(fn (array $section): array => $section['items'] ?? [])
            ->firstWhere('href', route('admin.enquiries.index'));

        $this->assertNotNull($item, 'The Enquiries item is missing from the admin sidebar.');
        $this->assertSame('2', $item['badge']);
    }

    public function test_a_gym_owner_cannot_reach_the_enquiries_queue(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->get(route('admin.enquiries.index'))
            ->assertForbidden();
    }

    // -------------------------------------------------------------- helpers ---

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeEnquiry(array $attributes = []): Enquiry
    {
        $enquiry = Enquiry::query()->create(array_merge([
            'full_name' => 'Dana Reeves',
            'email' => 'dana@northgate.test',
            'topic' => Enquiry::TOPIC_SALES,
            'subject' => Enquiry::topicLabel(Enquiry::TOPIC_SALES),
            'status' => Enquiry::STATUS_NEW,
            'priority' => Enquiry::PRIORITY_NORMAL,
            'awaiting_reply_at' => now(),
        ], $attributes));

        EnquiryMessage::query()->create([
            'enquiry_id' => $enquiry->id,
            'user_id' => null,
            'body' => 'We run two sites and would like to see the platform.',
            'is_staff_reply' => false,
            'is_internal_note' => false,
        ]);

        return $enquiry;
    }

    private function rawReply(string $from, string $subject, string $body, string $to = 'hello@gyms.software'): string
    {
        return "From: Sender <{$from}>\r\n"
            . "To: {$to}\r\n"
            . "Subject: {$subject}\r\n"
            . 'Message-ID: <' . uniqid('reply', true) . "@northgate.test>\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n\r\n"
            . str_replace("\n", "\r\n", $body) . "\r\n";
    }

    /**
     * @return array<int, mixed>
     */
    private function decodeJsonIslandProps(string $html, string $scriptId): array
    {
        $pattern = '/<script[^>]*\bid="' . preg_quote($scriptId, '/') . '"[^>]*>(.*?)<\/script>/s';

        $this->assertMatchesRegularExpression($pattern, $html, "JSON island script tag #{$scriptId} not found.");
        preg_match($pattern, $html, $matches);

        return json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR);
    }
}
