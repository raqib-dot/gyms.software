<?php

namespace Tests\Feature;

use App\Jobs\SendReachEmailCampaignRecipientJob;
use App\Mail\ReachCampaignMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReachCampaignMarketingConsentTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'reach-consent',
            'name' => 'Reach Consent',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['reach_enabled' => true, 'reach' => true],
        ]);

        $this->gym = Gym::factory()->create(['gym_package_id' => $package->id]);

        $this->owner = User::factory()->gymOwner()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function member(string $email, ?array $preferences): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_MEMBER,
            'email' => $email,
            'is_active' => true,
            'email_verified_at' => now(),
            'notification_preferences' => $preferences,
        ]);
    }

    private function campaign(bool $marketing): ReachEmailCampaign
    {
        return ReachEmailCampaign::query()->withoutGlobalScopes()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Spring offer',
            'segment_key' => 'all_members',
            'subject' => 'Spring offer',
            'html' => '<p>Half price PT this week</p>',
            'is_marketing' => $marketing,
            'status' => 'draft',
            'created_by_user_id' => $this->owner->id,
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

    /**
     * Rule: a marketing campaign needs a recorded yes. No recorded choice
     * counts as no, which is also what the member portal shows them.
     */
    #[Test]
    public function a_marketing_campaign_only_goes_to_members_who_said_yes_to_marketing(): void
    {
        Queue::fake();

        $this->member('opted-in@example.test', ['marketing_opt_in' => true]);
        $this->member('opted-in-as-string@example.test', ['marketing_opt_in' => '1']);
        $this->member('opted-out@example.test', ['marketing_opt_in' => false, 'transactional_opt_in' => true]);
        $this->member('never-asked@example.test', null);
        $this->member('only-account-email@example.test', ['transactional_opt_in' => true]);

        $campaign = $this->campaign(true);

        $this->actingAs($this->owner)
            ->post(route('reach.campaigns.queue', $campaign))
            ->assertSessionHasNoErrors();

        $this->assertSame(
            ['opted-in-as-string@example.test', 'opted-in@example.test'],
            $this->queuedEmails($campaign)
        );
        Queue::assertPushed(SendReachEmailCampaignRecipientJob::class, 2);
    }

    #[Test]
    public function a_member_who_turns_marketing_off_after_queueing_is_not_sent_the_campaign(): void
    {
        Queue::fake();
        Mail::fake();

        $changedMind = $this->member('changed-mind@example.test', ['marketing_opt_in' => true]);
        $this->member('still-in@example.test', ['marketing_opt_in' => true]);

        $campaign = $this->campaign(true);

        $this->actingAs($this->owner)
            ->post(route('reach.campaigns.queue', $campaign))
            ->assertSessionHasNoErrors();

        // They switch marketing off while the campaign waits in the queue.
        $changedMind->forceFill(['notification_preferences' => ['marketing_opt_in' => false]])->save();

        $recipients = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScopes()
            ->where('reach_email_campaign_id', $campaign->id)
            ->get()
            ->keyBy('email');

        foreach ($recipients as $recipient) {
            (new SendReachEmailCampaignRecipientJob($this->gym->id, $recipient->id))->handle();
        }
        TenantContext::clearCurrentGym();

        Mail::assertSent(ReachCampaignMail::class, 1);
        Mail::assertSent(ReachCampaignMail::class, fn (ReachCampaignMail $mail) => $mail->hasTo('still-in@example.test'));
        Mail::assertNotSent(ReachCampaignMail::class, fn (ReachCampaignMail $mail) => $mail->hasTo('changed-mind@example.test'));

        $this->assertSame('skipped', $recipients['changed-mind@example.test']->fresh()->status);
        $this->assertSame('sent', $recipients['still-in@example.test']->fresh()->status);
        $this->assertSame('sent', ReachEmailCampaign::query()->withoutGlobalScopes()->find($campaign->id)->status);

        // The owner sees why only one of two went out.
        $this->actingAs($this->owner)
            ->get(route('reach.campaigns.edit', $campaign))
            ->assertOk()
            ->assertSeeText('Sent: 1')
            ->assertSeeText('Not sent (marketing emails off): 1');
    }

    #[Test]
    public function a_non_marketing_announcement_is_sent_whatever_the_marketing_choice(): void
    {
        Queue::fake();
        Mail::fake();

        $this->member('opted-out@example.test', ['marketing_opt_in' => false]);
        $campaign = $this->campaign(false);

        $this->actingAs($this->owner)
            ->post(route('reach.campaigns.queue', $campaign))
            ->assertSessionHasNoErrors();

        $recipient = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScopes()
            ->where('reach_email_campaign_id', $campaign->id)
            ->sole();

        (new SendReachEmailCampaignRecipientJob($this->gym->id, $recipient->id))->handle();
        TenantContext::clearCurrentGym();

        Mail::assertSent(ReachCampaignMail::class, 1);
        $this->assertSame('sent', $recipient->fresh()->status);
    }

    #[Test]
    public function a_non_marketing_announcement_still_reaches_members_who_turned_marketing_off(): void
    {
        Queue::fake();

        $this->member('opted-in@example.test', ['marketing_opt_in' => true]);
        $this->member('opted-out@example.test', ['marketing_opt_in' => false]);

        $campaign = $this->campaign(false);

        $this->actingAs($this->owner)
            ->post(route('reach.campaigns.queue', $campaign))
            ->assertSessionHasNoErrors();

        $this->assertSame(
            ['opted-in@example.test', 'opted-out@example.test'],
            $this->queuedEmails($campaign)
        );
    }

    #[Test]
    public function queueing_fails_cleanly_when_every_member_has_opted_out(): void
    {
        Queue::fake();

        $this->member('opted-out@example.test', ['marketing_opt_in' => false]);
        $this->member('never-asked@example.test', null);

        $campaign = $this->campaign(true);

        $this->actingAs($this->owner)
            ->post(route('reach.campaigns.queue', $campaign))
            ->assertSessionHasErrors([
                'campaign' => 'No members in this audience can get this email. A marketing message only goes to members who said yes to marketing emails.',
            ]);

        $this->assertSame([], $this->queuedEmails($campaign));
        $this->assertSame('draft', $campaign->fresh()->status);
        Queue::assertNothingPushed();
    }
}
