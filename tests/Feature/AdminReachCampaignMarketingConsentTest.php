<?php

namespace Tests\Feature;

use App\Jobs\SendReachEmailCampaignRecipientJob;
use App\Mail\ReachCampaignMail;
use App\Models\Gym;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\User;
use App\Services\AdminReachAudienceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Platform (admin) Reach campaigns ticked "Marketing message" follow the same
 * rule as gym campaigns: only gym owners who said yes to marketing email get
 * them. Before this, the admin path had no consent filter at all, so an owner
 * who had said no was queued for promotional email.
 */
class AdminReachCampaignMarketingConsentTest extends TestCase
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

    private function owner(string $email, ?array $preferences): User
    {
        $gym = Gym::factory()->create();

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => $email,
            'email_verified_at' => now(),
            'approved_at' => now(),
            'is_active' => true,
            'notification_preferences' => $preferences,
        ]);
    }

    private function campaign(bool $marketing, string $status = 'draft'): ReachEmailCampaign
    {
        return ReachEmailCampaign::query()->withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'name' => 'Autumn offer',
            'segment_key' => 'all_gym_owners',
            'subject' => 'Autumn offer',
            'html' => '<p>Two months of SMS credit free</p>',
            'is_marketing' => $marketing,
            'status' => $status,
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
    public function a_marketing_campaign_only_goes_to_gym_owners_who_said_yes_to_marketing(): void
    {
        Queue::fake();

        $admin = $this->softwareAdmin();
        $this->owner('opted-in@example.test', ['marketing_opt_in' => true]);
        $this->owner('opted-in-as-string@example.test', ['marketing_opt_in' => '1']);
        $this->owner('opted-out@example.test', ['marketing_opt_in' => false, 'transactional_opt_in' => true]);
        $this->owner('never-asked@example.test', null);

        $campaign = $this->campaign(true);

        $this->actingAs($admin)
            ->post(route('admin.reach.campaigns.queue', $campaign->uuid))
            ->assertSessionHasNoErrors();

        $this->assertSame(
            ['opted-in-as-string@example.test', 'opted-in@example.test'],
            $this->queuedEmails($campaign)
        );
        Queue::assertPushed(SendReachEmailCampaignRecipientJob::class, 2);
    }

    #[Test]
    public function an_announcement_still_reaches_owners_who_turned_marketing_off(): void
    {
        Queue::fake();

        $admin = $this->softwareAdmin();
        $this->owner('opted-in@example.test', ['marketing_opt_in' => true]);
        $this->owner('opted-out@example.test', ['marketing_opt_in' => false]);

        $campaign = $this->campaign(false);

        $this->actingAs($admin)
            ->post(route('admin.reach.campaigns.queue', $campaign->uuid))
            ->assertSessionHasNoErrors();

        $this->assertSame(
            ['opted-in@example.test', 'opted-out@example.test'],
            $this->queuedEmails($campaign)
        );
    }

    #[Test]
    public function queueing_fails_cleanly_when_no_owner_said_yes_to_marketing(): void
    {
        Queue::fake();

        $admin = $this->softwareAdmin();
        $this->owner('opted-out@example.test', ['marketing_opt_in' => false]);
        $this->owner('never-asked@example.test', null);

        $campaign = $this->campaign(true);

        $this->actingAs($admin)
            ->post(route('admin.reach.campaigns.queue', $campaign->uuid))
            ->assertSessionHasErrors([
                'campaign' => 'No gym owners in this audience can get this email. A marketing message only goes to owners who said yes to marketing emails.',
            ]);

        $this->assertSame([], $this->queuedEmails($campaign));
        $this->assertSame('draft', $campaign->fresh()->status);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function an_owner_who_turns_marketing_off_after_queueing_is_not_sent_the_campaign(): void
    {
        Queue::fake();
        Mail::fake();

        $admin = $this->softwareAdmin();
        $changedMind = $this->owner('changed-mind@example.test', ['marketing_opt_in' => true]);
        $this->owner('still-in@example.test', ['marketing_opt_in' => true]);

        $campaign = $this->campaign(true);

        $this->actingAs($admin)
            ->post(route('admin.reach.campaigns.queue', $campaign->uuid))
            ->assertSessionHasNoErrors();

        $changedMind->forceFill(['notification_preferences' => ['marketing_opt_in' => false]])->save();

        $recipients = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScopes()
            ->where('reach_email_campaign_id', $campaign->id)
            ->get()
            ->keyBy('email');

        foreach ($recipients as $recipient) {
            (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();
        }

        Mail::assertSent(ReachCampaignMail::class, 1);
        Mail::assertSent(ReachCampaignMail::class, fn (ReachCampaignMail $mail) => $mail->hasTo('still-in@example.test'));
        Mail::assertNotSent(ReachCampaignMail::class, fn (ReachCampaignMail $mail) => $mail->hasTo('changed-mind@example.test'));

        $this->assertSame('skipped', $recipients['changed-mind@example.test']->fresh()->status);
        $this->assertSame('sent', $recipients['still-in@example.test']->fresh()->status);
        $this->assertSame('sent', ReachEmailCampaign::query()->withoutGlobalScopes()->find($campaign->id)->status);
    }

    #[Test]
    public function the_audience_estimate_for_a_marketing_draft_counts_only_owners_who_said_yes(): void
    {
        $admin = $this->softwareAdmin();
        $this->owner('opted-in@example.test', ['marketing_opt_in' => true]);
        $this->owner('opted-out@example.test', ['marketing_opt_in' => false]);
        $this->owner('never-asked@example.test', null);

        $marketing = $this->campaign(true);
        $marketing->update(['name' => 'Promo draft']);
        $announcement = $this->campaign(false);
        $announcement->update(['name' => 'Announcement draft']);

        $rows = collect($this->actingAs($admin)
            ->getJson(route('admin.reach.campaigns.data'))
            ->assertOk()
            ->json('campaigns'))
            ->keyBy('name');

        $this->assertSame(1, $rows['Promo draft']['estimatedAudience']);
        $this->assertSame(3, $rows['Announcement draft']['estimatedAudience']);

        $resolver = app(AdminReachAudienceResolver::class);
        $this->assertSame(1, $resolver->countGymOwners('all_gym_owners', marketing: true));
        $this->assertSame(3, $resolver->countGymOwners('all_gym_owners'));
    }

    #[Test]
    public function skipped_recipients_are_counted_so_the_totals_add_up(): void
    {
        $admin = $this->softwareAdmin();
        $sentTo = $this->owner('opted-in@example.test', ['marketing_opt_in' => true]);
        $skipped = $this->owner('changed-mind@example.test', ['marketing_opt_in' => false]);

        $campaign = $this->campaign(true, 'sent');
        $campaign->update(['sent_at' => now(), 'queued_at' => now()]);

        foreach ([[$sentTo, 'sent'], [$skipped, 'skipped']] as [$owner, $status]) {
            ReachEmailCampaignRecipient::query()->withoutGlobalScope('gym')->create([
                'gym_id' => null,
                'reach_email_campaign_id' => $campaign->id,
                'user_id' => $owner->id,
                'email' => $owner->email,
                'status' => $status,
                'sent_at' => $status === 'sent' ? now() : null,
            ]);
        }

        $row = collect($this->actingAs($admin)
            ->getJson(route('admin.reach.campaigns.data'))
            ->assertOk()
            ->json('campaigns'))
            ->firstWhere('uuid', $campaign->uuid);

        $this->assertSame(2, $row['recipientsTotal']);
        $this->assertSame(1, $row['sentCount']);
        $this->assertSame(1, $row['skippedCount']);
        $this->assertSame(0, $row['failedCount']);
        $this->assertSame(0, $row['pendingCount']);
        // Rates are out of the emails actually attempted, so a skipped owner
        // does not drag the delivered rate down.
        $this->assertEquals(100, $row['deliveredPct']);
        $this->assertEquals(0, $row['failedPct']);

        $this->actingAs($admin)
            ->get(route('admin.reach.campaigns.edit', $campaign->uuid))
            ->assertOk()
            ->assertSeeText('Not sent (marketing emails off): 1');
    }
}
