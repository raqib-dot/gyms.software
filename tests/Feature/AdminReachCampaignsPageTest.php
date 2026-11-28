<?php

namespace Tests\Feature;

use App\Mail\ReachCampaignMail;
use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminReachCampaignsPageTest extends TestCase
{
    use RefreshDatabase;

    private function softwareAdmin(): User
    {
        config()->set('cluster.node_role', 'admin');

        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function makeCampaign(array $attributes = []): ReachEmailCampaign
    {
        return ReachEmailCampaign::withoutGlobalScope('gym')->create(array_merge([
            'gym_id' => null,
            'name' => 'Platform update',
            'segment_key' => 'all_gym_owners',
            'subject' => 'What changed this month',
            'html' => '<p>Hello</p>',
            'status' => 'draft',
        ], $attributes));
    }

    public function test_index_renders_island_with_real_campaign_rows(): void
    {
        $admin = $this->softwareAdmin();

        $sentCampaign = $this->makeCampaign([
            'name' => 'Q2 product update',
            'status' => 'sent',
            'is_marketing' => false,
            'sent_at' => now()->subDay(),
            'queued_at' => now()->subDay(),
        ]);

        ReachEmailCampaignRecipient::withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'reach_email_campaign_id' => $sentCampaign->id,
            'user_id' => $admin->id,
            'email' => 'owner@example.com',
            'status' => 'sent',
            'sent_at' => now()->subDay(),
        ]);

        $this->makeCampaign([
            'name' => 'Spring promo',
            'is_marketing' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.reach.campaigns.index'));

        $response->assertOk();
        $response->assertSee('admin-reach-campaigns-root');

        $payload = $response->viewData('reachCampaignsPayload');

        $this->assertSame(2, $payload['stats']['totalCampaigns']);
        $this->assertSame(1, $payload['stats']['emailsSent']);
        $this->assertSame(25, $payload['pagination']['perPage']);

        $sentRow = collect($payload['campaigns'])->firstWhere('name', 'Q2 product update');
        $this->assertNotNull($sentRow);
        $this->assertSame('announcement', $sentRow['type']);
        $this->assertSame('sent', $sentRow['status']);
        $this->assertSame(1, $sentRow['recipientsTotal']);
        $this->assertSame(1, $sentRow['sentCount']);
        $this->assertSame(100.0, $sentRow['deliveredPct']);
        $this->assertSame('All Gym Owners', $sentRow['audienceLabel']);

        $draftRow = collect($payload['campaigns'])->firstWhere('name', 'Spring promo');
        $this->assertNotNull($draftRow);
        $this->assertSame('promotional', $draftRow['type']);
        $this->assertSame(0, $draftRow['recipientsTotal']);
        $this->assertIsInt($draftRow['estimatedAudience']);
    }

    public function test_data_endpoint_filters_by_status_and_type(): void
    {
        $admin = $this->softwareAdmin();

        $this->makeCampaign(['name' => 'Draft announcement']);
        $this->makeCampaign([
            'name' => 'Sent promo',
            'status' => 'sent',
            'is_marketing' => true,
            'sent_at' => now(),
        ]);

        $response = $this->actingAs($admin)->getJson(
            route('admin.reach.campaigns.data', ['status' => 'sent', 'type' => 'promotional'])
        );

        $response->assertOk();
        $names = collect($response->json('campaigns'))->pluck('name');
        $this->assertSame(['Sent promo'], $names->all());
        $this->assertSame(1, $response->json('pagination.total'));

        $searchResponse = $this->actingAs($admin)->getJson(
            route('admin.reach.campaigns.data', ['search' => 'Draft'])
        );
        $this->assertSame(['Draft announcement'], collect($searchResponse->json('campaigns'))->pluck('name')->all());
    }

    public function test_data_endpoint_paginates_25_per_page(): void
    {
        $admin = $this->softwareAdmin();

        for ($i = 1; $i <= 30; $i++) {
            $this->makeCampaign(['name' => "Campaign {$i}"]);
        }

        $response = $this->actingAs($admin)->getJson(route('admin.reach.campaigns.data'));

        $response->assertOk();
        $this->assertCount(25, $response->json('campaigns'));
        $this->assertSame(30, $response->json('pagination.total'));
        $this->assertSame(2, $response->json('pagination.lastPage'));

        $pageTwo = $this->actingAs($admin)->getJson(route('admin.reach.campaigns.data', ['page' => 2]));
        $this->assertCount(5, $pageTwo->json('campaigns'));
    }

    public function test_draft_campaigns_can_be_deleted_but_sent_cannot(): void
    {
        $admin = $this->softwareAdmin();

        $draft = $this->makeCampaign(['name' => 'Old draft']);
        $sent = $this->makeCampaign(['name' => 'Already sent', 'status' => 'sent', 'sent_at' => now()]);

        $this->actingAs($admin)
            ->deleteJson(route('admin.reach.campaigns.destroy', $draft->uuid))
            ->assertOk();
        $this->assertSoftDeleted('reach_email_campaigns', ['id' => $draft->id]);

        $this->actingAs($admin)
            ->deleteJson(route('admin.reach.campaigns.destroy', $sent->uuid))
            ->assertStatus(422);
        $this->assertNull($sent->fresh()->deleted_at);
    }

    public function test_open_rate_leaves_out_gym_campaigns_relayed_from_client_nodes(): void
    {
        // A gym on a client node can email an owner who is also on a platform
        // list. That email arrives here through the relay, tagged with the
        // same mailable class, but it is the gym's campaign, not ours.
        $admin = $this->softwareAdmin();
        $campaign = $this->makeCampaign(['status' => 'sent', 'sent_at' => now()->subDay()]);

        ReachEmailCampaignRecipient::withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'reach_email_campaign_id' => $campaign->id,
            'user_id' => $admin->id,
            'email' => 'owner@example.com',
            'status' => 'sent',
            'sent_at' => now()->subDay(),
        ]);

        EmailLog::query()->create([
            'recipient_email' => 'owner@example.com',
            'recipient_type' => 'to',
            'email_type' => 'marketing',
            'subject' => 'What changed this month',
            'source_type' => EmailLog::SOURCE_MAILABLE,
            'source_class' => ReachCampaignMail::class,
            'status' => EmailLog::STATUS_OPENED,
            'sent_at' => now()->subDay(),
        ]);
        EmailLog::query()->create([
            'gym_id' => Gym::factory()->create()->id,
            'recipient_email' => 'owner@example.com',
            'recipient_type' => 'to',
            'email_type' => 'marketing',
            'subject' => 'Spring offer at our gym',
            'source_type' => EmailLog::SOURCE_RELAY,
            'source_class' => ReachCampaignMail::class,
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subDay(),
        ]);

        $payload = $this->actingAs($admin)
            ->get(route('admin.reach.campaigns.index'))
            ->assertOk()
            ->viewData('reachCampaignsPayload');

        $this->assertSame(100.0, $payload['stats']['openRate']);
    }
}
