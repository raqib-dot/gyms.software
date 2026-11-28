<?php

namespace Tests\Feature;

use App\Mail\EnquiryAcknowledgementMail;
use App\Models\Enquiry;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class ContactSubmissionDeduplicationTest extends TestCase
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

    public function test_contact_submission_uses_single_use_token_to_prevent_duplicate_enquiries(): void
    {
        Mail::fake();

        $contactRoute = route('contact.localized', ['locale' => 'en']);
        $submitRoute = route('contact.submit.localized', ['locale' => 'en']);

        $this->get($contactRoute)->assertOk();

        $submissionToken = session('contact_submit_token');
        $this->assertIsString($submissionToken);
        $this->assertNotSame('', $submissionToken);

        $payload = [
            'submission_token' => $submissionToken,
            'first_name' => 'Azad',
            'last_name' => 'Tester',
            'email' => 'qa@example.com',
            'topic' => Enquiry::TOPIC_SALES,
            'message' => 'We need a migration and rollout plan for our gym operations.',
        ];

        $this->post($submitRoute, $payload)
            ->assertRedirect($contactRoute)
            ->assertSessionHas('contact_submitted', true);

        $this->assertSame(1, Enquiry::query()->count());
        Mail::assertSent(EnquiryAcknowledgementMail::class, 1);

        $this->travel(61)->seconds();

        // Replaying the same token must not create a second enquiry.
        $this->post($submitRoute, $payload)
            ->assertRedirect($contactRoute)
            ->assertSessionHas('contact_submitted', true);

        $this->assertSame(1, Enquiry::query()->count());
        Mail::assertSent(EnquiryAcknowledgementMail::class, 1);
    }

    public function test_a_token_we_never_issued_is_reported_rather_than_silently_dropped(): void
    {
        Mail::fake();

        $this->get(route('contact.localized', ['locale' => 'en']))->assertOk();

        // Opening /contact in a second tab overwrites the token the first tab
        // is holding. Answering "already received" there would throw the
        // message away without telling anyone.
        $this->postJson(route('contact.submit.localized', ['locale' => 'en']), [
            'submission_token' => (string) Str::uuid(),
            'first_name' => 'Second',
            'last_name' => 'Tab',
            'email' => 'secondtab@example.com',
            'topic' => Enquiry::TOPIC_SALES,
            'message' => 'Sent from a tab whose token had been superseded.',
        ])
            ->assertStatus(409)
            ->assertJsonPath('message', __('marketing.contact.stale_token'));

        $this->assertSame(0, Enquiry::query()->count());
        Mail::assertNothingSent();
    }
}
