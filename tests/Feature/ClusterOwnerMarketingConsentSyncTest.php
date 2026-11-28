<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\ClusterUserDirectorySyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Platform marketing campaigns are queued on the admin node from its own copy
 * of each gym owner. The user directory sync from the gym's node did not
 * carry the marketing email choice, so an owner who turned marketing off on
 * their gym's node still got platform marketing.
 */
class ClusterOwnerMarketingConsentSyncTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $gymNode;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $admin = $this->node('admin-01', true, 'admin-token');
        $this->gymNode = $this->node('client-01', false, 'client-token');

        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);

        $this->gym = Gym::factory()->create(['server_node_id' => $this->gymNode->id]);
    }

    #[Test]
    public function an_opt_out_made_on_the_gyms_node_stops_the_platform_campaign(): void
    {
        Queue::fake();

        $owner = $this->owner('owner@example.test', [
            'marketing_opt_in' => true,
            'email_consent_collected_at' => '2026-05-01T09:00:00.000000Z',
            'email_consent_source' => 'registration_wizard',
        ]);
        $this->owner('still-yes@example.test', ['marketing_opt_in' => true], Gym::factory()->create());

        // The owner turns marketing off in their profile on the gym's node.
        $this->syncFromGymNode($owner, [
            'marketing_opt_in' => false,
            'email_consent_collected_at' => '2026-09-20T10:00:00.000000Z',
            'email_consent_source' => 'profile_update',
            'transactional_opt_in' => true,
        ])->assertOk();

        $owner->refresh();
        $this->assertFalse($owner->notification_preferences['marketing_opt_in']);
        $this->assertSame('profile_update', $owner->notification_preferences['email_consent_source']);

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
        $campaign = ReachEmailCampaign::query()->withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'name' => 'Autumn offer',
            'segment_key' => 'all_gym_owners',
            'subject' => 'Autumn offer',
            'html' => '<p>Two months of SMS credit free</p>',
            'is_marketing' => true,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.reach.campaigns.queue', $campaign->uuid))
            ->assertSessionHasNoErrors();

        $this->assertSame(
            ['still-yes@example.test'],
            ReachEmailCampaignRecipient::query()
                ->withoutGlobalScopes()
                ->where('reach_email_campaign_id', $campaign->id)
                ->pluck('email')
                ->all()
        );
    }

    #[Test]
    public function an_older_choice_from_the_gyms_node_does_not_undo_a_later_one_on_the_admin_node(): void
    {
        $owner = $this->owner('owner@example.test', [
            'marketing_opt_in' => false,
            'email_consent_collected_at' => '2026-09-20T10:00:00.000000Z',
            'email_consent_source' => 'admin_user_update',
        ]);

        $this->syncFromGymNode($owner, [
            'marketing_opt_in' => true,
            'email_consent_collected_at' => '2026-05-01T09:00:00.000000Z',
            'email_consent_source' => 'registration_wizard',
        ])->assertOk();

        $this->assertFalse($owner->refresh()->notification_preferences['marketing_opt_in']);
    }

    #[Test]
    public function a_sync_without_a_marketing_choice_leaves_the_admin_copy_alone(): void
    {
        $owner = $this->owner('owner@example.test', ['marketing_opt_in' => false]);

        // A node on older code sends no marketing fields at all.
        $payload = app(ClusterUserDirectorySyncService::class)->buildDirectoryPayload($owner->loadMissing('gym'));
        unset($payload['marketing_opt_in'], $payload['email_consent_collected_at'], $payload['email_consent_source']);
        $this->signedPost('/api/internal/users/directory/upsert', $payload)->assertOk();

        $this->assertFalse($owner->refresh()->notification_preferences['marketing_opt_in']);

        // An owner never asked on the gym's node does not wipe a recorded choice.
        $this->syncFromGymNode($owner, null)->assertOk();

        $this->assertFalse($owner->refresh()->notification_preferences['marketing_opt_in']);
    }

    #[Test]
    public function an_opt_out_still_lands_when_the_gyms_node_names_an_approver_the_admin_node_does_not_have(): void
    {
        $approver = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $owner = $this->owner('owner@example.test', ['marketing_opt_in' => true]);
        $owner->forceFill(['approved_by' => $approver->id])->save();

        // On the gym's node the account was approved by someone who has no
        // account on the admin node.
        $copyOnGymNode = $owner->replicate();
        $copyOnGymNode->uuid = $owner->uuid;
        $copyOnGymNode->approved_by = (int) User::query()->max('id') + 1000;
        $copyOnGymNode->notification_preferences = [
            'marketing_opt_in' => false,
            'email_consent_collected_at' => '2026-09-20T10:00:00.000000Z',
            'email_consent_source' => 'profile_update',
        ];
        $copyOnGymNode->setRelation('gym', $this->gym);

        $this->signedPost(
            '/api/internal/users/directory/upsert',
            app(ClusterUserDirectorySyncService::class)->buildDirectoryPayload($copyOnGymNode),
        )->assertOk();

        $owner->refresh();
        $this->assertFalse($owner->notification_preferences['marketing_opt_in']);
        // The admin node keeps its own record of who approved the account.
        $this->assertSame((int) $approver->id, (int) $owner->approved_by);
    }

    /**
     * Send the owner's account from the gym's node, as its copy of the
     * account would build it with these notification preferences.
     *
     * @param  array<string,mixed>|null  $preferencesOnGymNode
     */
    private function syncFromGymNode(User $owner, ?array $preferencesOnGymNode): TestResponse
    {
        $copyOnGymNode = $owner->replicate();
        $copyOnGymNode->uuid = $owner->uuid;
        $copyOnGymNode->notification_preferences = $preferencesOnGymNode;
        $copyOnGymNode->setRelation('gym', $this->gym);

        return $this->signedPost(
            '/api/internal/users/directory/upsert',
            app(ClusterUserDirectorySyncService::class)->buildDirectoryPayload($copyOnGymNode),
        );
    }

    /**
     * @param  array<string,mixed>|null  $preferences
     */
    private function owner(string $email, ?array $preferences, ?Gym $gym = null): User
    {
        return User::factory()->gymOwner()->create([
            'gym_id' => ($gym ?? $this->gym)->id,
            'uuid' => (string) Str::uuid(),
            'email' => $email,
            'email_verified_at' => now(),
            'approved_at' => now(),
            'is_active' => true,
            'notification_preferences' => $preferences,
        ]);
    }

    private function node(string $name, bool $isAdmin, string $token): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://'.$name.'.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($token),
            'api_token_encrypted' => encrypt($token),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => $isAdmin,
        ]);
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function signedPost(string $path, array $data): TestResponse
    {
        $body = json_encode($data);
        $nonce = Str::random(32);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', implode('.', [
            'POST',
            $path,
            hash('sha256', $body),
            $timestamp,
            $nonce,
        ]), 'client-token');

        return $this->withHeaders([
            'X-Cluster-Node-Id' => (string) $this->gymNode->uuid,
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $signature,
        ])->postJson($path, $data);
    }
}
