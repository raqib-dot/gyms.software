<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Queue send" on the campaign edit page used to post to the queue route on
 * its own, so the campaign went out as it was last saved. A subject, audience,
 * email or "Marketing message" tick changed on the page and not yet saved was
 * dropped, and a campaign ticked as marketing on screen went to members who
 * never said yes. The button now submits the campaign form, which saves and
 * then queues.
 */
class ReachCampaignQueueSendsEditedCampaignTest extends TestCase
{
    use RefreshDatabase;

    private function gymWithReach(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'reach-queue-edited',
            'name' => 'Reach Queue Edited',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['reach_enabled' => true, 'reach' => true],
        ]);

        return Gym::factory()->create(['gym_package_id' => $package->id]);
    }

    private function gymOwner(Gym $gym, string $email, ?array $preferences = null): User
    {
        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => $email,
            'email_verified_at' => now(),
            'approved_at' => now(),
            'is_active' => true,
            'notification_preferences' => $preferences,
        ]);
    }

    private function member(Gym $gym, string $email, ?array $preferences): User
    {
        return User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_MEMBER,
            'email' => $email,
            'is_active' => true,
            'email_verified_at' => now(),
            'notification_preferences' => $preferences,
        ]);
    }

    private function softwareAdmin(): User
    {
        config()->set('cluster.node_role', 'admin');

        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function savedDraft(?int $gymId, string $segment, ?int $createdBy = null): ReachEmailCampaign
    {
        return ReachEmailCampaign::query()->withoutGlobalScopes()->create([
            'gym_id' => $gymId,
            'name' => 'New campaign',
            'segment_key' => $segment,
            'subject' => 'Your subject line',
            'html' => '<p>Starter email</p>',
            'is_marketing' => false,
            'status' => 'draft',
            'created_by_user_id' => $createdBy,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function queuedEmails(ReachEmailCampaign $campaign): array
    {
        return ReachEmailCampaignRecipient::query()
            ->withoutGlobalScopes()
            ->where('reach_email_campaign_id', $campaign->id)
            ->orderBy('email')
            ->pluck('email')
            ->all();
    }

    #[Test]
    public function queue_send_on_the_gym_edit_page_sends_what_is_on_screen(): void
    {
        Queue::fake();

        $gym = $this->gymWithReach();
        $owner = $this->gymOwner($gym, 'owner@example.test');
        $this->member($gym, 'said-yes@example.test', ['marketing_opt_in' => true]);
        $this->member($gym, 'never-asked@example.test', null);

        $campaign = $this->savedDraft($gym->id, 'all_members', $owner->id);

        $this->actingAs($owner)
            ->from(route('reach.campaigns.edit', $campaign))
            ->put(route('reach.campaigns.update', $campaign), [
                'name' => 'Spring offer',
                'segment_key' => 'all_members',
                'subject' => 'Half price PT this week',
                'html' => '<p>Half price PT this week</p>',
                'is_marketing' => '1',
                'save_and_queue' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('reach.campaigns.edit', $campaign));

        $campaign = ReachEmailCampaign::query()->withoutGlobalScopes()->findOrFail($campaign->id);

        $this->assertSame('queued', $campaign->status);
        $this->assertSame('Half price PT this week', $campaign->subject);
        $this->assertStringContainsString('Half price PT this week', (string) $campaign->html);
        $this->assertTrue((bool) $campaign->is_marketing);

        // The tick made on the page counts: only the member who said yes.
        $this->assertSame(['said-yes@example.test'], $this->queuedEmails($campaign));
    }

    #[Test]
    public function a_gym_campaign_that_fails_to_save_is_not_queued(): void
    {
        Queue::fake();

        $gym = $this->gymWithReach();
        $owner = $this->gymOwner($gym, 'owner@example.test');
        $this->member($gym, 'member@example.test', null);

        $campaign = $this->savedDraft($gym->id, 'all_members', $owner->id);

        $this->actingAs($owner)
            ->from(route('reach.campaigns.edit', $campaign))
            ->put(route('reach.campaigns.update', $campaign), [
                'name' => 'Spring offer',
                'segment_key' => 'all_members',
                'subject' => '',
                'html' => '<p>Half price PT this week</p>',
                'save_and_queue' => '1',
            ])
            ->assertSessionHasErrors('subject');

        $campaign = ReachEmailCampaign::query()->withoutGlobalScopes()->findOrFail($campaign->id);

        $this->assertSame('draft', $campaign->status);
        $this->assertSame([], $this->queuedEmails($campaign));
        Queue::assertNothingPushed();
    }

    #[Test]
    public function the_gym_edit_page_queue_button_submits_the_campaign_form(): void
    {
        $gym = $this->gymWithReach();
        $owner = $this->gymOwner($gym, 'owner@example.test');
        $campaign = $this->savedDraft($gym->id, 'all_members', $owner->id);

        $this->withoutVite()
            ->actingAs($owner)
            ->get(route('reach.campaigns.edit', $campaign))
            ->assertOk()
            ->assertSee('name="save_and_queue"', false)
            ->assertDontSee('action="'.route('reach.campaigns.queue', $campaign).'"', false);
    }

    #[Test]
    public function queue_send_on_the_platform_edit_page_sends_what_is_on_screen(): void
    {
        Queue::fake();

        $admin = $this->softwareAdmin();
        $this->gymOwner(Gym::factory()->create(), 'said-yes@example.test', ['marketing_opt_in' => true]);
        $this->gymOwner(Gym::factory()->create(), 'never-asked@example.test', null);

        $campaign = $this->savedDraft(null, 'all_gym_owners');

        $this->actingAs($admin)
            ->from(route('admin.reach.campaigns.edit', $campaign->uuid))
            ->put(route('admin.reach.campaigns.update', $campaign->uuid), [
                'name' => 'Autumn offer',
                'segment_key' => 'all_gym_owners',
                'subject' => 'Autumn offer for your gym',
                'html' => '<p>Autumn offer for your gym</p>',
                'is_marketing' => '1',
                'save_and_queue' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.reach.campaigns.edit', $campaign->uuid));

        $campaign = ReachEmailCampaign::query()->withoutGlobalScopes()->findOrFail($campaign->id);

        $this->assertSame('queued', $campaign->status);
        $this->assertSame('Autumn offer for your gym', $campaign->subject);
        $this->assertStringContainsString('Autumn offer for your gym', (string) $campaign->html);
        $this->assertTrue((bool) $campaign->is_marketing);
        $this->assertSame(['said-yes@example.test'], $this->queuedEmails($campaign));
    }

    #[Test]
    public function the_platform_edit_page_queue_button_submits_the_campaign_form(): void
    {
        $admin = $this->softwareAdmin();
        $campaign = $this->savedDraft(null, 'all_gym_owners');

        $this->withoutVite()
            ->actingAs($admin)
            ->get(route('admin.reach.campaigns.edit', $campaign->uuid))
            ->assertOk()
            ->assertSee('name="save_and_queue"', false)
            ->assertDontSee('action="'.route('admin.reach.campaigns.queue', $campaign->uuid).'"', false);
    }
}
