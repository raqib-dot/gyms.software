<?php

namespace Tests\Feature;

use App\Models\Enquiry;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * A contact form submission that fails must leave the sender able to send it
 * again. Being told "already received" for a message that was never stored
 * loses it silently.
 */
class ContactSubmissionFailureRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_node_uuid', 'contact-admin-node');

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
    }

    public function test_text_that_is_not_utf8_is_rejected_and_the_token_still_works(): void
    {
        Mail::fake();

        $this->get(route('contact.localized', ['locale' => 'fr']))->assertOk();
        $token = (string) session('contact_submit_token');

        // "Fran\xE7ais" is Latin-1, sent by a client that does not encode as
        // UTF-8. Sent form-encoded, as a browser or curl would.
        $this->post(route('contact.submit.localized', ['locale' => 'fr']), [
            'submission_token' => $token,
            'first_name' => 'Qa',
            'last_name' => "Fran\xE7ais",
            'email' => 'latin1@example.test',
            'topic' => Enquiry::TOPIC_GENERAL,
            'message' => 'Test message from QA',
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['last_name']);

        $this->assertSame(0, Enquiry::query()->count());

        $this->post(route('contact.submit.localized', ['locale' => 'fr']), [
            'submission_token' => $token,
            'first_name' => 'Qa',
            'last_name' => 'Francais',
            'email' => 'latin1-retry@example.test',
            'topic' => Enquiry::TOPIC_GENERAL,
            'message' => 'Test message from QA',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('message', __('marketing.contact.success_sent', [], 'fr'));

        $this->assertSame(1, Enquiry::query()->where('email', 'latin1-retry@example.test')->count());
    }

    public function test_headers_that_are_not_utf8_do_not_lose_the_enquiry(): void
    {
        Mail::fake();

        $this->get(route('contact.localized', ['locale' => 'fr']))->assertOk();
        $token = (string) session('contact_submit_token');

        $this->post(route('contact.submit.localized', ['locale' => 'fr']), [
            'submission_token' => $token,
            'first_name' => 'Qa',
            'last_name' => 'Headers',
            'email' => 'latin1-headers@example.test',
            'topic' => Enquiry::TOPIC_GENERAL,
            'message' => 'Test message from QA',
        ], [
            'Accept' => 'application/json',
            'Referer' => "https://example.test/Fran\xE7ais",
            'User-Agent' => "QA-Agent/1.0 (Fran\xE7ais)",
        ])->assertOk();

        $enquiry = Enquiry::query()->where('email', 'latin1-headers@example.test')->firstOrFail();
        $this->assertTrue(mb_check_encoding((string) $enquiry->source_url, 'UTF-8'));
        $this->assertTrue(mb_check_encoding((string) $enquiry->user_agent, 'UTF-8'));
        $this->assertStringStartsWith('QA-Agent/1.0', (string) $enquiry->user_agent);
    }

    public function test_a_failed_save_does_not_spend_the_token(): void
    {
        Mail::fake();

        $this->get(route('contact.localized', ['locale' => 'en']))->assertOk();
        $token = (string) session('contact_submit_token');

        $failNextSave = true;
        Enquiry::creating(function () use (&$failNextSave): void {
            if ($failNextSave) {
                $failNextSave = false;

                throw new RuntimeException('Database went away.');
            }
        });

        $payload = [
            'submission_token' => $token,
            'first_name' => 'Retry',
            'last_name' => 'Sender',
            'email' => 'retry@example.test',
            'topic' => Enquiry::TOPIC_GENERAL,
            'message' => 'This must reach the team on the second try.',
        ];

        $this->postJson(route('contact.submit.localized', ['locale' => 'en']), $payload)
            ->assertStatus(500);

        $this->assertSame(0, Enquiry::query()->count());

        // Past the one-a-minute limit for the same address.
        $this->travel(61)->seconds();

        $this->postJson(route('contact.submit.localized', ['locale' => 'en']), $payload)
            ->assertOk()
            ->assertJsonPath('message', __('marketing.contact.success_sent'));

        $this->assertSame(1, Enquiry::query()->where('email', 'retry@example.test')->count());
    }
}
