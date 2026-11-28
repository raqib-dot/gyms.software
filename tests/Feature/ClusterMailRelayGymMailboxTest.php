<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Services\MailcowProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class ClusterMailRelayGymMailboxTest extends TestCase
{
    use RefreshDatabase;

    /** Records the SMTP settings the relay builds and sends through an array transport instead. */
    private MailManager $mailManager;

    /** @var array<int,array<string,mixed>> */
    public array $built = [];

    public bool $gymSmtpFails = false;

    private ServerNode $node;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'array');
        Setting::set('mail.mailcow.inbound.mx_host', 'mail.gyms.software');

        $test = $this;
        $this->mailManager = new class($this->app, $test) extends MailManager
        {
            public ?\Illuminate\Mail\Mailer $gymMailer = null;

            public function __construct($app, private readonly ClusterMailRelayGymMailboxTest $test)
            {
                parent::__construct($app);
            }

            public function build($config)
            {
                // Named mailers (the platform's array one) are built here too.
                if (($config['transport'] ?? null) !== 'smtp') {
                    return parent::build($config);
                }

                $this->test->built[] = $config;
                if ($this->test->gymSmtpFails) {
                    throw new TransportException('535 5.7.8 Authentication failed');
                }

                return $this->gymMailer = parent::build(['transport' => 'array']);
            }
        };
        $this->app->instance('mail.manager', $this->mailManager);
        $this->app->instance(MailManager::class, $this->mailManager);

        $this->node = $this->clientNode('europe-1');
        $this->app->instance('cluster_caller', $this->node);
    }

    private function clientNode(string $name): ServerNode
    {
        return ServerNode::query()->create([
            'name' => $name,
            'url' => "https://{$name}.example.test",
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);
    }

    private function provisionedGym(ServerNode $node): Gym
    {
        return Gym::factory()->create([
            'server_node_id' => $node->id,
            'custom_domain' => 'theirgym.com',
            'settings' => ['mailcow' => ['provisioning' => [
                'status' => 'provisioned',
                'domain' => 'theirgym.com',
                'reply_mailbox' => 'reply@theirgym.com',
            ]]],
        ]);
    }

    private function relayOtpFrom(string $sender)
    {
        return $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/mail/relay', [
                'envelope' => ['sender' => $sender, 'recipients' => ['member@example.com']],
                'message' => [
                    'subject' => 'Your verification code',
                    'from' => [['email' => $sender, 'name' => 'Their Gym']],
                    'to' => [['email' => 'member@example.com', 'name' => null]],
                    'text_body' => 'Your code is 123456',
                ],
            ]);
    }

    private function platformMessages()
    {
        return $this->mailManager->mailer('array')->getSymfonyTransport()->messages();
    }

    public function test_relay_sends_as_the_gym_reply_mailbox_for_the_node_hosting_it(): void
    {
        $gym = $this->provisionedGym($this->node);

        $this->relayOtpFrom('reply@theirgym.com')->assertOk()->assertJson(['success' => true]);

        $this->assertCount(1, $this->built);
        $this->assertSame('mail.gyms.software', $this->built[0]['host']);
        $this->assertSame(587, $this->built[0]['port']);
        $this->assertSame('reply@theirgym.com', $this->built[0]['username']);
        $this->assertSame(
            app(MailcowProvisioningService::class)->replyMailboxPassword((string) $gym->uuid, 'reply@theirgym.com'),
            $this->built[0]['password'],
        );

        $sent = $this->mailManager->gymMailer->getSymfonyTransport()->messages()->first();
        $this->assertSame('reply@theirgym.com', $sent->getEnvelope()->getSender()->getAddress());
        $this->assertSame('reply@theirgym.com', $sent->getOriginalMessage()->getFrom()[0]->getAddress());
        $this->assertCount(0, $this->platformMessages());
    }

    public function test_relay_keeps_the_platform_sender_for_a_gym_on_another_node(): void
    {
        $this->provisionedGym($this->clientNode('europe-2'));

        $this->relayOtpFrom('reply@theirgym.com')->assertOk();

        $this->assertSame([], $this->built);
        $this->assertCount(1, $this->platformMessages());
    }

    public function test_relay_falls_back_to_the_platform_sender_when_the_mailbox_login_fails(): void
    {
        config()->set('mail.mailers.array.username', 'noreply@gyms.software');
        $this->provisionedGym($this->node);
        $this->gymSmtpFails = true;

        $this->relayOtpFrom('reply@theirgym.com')->assertOk()->assertJson(['success' => true]);

        $this->assertCount(1, $this->built);
        $sent = $this->platformMessages()->first();
        $this->assertSame('noreply@gyms.software', $sent->getOriginalMessage()->getFrom()[0]->getAddress());
        $this->assertSame('reply@theirgym.com', $sent->getOriginalMessage()->getReplyTo()[0]->getAddress());
    }
}
