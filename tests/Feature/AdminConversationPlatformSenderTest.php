<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ReachConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * Email a software admin writes from the platform inbox goes out from the
 * platform, even when the person written to owns a gym with its own mailbox.
 */
class AdminConversationPlatformSenderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'platform@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');
        app(MailManager::class)->forgetMailers();
    }

    #[Test]
    public function an_inbox_reply_to_a_gym_owner_comes_from_the_platform(): void
    {
        $owner = $this->ownerWithGymMailbox();
        $conversation = $this->platformConversationWith($owner);

        $this->actingAs(User::factory()->softwareAdmin()->create())
            ->postJson('/api/admin/conversations/'.$conversation->id.'/reply', [
                'body' => 'We have fixed your card reader.',
                'internal_note' => false,
            ])
            ->assertOk();

        $this->assertFromThePlatform($this->onlySentEmail());
    }

    #[Test]
    public function a_new_inbox_email_to_a_gym_owner_comes_from_the_platform(): void
    {
        $owner = $this->ownerWithGymMailbox();

        $this->actingAs(User::factory()->softwareAdmin()->create())
            ->postJson('/api/admin/conversations/send', [
                'to' => [$owner->email],
                'subject' => 'Your card reader',
                'body' => 'We have fixed your card reader.',
            ])
            ->assertCreated();

        $this->assertFromThePlatform($this->onlySentEmail());
    }

    #[Test]
    public function a_reach_inbox_reply_to_a_gym_owner_comes_from_the_platform(): void
    {
        $owner = $this->ownerWithGymMailbox();
        $conversation = $this->platformConversationWith($owner);

        $this->actingAs(User::factory()->softwareAdmin()->create())
            ->post(route('admin.reach.conversations.reply', $conversation), [
                'body' => 'We have fixed your card reader.',
            ])
            ->assertRedirect();

        $this->assertFromThePlatform($this->onlySentEmail());
    }

    private function assertFromThePlatform(Email $email): void
    {
        $this->assertSame('platform@gyms.software', $email->getFrom()[0]->getAddress());
        $this->assertSame('Gyms Software', $email->getFrom()[0]->getName());

        $replyTo = array_map(fn ($address): string => $address->getAddress(), $email->getReplyTo());
        $this->assertNotContains('ownergym@gyms.software', $replyTo);
    }

    /**
     * A gym owner whose gym has its own provisioned mailbox, as onboarding
     * sets up.
     */
    private function ownerWithGymMailbox(): User
    {
        $gym = Gym::factory()->create([
            'name' => 'Owner Gym',
            'settings' => [
                'mail' => [
                    'managed_sender' => [
                        'status' => 'provisioned',
                        'address' => 'ownergym@gyms.software',
                    ],
                ],
            ],
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@ownergym.test',
            'email_verified_at' => now(),
        ]);
    }

    private function platformConversationWith(User $owner): ReachConversation
    {
        return ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'support@gyms.software',
            'external_email' => $owner->email,
            'external_name' => 'Owner Gym',
            'subject' => 'Card reader offline',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'is_read' => false,
            'last_message_at' => now()->subMinutes(5),
        ]);
    }

    private function onlySentEmail(): Email
    {
        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        /** @var \Symfony\Component\Mailer\SentMessage $sent */
        $sent = $messages->first();

        return $sent->getOriginalMessage();
    }
}
