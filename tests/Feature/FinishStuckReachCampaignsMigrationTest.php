<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The deploy repair for Reach campaigns left on "queued" after their last
 * email failed.
 */
class FinishStuckReachCampaignsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_09_27_140500_finish_reach_campaigns_stuck_on_queued.php';

    #[Test]
    public function it_finishes_only_campaigns_with_nothing_left_to_send(): void
    {
        $gym = Gym::factory()->create();
        $lastUpdate = Carbon::parse('2026-09-20 10:15:00');

        $stuck = $this->campaign($gym, 'Stuck', now()->subDays(3));
        $this->recipient($stuck, 'sent', Carbon::parse('2026-09-20 10:00:00'));
        $this->recipient($stuck, 'failed', $lastUpdate);

        $stillSending = $this->campaign($gym, 'Still sending', now()->subDays(3));
        $this->recipient($stillSending, 'sent', $lastUpdate);
        $this->recipient($stillSending, 'pending', $lastUpdate);

        $recent = $this->campaign($gym, 'Queued an hour ago', now()->subHour());
        $this->recipient($recent, 'failed', now()->subMinutes(30));

        $noRecipients = $this->campaign($gym, 'No recipients yet', now()->subDays(3));

        $draft = $this->campaign($gym, 'Draft', null, status: 'draft');
        $this->recipient($draft, 'failed', $lastUpdate);

        $this->runMigration();

        $stuck = $this->fresh($stuck);
        $this->assertSame('sent', $stuck->status);
        $this->assertSame($lastUpdate->toDateTimeString(), $stuck->sent_at?->toDateTimeString());

        foreach ([$stillSending, $recent, $noRecipients] as $untouched) {
            $untouched = $this->fresh($untouched);
            $this->assertSame('queued', $untouched->status, $untouched->name);
            $this->assertNull($untouched->sent_at, $untouched->name);
        }

        $this->assertSame('draft', $this->fresh($draft)->status);
        $this->assertNull($this->fresh($draft)->sent_at);

        // No email is sent or queued again.
        $this->assertSame(1, ReachEmailCampaignRecipient::query()->withoutGlobalScopes()->where('status', 'pending')->count());

        // Running it again changes nothing.
        $this->runMigration();
        $this->assertSame($lastUpdate->toDateTimeString(), $this->fresh($stuck)->sent_at?->toDateTimeString());
        $this->assertSame('queued', $this->fresh($stillSending)->status);
    }

    #[Test]
    public function the_tenant_database_gets_the_same_repair(): void
    {
        // Gyms on their own database run database/migrations/tenant.
        $this->assertFileEquals(
            base_path('database/migrations/'.self::MIGRATION),
            base_path('database/migrations/tenant/'.self::MIGRATION),
        );
    }

    private function runMigration(): void
    {
        $migration = require base_path('database/migrations/'.self::MIGRATION);
        $migration->up();
    }

    private function campaign(Gym $gym, string $name, ?Carbon $queuedAt, string $status = 'queued'): ReachEmailCampaign
    {
        return ReachEmailCampaign::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $gym->id,
            'name' => $name,
            'segment_key' => 'all_members',
            'subject' => $name,
            'html' => '<p>Hello</p>',
            'status' => $status,
            'queued_at' => $queuedAt,
        ]);
    }

    private function recipient(ReachEmailCampaign $campaign, string $status, Carbon $updatedAt): void
    {
        $recipient = ReachEmailCampaignRecipient::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $campaign->gym_id,
            'reach_email_campaign_id' => $campaign->id,
            'email' => $status.'.'.uniqid().'@example.test',
            'status' => $status,
            'sent_at' => $status === 'sent' ? $updatedAt : null,
        ]);

        DB::table('reach_email_campaign_recipients')
            ->where('id', $recipient->id)
            ->update(['updated_at' => $updatedAt]);
    }

    private function fresh(ReachEmailCampaign $campaign): ReachEmailCampaign
    {
        return ReachEmailCampaign::query()->withoutGlobalScopes()->findOrFail($campaign->id);
    }
}
