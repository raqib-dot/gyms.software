<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Services\ReachConversationAliasService;
use App\Services\ReachConversationMailboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReachConversationMailboxServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_outbound_gym_thread_uses_byod_catch_all_reply_address_when_provisioned(): void
    {
        $gym = Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
            'settings' => [
                'mailcow' => [
                    'provisioning' => [
                        'status' => 'provisioned',
                        'domain' => 'theirgym.com',
                        'mode' => ReachConversationAliasService::MODE_CATCH_ALL_DOMAIN,
                    ],
                ],
            ],
        ]);

        $result = app(ReachConversationMailboxService::class)->startOutboundThread([
            'scope' => ReachConversationMailboxService::SCOPE_GYM,
            'gym_id' => $gym->id,
            'recipient_email' => 'member@example.net',
            'recipient_name' => 'Member Example',
            'subject' => 'Membership question',
            'text_body' => 'Hello.',
        ]);

        $this->assertStringEndsWith('@theirgym.com', $result['reply_to']);
        $this->assertSame($result['reply_to'], $result['conversation']->recipient_email);
        $this->assertSame(ReachConversationAliasService::MODE_CATCH_ALL_DOMAIN, $result['conversation']->inbound_mode);
        $this->assertSame('theirgym.com', $result['conversation']->inbound_domain);
    }
}
