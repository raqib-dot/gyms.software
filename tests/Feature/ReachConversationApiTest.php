<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ReachConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReachConversationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_gym_owner_conversation_api_is_scoped_to_their_gym(): void
    {
        $gym = $this->gymWithReachPackage(['name' => 'Owner Gym']);
        $otherGym = $this->gymWithReachPackage(['name' => 'Other Gym']);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $visible = ReachConversation::query()->create([
            'gym_id' => $gym->id,
            'scope' => 'gym',
            'recipient_email' => 'reply@ownergym.test',
            'external_email' => 'member@ownergym.test',
            'external_name' => 'Owner Member',
            'subject' => 'Membership question',
            'preview' => 'Can I pause my membership?',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'is_read' => false,
            'last_message_at' => now(),
        ]);
        $visible->messages()->create([
            'gym_id' => $gym->id,
            'direction' => 'inbound',
            'kind' => 'message',
            'from_name' => 'Owner Member',
            'from_email' => 'member@ownergym.test',
            'to_addresses' => [['email' => 'reply@ownergym.test', 'name' => null]],
            'subject' => 'Membership question',
            'text_body' => 'Can I pause my membership?',
            'occurred_at' => now(),
        ]);

        $hiddenGymConversation = ReachConversation::query()->create([
            'gym_id' => $otherGym->id,
            'scope' => 'gym',
            'recipient_email' => 'reply@othergym.test',
            'external_email' => 'member@othergym.test',
            'subject' => 'Other gym question',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'last_message_at' => now(),
        ]);

        ReachConversation::query()->create([
            'scope' => 'platform',
            'recipient_email' => 'platform@gyms.software',
            'external_email' => 'platform@example.test',
            'subject' => 'Platform only',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'last_message_at' => now(),
        ]);

        $this->actingAs($owner)->getJson('/api/reach/conversations?folder=inbox')
            ->assertOk()
            ->assertJsonPath('data.0.id', $visible->id)
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($owner)->getJson('/api/reach/conversations/'.$visible->id)
            ->assertOk()
            ->assertJsonPath('data.id', $visible->id)
            ->assertJsonPath('data.messages.0.body_text', 'Can I pause my membership?');

        $this->actingAs($owner)->getJson('/api/reach/conversations/'.$hiddenGymConversation->id)
            ->assertNotFound();

        $this->actingAs($owner)->getJson('/api/reach/conversations/metrics')
            ->assertOk()
            ->assertJsonPath('data.inbox_unread', 1)
            ->assertJsonPath('data.folder_counts.inbox', 1);
    }

    public function test_gym_owner_reply_stores_outbound_message_in_gym_scope(): void
    {
        Mail::fake();

        $gym = $this->gymWithReachPackage();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Owner Admin',
            'email' => 'owner@ownergym.test',
        ]);

        $conversation = ReachConversation::query()->create([
            'gym_id' => $gym->id,
            'scope' => 'gym',
            'recipient_email' => 'reply@ownergym.test',
            'external_email' => 'member@ownergym.test',
            'external_name' => 'Owner Member',
            'subject' => 'Membership question',
            'preview' => 'Can I pause my membership?',
            'folder' => 'inbox',
            'status' => 'open',
            'priority' => 'medium',
            'is_read' => false,
            'last_message_at' => now(),
        ]);

        $this->actingAs($owner)->postJson('/api/reach/conversations/'.$conversation->id.'/reply', [
            'body' => 'Yes, I have paused this for you.',
            'body_html' => '<p>Yes, I have paused this for you.</p>',
            'internal_note' => false,
            'attachments' => [],
        ])->assertOk()
            ->assertJsonPath('data.id', $conversation->id)
            ->assertJsonPath('data.messages.0.direction', 'outbound');

        $this->assertDatabaseHas('reach_conversation_messages', [
            'reach_conversation_id' => $conversation->id,
            'gym_id' => $gym->id,
            'direction' => 'outbound',
            'text_body' => 'Yes, I have paused this for you.',
        ]);
    }

    /**
     * @param  array<string,mixed>  $attributes
     */
    private function gymWithReachPackage(array $attributes = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'reach-enabled-'.uniqid(),
            'name' => 'Reach Enabled',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reach_enabled' => true,
                'reach' => true,
            ],
        ]);

        return Gym::factory()->subscribed()->create(array_merge([
            'gym_package_id' => $package->id,
        ], $attributes));
    }
}
