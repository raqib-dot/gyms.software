<?php

namespace Tests\Feature;

use App\Mail\EnquiryAcknowledgementMail;
use App\Models\Enquiry;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The homepage "Notify me when registration is open" form, which opens an
 * enquiry from a name and an email address with no message.
 */
class RegistrationWaitlistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_node_uuid', 'waitlist-admin-node');

        // The waitlist route only exists on the master host, which
        // TenantHostContext resolves from the admin node row.
        ServerNode::query()->create([
            'uuid' => 'waitlist-admin-node',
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

    public function test_joining_opens_an_enquiry_with_their_details_and_no_message(): void
    {
        $this->postJson($this->waitlistUrl(), [
            'first_name' => 'Dana',
            'last_name' => 'Reeves',
            'email' => 'DANA@northgate.test',
        ])->assertOk();

        $enquiry = Enquiry::query()->firstOrFail();

        $this->assertSame(Enquiry::TOPIC_REGISTRATION_WAITLIST, $enquiry->topic);
        $this->assertSame('Registration waitlist', $enquiry->subject);
        $this->assertSame('Dana Reeves', $enquiry->full_name, 'The two name fields are stored as one column.');
        $this->assertSame('dana@northgate.test', $enquiry->email, 'The email should be stored lower case.');
        $this->assertSame(Enquiry::STATUS_NEW, $enquiry->status);
        $this->assertNotNull($enquiry->awaiting_reply_at, 'Someone on the waitlist is waiting on us.');
        $this->assertSame(0, $enquiry->messages()->count(), 'The form has no message field.');

        Mail::assertSent(
            EnquiryAcknowledgementMail::class,
            fn (EnquiryAcknowledgementMail $mail): bool => $mail->hasTo('dana@northgate.test'),
        );
    }

    public function test_the_acknowledgement_is_worded_for_the_waitlist(): void
    {
        $enquiry = Enquiry::query()->create([
            'full_name' => 'Dana Reeves',
            'email' => 'dana@northgate.test',
            'topic' => Enquiry::TOPIC_REGISTRATION_WAITLIST,
        ]);

        $mail = new EnquiryAcknowledgementMail($enquiry);

        $mail->assertHasSubject('We will email you when registration opens (' . $enquiry->reference() . ')');
        $mail->assertSeeInHtml('email this address when registration opens', false);
        // Nobody replies to a waitlist entry within a day, and there is no
        // message to quote back.
        $mail->assertDontSeeInHtml('one business day');
        $mail->assertDontSeeInHtml('What you sent us');
    }

    public function test_asking_twice_keeps_one_enquiry_and_sends_one_email(): void
    {
        $details = ['first_name' => 'Dana', 'last_name' => 'Reeves', 'email' => 'dana@northgate.test'];

        $first = $this->postJson($this->waitlistUrl(), $details)->assertOk();
        $second = $this->postJson($this->waitlistUrl(), ['email' => 'Dana@Northgate.test'] + $details)->assertOk();

        // The same answer both times, so the form does not tell anyone which
        // addresses are already on the list.
        $this->assertSame($first->json(), $second->json());
        $this->assertSame(1, Enquiry::query()->count());
        Mail::assertSent(EnquiryAcknowledgementMail::class, 1);
    }

    public function test_a_closed_waitlist_enquiry_does_not_stop_a_new_one(): void
    {
        Enquiry::query()->create([
            'full_name' => 'Dana Reeves',
            'email' => 'dana@northgate.test',
            'topic' => Enquiry::TOPIC_REGISTRATION_WAITLIST,
            'status' => Enquiry::STATUS_CLOSED,
        ]);

        $this->postJson($this->waitlistUrl(), [
            'first_name' => 'Dana',
            'last_name' => 'Reeves',
            'email' => 'dana@northgate.test',
        ])->assertOk();

        $this->assertSame(2, Enquiry::query()->where('topic', Enquiry::TOPIC_REGISTRATION_WAITLIST)->count());
        Mail::assertSent(EnquiryAcknowledgementMail::class, 1);
    }

    public function test_an_open_contact_enquiry_does_not_count_as_joining(): void
    {
        Enquiry::query()->create([
            'full_name' => 'Dana Reeves',
            'email' => 'dana@northgate.test',
            'topic' => Enquiry::TOPIC_SALES,
        ]);

        $this->postJson($this->waitlistUrl(), [
            'first_name' => 'Dana',
            'last_name' => 'Reeves',
            'email' => 'dana@northgate.test',
        ])->assertOk();

        $this->assertSame(1, Enquiry::query()->where('topic', Enquiry::TOPIC_REGISTRATION_WAITLIST)->count());
    }

    public function test_the_form_needs_a_name_and_a_real_email_address(): void
    {
        $this->postJson($this->waitlistUrl(), [
            'first_name' => 'Dana',
            'last_name' => '',
            'email' => 'not-an-email',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['last_name', 'email'])
            // Subject, message and the contact page's token belong to the
            // contact form only.
            ->assertJsonMissingValidationErrors(['topic', 'message', 'submission_token']);

        $this->assertSame(0, Enquiry::query()->count());
        Mail::assertNothingSent();
    }

    public function test_the_contact_form_still_does_not_offer_the_waitlist_as_a_subject(): void
    {
        $this->get(route('contact.localized', ['locale' => 'en']))->assertOk();

        $this->postJson(route('contact.submit.localized', ['locale' => 'en']), [
            'submission_token' => session('contact_submit_token'),
            'first_name' => 'Dana',
            'last_name' => 'Reeves',
            'email' => 'dana@northgate.test',
            'topic' => Enquiry::TOPIC_REGISTRATION_WAITLIST,
        ])->assertStatus(422)->assertJsonValidationErrors('topic');

        $this->assertSame(0, Enquiry::query()->count());
    }

    public function test_the_admin_queue_files_waitlist_enquiries_under_their_own_topic(): void
    {
        Enquiry::query()->create([
            'full_name' => 'Dana Reeves',
            'email' => 'dana@northgate.test',
            'topic' => Enquiry::TOPIC_REGISTRATION_WAITLIST,
        ]);
        Enquiry::query()->create([
            'full_name' => 'Sam Ortiz',
            'email' => 'sam@bell.test',
            'topic' => Enquiry::TOPIC_SALES,
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.enquiries.data', ['topic' => Enquiry::TOPIC_REGISTRATION_WAITLIST]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('enquiries.0.name', 'Dana Reeves')
            ->assertJsonPath('enquiries.0.topic.label', 'Registration waitlist');

        $this->assertContains(
            Enquiry::TOPIC_REGISTRATION_WAITLIST,
            array_column($response->json('options.topics'), 'value'),
            'The topic filter should offer the waitlist.',
        );
    }

    public function test_an_email_sent_as_an_array_is_refused_as_invalid_not_a_server_error(): void
    {
        // The limiter builds its key from the email before anything has been
        // validated, so it has to cope with a value that is not a string.
        $this->postJson($this->waitlistUrl(), [
            'first_name' => 'Dana',
            'last_name' => 'Reeves',
            'email' => ['dana@northgate.test'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertSame(0, Enquiry::query()->count());
    }

    private function waitlistUrl(): string
    {
        return route('registration-waitlist.submit.localized', ['locale' => 'en']);
    }
}
