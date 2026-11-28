<?php

namespace Tests\Feature;

use App\Http\Controllers\Webhooks\StripeWebhookController;
use App\Models\ClusterSyncJob;
use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The two data repairs shipped with the sync queue fixes: Stripe events the
 * admin node gave up passing on, and "[REDACTED]" saved on a client node as
 * an owner's password or a partner secret.
 */
class ClusterSyncRepairMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private const STRIPE_REQUEUE = '2026_09_27_163000_retry_stripe_events_the_admin_gave_up_passing_on.php';

    private const REDACTED_REPAIR = '2026_09_27_163100_clear_redacted_text_saved_as_owner_passwords_and_partner_secrets.php';

    #[Test]
    public function stripe_events_the_admin_gave_up_on_are_queued_again_once(): void
    {
        $gaveUp = $this->stripeJob(['status' => 'failed', 'attempts' => 25, 'max_attempts' => 25, 'next_attempt_at' => null], now()->subDays(3));
        $tooOld = $this->stripeJob(['status' => 'failed', 'attempts' => 25, 'max_attempts' => 25, 'next_attempt_at' => null], now()->subDays(40));
        $waiting = $this->stripeJob(['status' => 'retrying', 'attempts' => 7, 'max_attempts' => 25, 'next_attempt_at' => now()->addMinutes(10)], now()->subHours(2));
        $delivered = $this->stripeJob(['status' => 'delivered', 'attempts' => 1, 'max_attempts' => 1, 'next_attempt_at' => null], now()->subDay());
        $otherJob = $this->stripeJob(['event_type' => 'kiosk_app_releases_refresh', 'status' => 'failed', 'attempts' => 25, 'max_attempts' => 25, 'next_attempt_at' => null], now()->subDay());

        $this->runMigration(self::STRIPE_REQUEUE);

        $gaveUp->refresh();
        $this->assertSame(ClusterSyncJob::STATUS_PENDING, $gaveUp->status);
        $this->assertSame(StripeWebhookController::FORWARD_MAX_ATTEMPTS, (int) $gaveUp->max_attempts);
        $this->assertNotNull($gaveUp->next_attempt_at);
        $this->assertTrue($gaveUp->next_attempt_at->lessThanOrEqualTo(now()));

        $waiting->refresh();
        $this->assertSame(ClusterSyncJob::STATUS_RETRYING, $waiting->status);
        $this->assertSame(StripeWebhookController::FORWARD_MAX_ATTEMPTS, (int) $waiting->max_attempts);

        // Stripe no longer has events that old; delivered jobs and other
        // kinds of job are left alone.
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $tooOld->fresh()->status);
        $this->assertSame(25, (int) $tooOld->fresh()->max_attempts);
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, $delivered->fresh()->status);
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $otherJob->fresh()->status);
        $this->assertSame(25, (int) $otherJob->fresh()->max_attempts);

        // Running it again changes nothing.
        $before = $this->jobRows();
        $this->travel(1)->minutes();
        $this->runMigration(self::STRIPE_REQUEUE);
        $this->assertSame($before, $this->jobRows());
    }

    #[Test]
    public function an_event_stripe_is_about_to_drop_is_only_tried_while_stripe_still_has_it(): void
    {
        // Stripe keeps events for 30 days, so this one has two days left.
        $nearTheEnd = $this->stripeJob(['status' => 'failed', 'attempts' => 25, 'max_attempts' => 25, 'next_attempt_at' => null], now()->subDays(28));

        $this->runMigration(self::STRIPE_REQUEUE);

        $nearTheEnd->refresh();
        $this->assertSame(ClusterSyncJob::STATUS_PENDING, $nearTheEnd->status);
        $triesLeft = (int) $nearTheEnd->max_attempts - (int) $nearTheEnd->attempts;
        $this->assertGreaterThan(0, $triesLeft);
        $this->assertLessThan(StripeWebhookController::FORWARD_MAX_ATTEMPTS, (int) $nearTheEnd->max_attempts);
        // The queue waits 30 minutes between late tries: the last one still
        // falls inside the two days.
        $this->assertLessThanOrEqual(2 * 86400, $triesLeft * 1800);
        $this->assertGreaterThan(86400, $triesLeft * 1800);

        // Running it again does not give it the full week after all.
        $before = $this->jobRows();
        $this->travel(1)->minutes();
        $this->runMigration(self::STRIPE_REQUEUE);
        $this->assertSame($before, $this->jobRows());
    }

    #[Test]
    public function a_redacted_owner_password_is_replaced_and_their_sessions_end_on_a_client_node(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('session.driver', 'database');

        $gym = Gym::factory()->create();
        $locked = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $untouched = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        DB::table('users')->where('id', $locked->id)->update(['password' => Hash::make('[REDACTED]')]);
        DB::table('users')->where('id', $untouched->id)->update(['password' => Hash::make('OwnPassword123')]);
        $this->openSessionFor($locked);
        $this->openSessionFor($untouched);

        $this->runMigration(self::REDACTED_REPAIR);

        $lockedHash = (string) DB::table('users')->where('id', $locked->id)->value('password');
        $this->assertFalse(Hash::check('[REDACTED]', $lockedHash));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $locked->id)->count());

        $this->assertTrue(Hash::check('OwnPassword123', (string) DB::table('users')->where('id', $untouched->id)->value('password')));
        $this->assertSame(1, DB::table('sessions')->where('user_id', $untouched->id)->count());

        // Running it again changes nothing.
        $this->runMigration(self::REDACTED_REPAIR);
        $this->assertSame($lockedHash, (string) DB::table('users')->where('id', $locked->id)->value('password'));
    }

    #[Test]
    public function a_redacted_partner_secret_is_emptied_and_forgotten_on_a_client_node(): void
    {
        config()->set('cluster.node_role', 'client');

        Setting::set('services.stripe_connect.partner_client_secret', '[REDACTED]', 'encrypted');
        Setting::set('services.gocardless.webhook_secret', 'whsec_real_value', 'encrypted');
        // What a node had cached from reading the bad value.
        Cache::put('setting.services.stripe_connect.partner_client_secret', '[REDACTED]', 3600);

        $this->runMigration(self::REDACTED_REPAIR);

        $this->assertSame('', (string) DB::table('settings')->where('key', 'services.stripe_connect.partner_client_secret')->value('value'));
        $this->assertFalse(Cache::has('setting.services.stripe_connect.partner_client_secret'));
        $this->assertSame('whsec_real_value', Crypt::decryptString(
            (string) DB::table('settings')->where('key', 'services.gocardless.webhook_secret')->value('value')
        ));

        // Running it again changes nothing.
        $this->runMigration(self::REDACTED_REPAIR);
        $this->assertSame('', (string) DB::table('settings')->where('key', 'services.stripe_connect.partner_client_secret')->value('value'));
    }

    #[Test]
    public function the_admin_node_is_not_changed_by_the_redacted_repair(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        DB::table('users')->where('id', $owner->id)->update(['password' => Hash::make('[REDACTED]')]);
        Setting::set('services.mailcast.api_token', '[REDACTED]', 'encrypted');

        $this->runMigration(self::REDACTED_REPAIR);

        $this->assertTrue(Hash::check('[REDACTED]', (string) DB::table('users')->where('id', $owner->id)->value('password')));
        $this->assertSame('[REDACTED]', Crypt::decryptString(
            (string) DB::table('settings')->where('key', 'services.mailcast.api_token')->value('value')
        ));
    }

    private function runMigration(string $file): void
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/'.$file);
        $migration->up();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function stripeJob(array $attributes, \DateTimeInterface $createdAt): ClusterSyncJob
    {
        $job = ClusterSyncJob::query()->create(array_merge([
            'direction' => 'admin_to_client',
            'event_type' => 'stripe_platform_event',
            'idempotency_key' => (string) Str::uuid(),
            'target_kind' => ClusterSyncJob::TARGET_NODE,
            'target_node_uuid' => (string) Str::uuid(),
            'target_url' => 'https://europe-1.example.test',
            'method' => 'POST',
            'endpoint' => StripeWebhookController::FORWARD_ENDPOINT,
            'payload' => ['event_id' => 'evt_'.Str::random(8), 'gym_uuid' => (string) Str::uuid()],
            'last_error' => 'Connection error: timed out',
        ], $attributes));

        DB::table('cluster_sync_jobs')->where('id', $job->id)->update(['created_at' => $createdAt]);

        return $job->fresh();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function jobRows(): array
    {
        return DB::table('cluster_sync_jobs')
            ->orderBy('id')
            ->get(['id', 'status', 'attempts', 'max_attempts', 'next_attempt_at', 'updated_at'])
            ->map(fn ($row): array => (array) $row)
            ->all();
    }

    private function openSessionFor(User $user): void
    {
        DB::table('sessions')->insert([
            'id' => Str::random(40),
            'user_id' => $user->id,
            'ip_address' => '203.0.113.5',
            'user_agent' => 'Test',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => now()->timestamp,
        ]);
    }
}
