<?php

namespace Tests\Feature;

use App\Exceptions\EmailSwitchedOffException;
use App\Http\Middleware\ValidateInternalApiRequest;
use App\Mail\ReachCampaignMail;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ClassSessionCancelledNotification;
use App\Notifications\PaymentSucceededNotification;
use App\Notifications\PaymentSuccessful;
use App\Services\EmailNotificationSettingsService;
use App\Services\SecurityAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The System Settings switches (email service, email categories, security
 * alerts) are stored on the admin node only. Gyms hosted on a client node
 * must still be covered by them.
 */
class NotificationSwitchesAcrossNodesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function admin_relay_sends_nothing_while_outgoing_email_is_switched_off(): void
    {
        $this->actAsAdminNodeWithArrayMailer();
        app(EmailNotificationSettingsService::class)->setOutboundDisabled(true);

        $response = $this->postJson('/api/internal/mail/relay', $this->relayPayload());

        $response->assertStatus(422);
        $response->assertJsonPath('switched_off', 'outbound_disabled');
        $response->assertJsonPath('message', 'Gyms Software has paused all outgoing email.');
        $response->assertJsonPath('blocked_recipients', []);
        $this->assertCount(0, app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());
    }

    #[Test]
    public function admin_relay_sends_nothing_from_a_category_that_is_switched_off(): void
    {
        $this->actAsAdminNodeWithArrayMailer();
        app(EmailNotificationSettingsService::class)->setEnabled('marketing_emails', false);

        $this->postJson('/api/internal/mail/relay', $this->relayPayload(ReachCampaignMail::class))
            ->assertStatus(422)
            ->assertJsonPath('switched_off', 'category_disabled');

        // Mail outside that category still goes out.
        $this->postJson('/api/internal/mail/relay', $this->relayPayload())
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertCount(1, app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());
    }

    #[Test]
    public function client_node_says_which_email_it_is_sending_and_gives_up_when_it_is_switched_off(): void
    {
        $this->actAsClientNode();
        $this->useClientRelayMailer();

        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response([
                'success' => false,
                'message' => 'Gyms Software has paused this type of email.',
                'switched_off' => 'category_disabled',
                'blocked_recipients' => [],
            ], 422),
        ]);

        try {
            Mail::to('member@example.com')->send(new ReachCampaignMail('Spring offer', '<p>Hello</p>'));
            $this->fail('A switched-off email must not count as sent.');
        } catch (EmailSwitchedOffException $e) {
            // Stopped on purpose, so the caller does not retry it. Owners
            // can see this reason, so it carries no relay jargon.
            $this->assertSame('Gyms Software has paused this type of email.', $e->getMessage());
        }

        Http::assertSent(fn (HttpClientRequest $request): bool => str_contains($request->url(), '/api/internal/mail/relay')
            && ($request->data()['context']['source_class'] ?? null) === ReachCampaignMail::class);
    }

    #[Test]
    public function payment_receipts_switch_leaves_owners_payment_alerts_and_class_cancellations_alone(): void
    {
        $settings = app(EmailNotificationSettingsService::class);
        $settings->setEnabled('payment_receipts', false);
        $settings->setEnabled('class_reminders', false);

        $this->assertSame('payment_receipts', $settings->categoryForClass(PaymentSuccessful::class));
        $this->assertNull($settings->categoryForClass(PaymentSucceededNotification::class));
        $this->assertNull($settings->blockReason(PaymentSucceededNotification::class));
        $this->assertNull($settings->blockReason(ClassSessionCancelledNotification::class));
    }

    #[Test]
    public function client_node_passes_security_alerts_to_the_admin_node(): void
    {
        $this->actAsClientNode();
        // The forward is sent after the response; run it straight away here.
        $this->withoutDefer();
        Mail::fake();

        Http::fake([
            'https://admin.example/api/internal/security/alerts*' => Http::response([
                'success' => true,
                'enabled' => false,
            ], 200),
        ]);

        $alerts = app(SecurityAlertService::class);
        $alerts->dispatchSuspiciousLogin('Login rate limit exceeded for owner@gym.test', [
            'email' => 'owner@gym.test',
            'ip' => '203.0.113.9',
        ]);
        // The admin said this alert is off, so a second blocked login does
        // not ask again straight away.
        $alerts->dispatchSuspiciousLogin('Login rate limit exceeded for owner@gym.test', [
            'email' => 'owner@gym.test',
        ]);

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpClientRequest $request): bool => str_contains($request->url(), SecurityAlertService::FORWARD_PATH)
            && $request->data()['event'] === 'security.suspicious_login'
            && $request->data()['context']['ip'] === '203.0.113.9');
        Mail::assertNothingOutgoing();
    }

    #[Test]
    public function admin_node_sends_a_passed_on_alert_only_when_it_is_switched_on(): void
    {
        $this->actAsAdminNodeWithArrayMailer();
        Setting::set('security.alerts.email', 'security@platform.test');

        $payload = [
            'event' => 'security.role_changed',
            'title' => 'User role changed: coach@gym.test',
            'context' => ['user' => 'coach@gym.test', 'new_role' => 'gym_owner'],
        ];

        $this->postJson(SecurityAlertService::FORWARD_PATH, $payload)
            ->assertOk()
            ->assertJsonPath('enabled', false);
        $this->assertCount(0, app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());

        Setting::set('security.alerts.notify_role_changes', true, 'boolean');

        $this->postJson(SecurityAlertService::FORWARD_PATH, $payload)
            ->assertOk()
            ->assertJsonPath('enabled', true);

        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $sent = $messages->first()->getOriginalMessage();
        $this->assertSame('security@platform.test', $sent->getTo()[0]->getAddress());
        $this->assertSame('[Security] User role changed: coach@gym.test', $sent->getSubject());
    }

    #[Test]
    public function admin_node_refuses_alert_types_it_does_not_know(): void
    {
        $this->actAsAdminNodeWithArrayMailer();

        $this->postJson(SecurityAlertService::FORWARD_PATH, [
            'event' => 'security.anything',
            'title' => 'Made up',
        ])->assertStatus(422);
    }

    #[Test]
    public function a_queued_email_that_is_switched_off_is_dropped_not_retried_or_kept_as_failed(): void
    {
        $this->actAsClientNode();
        $this->useClientRelayMailer();
        config()->set('queue.default', 'database');

        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response([
                'success' => false,
                'message' => 'Gyms Software has paused all outgoing email.',
                'switched_off' => 'outbound_disabled',
                'blocked_recipients' => [],
            ], 422),
        ]);

        Mail::to('member@example.com')->queue(new ReachCampaignMail('Spring offer', '<p>Hello</p>'));
        $this->assertSame(1, DB::table('jobs')->count());

        $this->runOneQueuedJob();

        // Gone: not back on the queue, and nothing in failed_jobs that a
        // "retry failed jobs" could send once the switch is on again.
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function a_queued_email_that_failed_for_another_reason_is_still_retried(): void
    {
        $this->actAsClientNode();
        $this->useClientRelayMailer();
        config()->set('queue.default', 'database');

        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response(['success' => false, 'message' => 'SMTP down'], 502),
        ]);

        Mail::to('member@example.com')->queue(new ReachCampaignMail('Spring offer', '<p>Hello</p>'));

        $this->runOneQueuedJob();

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function client_node_passes_role_changes_to_the_admin_node(): void
    {
        $this->actAsClientNode();
        $this->withoutDefer();
        Http::fake([
            'https://admin.example/api/internal/security/alerts*' => Http::response(['success' => true, 'enabled' => true], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        $coach = User::factory()->trainer()->create(['email' => 'coach@gym.test']);
        $coach->update(['role' => User::ROLE_GYM_MANAGER]);

        $alerts = collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), SecurityAlertService::FORWARD_PATH));

        $this->assertCount(1, $alerts);
        $data = $alerts->first()[0]->data();
        $this->assertSame('security.role_changed', $data['event']);
        $this->assertSame('coach@gym.test', $data['context']['user']);
        $this->assertSame(User::ROLE_GYM_COACH, $data['context']['previous_role']);
        $this->assertSame(User::ROLE_GYM_MANAGER, $data['context']['new_role']);
    }

    #[Test]
    public function client_node_tries_the_admin_node_once_and_does_not_retry(): void
    {
        // A retry after a timeout could send the alert twice, and a retry
        // after a failure only makes the login wait longer.
        $this->actAsClientNode();
        $this->withoutDefer();
        Http::fake([
            'https://admin.example/api/internal/security/alerts*' => Http::response(['success' => false], 500),
        ]);

        app(SecurityAlertService::class)->dispatchSuspiciousLogin('Login rate limit exceeded for owner@gym.test', [
            'email' => 'owner@gym.test',
            'ip' => '203.0.113.9',
        ]);

        Http::assertSentCount(1);
    }

    #[Test]
    public function client_node_passes_on_one_alert_per_address_and_ip_while_a_login_is_hammered(): void
    {
        $this->actAsClientNode();
        $this->withoutDefer();
        Http::fake([
            'https://admin.example/api/internal/security/alerts*' => Http::response(['success' => true, 'enabled' => true], 200),
        ]);

        $alerts = app(SecurityAlertService::class);
        foreach (range(1, 5) as $attempt) {
            $alerts->dispatchSuspiciousLogin('Login rate limit exceeded for owner@gym.test', [
                'email' => 'owner@gym.test',
                'ip' => '203.0.113.9',
            ]);
        }
        $alerts->dispatchSuspiciousLogin('Login rate limit exceeded for owner@gym.test', [
            'email' => 'OWNER@gym.test',
            'ip' => '198.51.100.20',
        ]);

        Http::assertSentCount(2);

        // Later the same address and IP raise a new alert.
        $this->travel(SecurityAlertService::LOGIN_ALERT_WINDOW_MINUTES + 1)->minutes();
        $alerts->dispatchSuspiciousLogin('Login rate limit exceeded for owner@gym.test', [
            'email' => 'owner@gym.test',
            'ip' => '203.0.113.9',
        ]);

        Http::assertSentCount(3);
    }

    #[Test]
    public function admin_node_sends_one_suspicious_login_alert_per_address_ip_and_node(): void
    {
        $this->actAsAdminNodeWithArrayMailer();
        Setting::set('security.alerts.email', 'security@platform.test');
        Setting::set('security.alerts.notify_suspicious_login', true, 'boolean');

        $payload = [
            'event' => 'security.suspicious_login',
            'title' => 'Login rate limit exceeded for owner@gym.test',
            'context' => ['email' => 'owner@gym.test', 'ip' => '203.0.113.9'],
        ];

        foreach (range(1, 3) as $attempt) {
            $this->postJson(SecurityAlertService::FORWARD_PATH, $payload)
                ->assertOk()
                ->assertJsonPath('enabled', true);
        }

        $this->assertCount(1, app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());
    }

    #[Test]
    public function admin_node_sends_only_plain_short_context_and_names_the_node_itself(): void
    {
        $this->actAsAdminNodeWithArrayMailer();
        Setting::set('security.alerts.notify_role_changes', true, 'boolean');
        Setting::set('security.alerts.webhook_url', 'https://hooks.platform.test/security');
        Http::fake(['https://hooks.platform.test/*' => Http::response([], 200)]);

        app()->instance('cluster_caller', new ServerNode([
            'uuid' => 'client-node-uuid',
            'name' => 'London 2',
            'url' => 'https://client.example',
        ]));

        $this->postJson(SecurityAlertService::FORWARD_PATH, [
            'event' => 'security.role_changed',
            'title' => 'User role changed: coach@gym.test',
            'context' => [
                'user' => 'coach@gym.test',
                'new_role' => str_repeat('x', 600),
                'nested' => ['a' => 'b'],
                'node' => 'Admin Node',
            ],
        ])->assertOk()->assertJsonPath('enabled', true);

        Http::assertSentCount(1);
        Http::assertSent(function (HttpClientRequest $request): bool {
            $context = $request->data()['context'] ?? null;

            return $request->url() === 'https://hooks.platform.test/security'
                && $context === [
                    'user' => 'coach@gym.test',
                    'new_role' => str_repeat('x', 500),
                    'node' => 'London 2',
                ];
        });

        // With no signed-in node to name, a "node" the sender made up is
        // dropped rather than passed on.
        app()->forgetInstance('cluster_caller');
        $this->postJson(SecurityAlertService::FORWARD_PATH, [
            'event' => 'security.role_changed',
            'title' => 'User role changed: desk@gym.test',
            'context' => ['user' => 'desk@gym.test', 'node' => 'Admin Node'],
        ])->assertOk();

        Http::assertSentCount(2);
        Http::assertSent(fn (HttpClientRequest $request): bool => ($request->data()['context'] ?? null) === ['user' => 'desk@gym.test']);
    }

    private function useClientRelayMailer(): void
    {
        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'no-reply@example.com');
        app(MailManager::class)->forgetMailers();
    }

    private function runOneQueuedJob(): void
    {
        try {
            app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(maxTries: 5));
        } catch (\Throwable) {
            // The worker reports job errors; the queue tables tell the story.
        }
    }

    private function actAsAdminNodeWithArrayMailer(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'array');
        app(MailManager::class)->forgetMailers();

        $this->withoutMiddleware(ValidateInternalApiRequest::class);
    }

    private function actAsClientNode(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');

        foreach ([['client-node-uuid', 'https://client.example', false], ['admin-node-uuid', 'https://admin.example', true]] as [$uuid, $url, $isAdmin]) {
            ServerNode::query()->create([
                'uuid' => $uuid,
                'name' => $isAdmin ? 'Admin Node' : 'Client Node',
                'url' => $url,
                'region' => 'lon1',
                'api_token_hash' => bcrypt('node-token'),
                'api_token_encrypted' => encrypt('node-token'),
                'is_admin_node' => $isAdmin,
                'is_default_assignment' => false,
                'status' => 'active',
                'health_status' => 'healthy',
            ]);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function relayPayload(?string $sourceClass = null): array
    {
        return [
            'envelope' => [
                'sender' => 'relay-sender@example.com',
                'recipients' => ['member@example.com'],
            ],
            'message' => [
                'subject' => 'Spring offer',
                'to' => [['email' => 'member@example.com', 'name' => null]],
                'html_body' => '<p>Hello</p>',
            ],
            'context' => [
                'source_class' => $sourceClass,
                'bulk' => false,
            ],
        ];
    }
}
