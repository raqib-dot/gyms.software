<?php

namespace Tests\Feature;

use App\Mail\EnquiryAcknowledgementMail;
use App\Models\Enquiry;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ContactRateLimitTest extends TestCase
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

    public function test_contact_submission_is_rate_limited_after_first_request_per_minute(): void
    {
        Mail::fake();

        $contactRoute = route('contact.localized', ['locale' => 'en']);
        $submitRoute = route('contact.submit.localized', ['locale' => 'en']);

        $this->get($contactRoute)->assertOk();

        $firstToken = session('contact_submit_token');

        $this->post($submitRoute, [
            'submission_token' => $firstToken,
            'first_name' => 'Azad',
            'last_name' => 'Tester',
            'email' => 'ratelimit@example.com',
            'topic' => Enquiry::TOPIC_SALES,
            'message' => 'First contact enquiry message body that is long enough.',
        ])->assertRedirect($contactRoute);

        $this->assertSame(1, Enquiry::query()->count());
        Mail::assertSent(EnquiryAcknowledgementMail::class, 1);

        $this->get($contactRoute)->assertOk();
        $secondToken = session('contact_submit_token');

        $this->post($submitRoute, [
            'submission_token' => $secondToken,
            'first_name' => 'Azad',
            'last_name' => 'Tester',
            'email' => 'ratelimit@example.com',
            'topic' => Enquiry::TOPIC_PRODUCT_SUPPORT,
            'message' => 'Second contact enquiry body that should be rate limited.',
        ])
            ->assertRedirect($contactRoute)
            ->assertSessionHas('error', 'Too many messages. Please wait a few minutes and try again.');

        $this->assertSame(1, Enquiry::query()->count());
        Mail::assertSent(EnquiryAcknowledgementMail::class, 1);
    }

    public function test_rotating_the_email_address_cannot_get_past_the_hourly_ip_limit(): void
    {
        Mail::fake();

        $contactRoute = route('contact.localized', ['locale' => 'en']);
        $submitRoute = route('contact.submit.localized', ['locale' => 'en']);

        // The per-minute bucket includes the submitted email, which is request
        // body data a script can rotate. Every accepted submission now emails
        // the address that was typed in, so there has to be a floor keyed on
        // something the sender cannot change.
        $send = function (int $attempt) use ($contactRoute, $submitRoute) {
            $this->get($contactRoute)->assertOk();

            return $this->postJson($submitRoute, [
                'submission_token' => session('contact_submit_token'),
                'first_name' => 'Rotating',
                'last_name' => 'Sender',
                'email' => "rotate{$attempt}@example.test",
                'topic' => Enquiry::TOPIC_SALES,
                'message' => "Attempt number {$attempt} from the same address.",
            ]);
        };

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $send($attempt)->assertOk();
        }

        $send(11)->assertStatus(429);

        $this->assertSame(10, Enquiry::query()->count());
        Mail::assertSent(EnquiryAcknowledgementMail::class, 10);
    }

    public function test_fixing_a_refused_submission_and_sending_again_at_once_is_not_rate_limited(): void
    {
        Mail::fake();

        $contactRoute = route('contact.localized', ['locale' => 'en']);
        $submitRoute = route('contact.submit.localized', ['locale' => 'en']);

        $this->get($contactRoute)->assertOk();
        $token = session('contact_submit_token');

        // A missing surname (or a failed security check) is refused and sends
        // nothing, so it must not use up the one message a minute.
        $this->postJson($submitRoute, [
            'submission_token' => $token,
            'first_name' => 'Azad',
            'last_name' => '',
            'email' => 'fix-and-resend@example.test',
            'topic' => Enquiry::TOPIC_SALES,
            'message' => 'First go, with the surname left out by mistake.',
        ])->assertStatus(422);

        $this->postJson($submitRoute, [
            'submission_token' => $token,
            'first_name' => 'Azad',
            'last_name' => 'Tester',
            'email' => 'fix-and-resend@example.test',
            'topic' => Enquiry::TOPIC_SALES,
            'message' => 'Second go, with the surname filled in.',
        ])->assertOk();

        $this->assertSame(1, Enquiry::query()->count());
        Mail::assertSent(EnquiryAcknowledgementMail::class, 1);
    }

    public function test_a_script_sending_bad_data_over_and_over_is_still_stopped(): void
    {
        $submitRoute = route('contact.submit.localized', ['locale' => 'en']);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson($submitRoute, [
                'first_name' => 'Bot',
                'email' => "bot{$attempt}@example.test",
            ])->assertStatus(422);
        }

        $this->postJson($submitRoute, [
            'first_name' => 'Bot',
            'email' => 'bot11@example.test',
        ])->assertStatus(429);
    }

    public function test_an_email_posted_as_a_list_is_refused_rather_than_failing_in_the_limiter(): void
    {
        // The limiters build their key from the email, which a crafted post
        // can send as a list instead of text.
        $this->postJson(route('contact.submit.localized', ['locale' => 'en']), [
            'first_name' => 'Bot',
            'email' => ['bot@example.test'],
        ])->assertStatus(422);

        $this->postJson(route('registration-waitlist.submit.localized', ['locale' => 'en']), [
            'name' => 'Bot',
            'email' => ['bot@example.test'],
        ])->assertStatus(422);
    }

    public function test_rate_limited_json_submission_returns_a_readable_error(): void
    {
        Mail::fake();

        $contactRoute = route('contact.localized', ['locale' => 'en']);
        $submitRoute = route('contact.submit.localized', ['locale' => 'en']);

        $this->get($contactRoute)->assertOk();

        $this->postJson($submitRoute, [
            'submission_token' => session('contact_submit_token'),
            'first_name' => 'Azad',
            'last_name' => 'Tester',
            'email' => 'json-ratelimit@example.com',
            'topic' => Enquiry::TOPIC_SALES,
            'message' => 'The React form posts with fetch and reads JSON back.',
        ])->assertOk();

        $this->get($contactRoute)->assertOk();

        // The React form cannot follow a redirect, so the limiter has to answer
        // with a JSON body it can show the visitor.
        $this->postJson($submitRoute, [
            'submission_token' => session('contact_submit_token'),
            'first_name' => 'Azad',
            'last_name' => 'Tester',
            'email' => 'json-ratelimit@example.com',
            'topic' => Enquiry::TOPIC_SALES,
            'message' => 'Second attempt inside the same minute.',
        ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many messages. Please wait a few minutes and try again.');

        $this->assertSame(1, Enquiry::query()->count());
    }

    public function test_an_email_sent_as_an_array_is_refused_as_invalid_not_a_server_error(): void
    {
        Mail::fake();

        $contactRoute = route('contact.localized', ['locale' => 'en']);
        $submitRoute = route('contact.submit.localized', ['locale' => 'en']);

        $this->get($contactRoute)->assertOk();

        // The limiter builds its key from the email before anything has been
        // validated, so it has to cope with a value that is not a string.
        $this->postJson($submitRoute, [
            'submission_token' => session('contact_submit_token'),
            'first_name' => 'Azad',
            'last_name' => 'Tester',
            'email' => ['k' => 'v'],
            'topic' => Enquiry::TOPIC_SALES,
            'message' => 'A valid message with the email field sent as an array.',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertSame(0, Enquiry::query()->count());
    }
}
