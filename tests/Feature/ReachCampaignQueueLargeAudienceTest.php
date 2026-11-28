<?php

namespace Tests\Feature;

use App\Jobs\SendReachEmailCampaignRecipientJob;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Queueing a campaign used to run three statements for every member inside
 * the web request, under the normal time limit. A big audience could be cut
 * off part-way: the campaign stayed "queued", could not be queued again, and
 * the rest of the audience never got the email.
 */
class ReachCampaignQueueLargeAudienceTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private string $timeLimitBefore;

    private int $ignoreAbortBefore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->timeLimitBefore = (string) ini_get('max_execution_time');
        $this->ignoreAbortBefore = (int) ignore_user_abort();

        $package = GymPackage::query()->create([
            'code' => 'reach-large-audience',
            'name' => 'Reach Large Audience',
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

    protected function tearDown(): void
    {
        ini_set('max_execution_time', $this->timeLimitBefore);
        ignore_user_abort((bool) $this->ignoreAbortBefore);

        parent::tearDown();
    }

    private function member(string $email): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_MEMBER,
            'email' => $email,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function campaign(): ReachEmailCampaign
    {
        return ReachEmailCampaign::query()->withoutGlobalScopes()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Holiday opening hours',
            'segment_key' => 'all_members',
            'subject' => 'Holiday opening hours',
            'html' => '<p>We close at 4pm on Friday.</p>',
            'is_marketing' => false,
            'status' => 'draft',
            'created_by_user_id' => $this->owner->id,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function statementsStarting(string $prefix): array
    {
        return collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql): bool => str_starts_with(strtolower(ltrim($sql)), strtolower($prefix)))
            ->values()
            ->all();
    }

    #[Test]
    public function recipients_and_send_jobs_are_added_a_chunk_at_a_time_not_one_member_at_a_time(): void
    {
        config(['queue.default' => 'database']);

        $members = [];
        for ($i = 1; $i <= 12; $i++) {
            $members[] = $this->member("member{$i}@example.test");
        }

        $campaign = $this->campaign();

        DB::enableQueryLog();

        $this->actingAs($this->owner)
            ->post(route('reach.campaigns.queue', $campaign))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Campaign queued. Dispatched 12 email jobs.');

        DB::disableQueryLog();

        $this->assertCount(1, $this->statementsStarting('insert ignore into `reach_email_campaign_recipients`'));
        $this->assertCount(0, $this->statementsStarting('insert into `reach_email_campaign_recipients`'));
        $this->assertCount(1, $this->statementsStarting('select * from `reach_email_campaign_recipients`'));
        $this->assertCount(1, $this->statementsStarting('insert into `jobs`'));

        $recipients = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScopes()
            ->where('reach_email_campaign_id', $campaign->id)
            ->orderBy('user_id')
            ->get();

        $this->assertSame(
            collect($members)->pluck('id')->all(),
            $recipients->pluck('user_id')->map(fn ($id) => (int) $id)->all()
        );
        $this->assertSame(['pending'], $recipients->pluck('status')->unique()->values()->all());
        $this->assertSame((int) $this->gym->id, (int) $recipients->first()->gym_id);
        $this->assertSame('member1@example.test', $recipients->first()->email);
        $this->assertNotNull($recipients->first()->created_at);

        // One job per recipient, on the email queue, carrying the gym so the
        // worker opens the right gym before it sends.
        $jobs = DB::table('jobs')->orderBy('id')->get();
        $this->assertCount(12, $jobs);
        $this->assertSame(['gym-emails'], $jobs->pluck('queue')->unique()->values()->all());

        $recipientIdsInJobs = [];
        foreach ($jobs as $job) {
            $payload = json_decode($job->payload, true);
            $this->assertSame(SendReachEmailCampaignRecipientJob::class, $payload['displayName']);
            $this->assertSame((int) $this->gym->id, (int) $payload['gym_id']);

            $command = unserialize($payload['data']['command']);
            $this->assertSame((int) $this->gym->id, $command->gymId);
            $recipientIdsInJobs[] = $command->recipientId;
        }

        sort($recipientIdsInJobs);
        $this->assertSame(
            $recipients->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
            $recipientIdsInJobs
        );

        $this->assertSame('queued', $campaign->fresh()->status);
    }

    #[Test]
    public function a_recipient_already_on_the_campaign_is_kept_and_not_sent_twice(): void
    {
        Queue::fake();

        $alreadySent = $this->member('new-address@example.test');
        $waiting = $this->member('waiting@example.test');
        $new = $this->member('new@example.test');

        $campaign = $this->campaign();

        $sentRow = ReachEmailCampaignRecipient::query()->withoutGlobalScopes()->create([
            'gym_id' => $this->gym->id,
            'reach_email_campaign_id' => $campaign->id,
            'user_id' => $alreadySent->id,
            'email' => 'old-address@example.test',
            'status' => 'sent',
            'sent_at' => now()->subDay(),
        ]);
        $waitingRow = ReachEmailCampaignRecipient::query()->withoutGlobalScopes()->create([
            'gym_id' => $this->gym->id,
            'reach_email_campaign_id' => $campaign->id,
            'user_id' => $waiting->id,
            'email' => 'waiting@example.test',
            'status' => 'pending',
        ]);

        $this->actingAs($this->owner)
            ->post(route('reach.campaigns.queue', $campaign))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Campaign queued. Dispatched 2 email jobs.');

        $this->assertSame(3, ReachEmailCampaignRecipient::query()
            ->withoutGlobalScopes()
            ->where('reach_email_campaign_id', $campaign->id)
            ->count());

        // The member's address is brought up to date, but they are not sent
        // the same campaign again.
        $sentRow->refresh();
        $this->assertSame('sent', $sentRow->status);
        $this->assertSame('new-address@example.test', $sentRow->email);

        $newRow = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScopes()
            ->where('reach_email_campaign_id', $campaign->id)
            ->where('user_id', $new->id)
            ->sole();

        Queue::assertPushed(SendReachEmailCampaignRecipientJob::class, 2);
        Queue::assertPushedOn('gym-emails', SendReachEmailCampaignRecipientJob::class);
        Queue::assertPushed(
            SendReachEmailCampaignRecipientJob::class,
            fn (SendReachEmailCampaignRecipientJob $job): bool => $job->recipientId === (int) $waitingRow->id
        );
        Queue::assertPushed(
            SendReachEmailCampaignRecipientJob::class,
            fn (SendReachEmailCampaignRecipientJob $job): bool => $job->recipientId === (int) $newRow->id
        );
        Queue::assertNotPushed(
            SendReachEmailCampaignRecipientJob::class,
            fn (SendReachEmailCampaignRecipientJob $job): bool => $job->recipientId === (int) $sentRow->id
        );
    }

    #[Test]
    public function queueing_is_not_cut_off_by_the_time_limit_or_by_the_browser_giving_up(): void
    {
        Queue::fake();

        $this->member('member@example.test');
        $campaign = $this->campaign();

        ini_set('max_execution_time', '600');
        ignore_user_abort(false);

        $this->actingAs($this->owner)
            ->post(route('reach.campaigns.queue', $campaign))
            ->assertSessionHasNoErrors();

        $this->assertSame('0', (string) ini_get('max_execution_time'));
        $this->assertSame(1, (int) ignore_user_abort());
    }
}
