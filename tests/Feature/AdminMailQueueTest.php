<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\BrandedResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminMailQueueTest extends TestCase
{
    use RefreshDatabase;

    private function seedQueueRows(Gym $gym): void
    {
        DB::table('jobs')->insert([
            'queue' => 'gym-emails',
            'payload' => json_encode([
                'displayName' => 'App\\Jobs\\SendReachEmailCampaignRecipientJob',
                'data' => [
                    'commandName' => 'App\\Jobs\\SendReachEmailCampaignRecipientJob',
                ],
            ], JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->subMinute()->timestamp,
        ]);

        DB::table('failed_jobs')->insert([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => 'Illuminate\\Notifications\\SendQueuedNotifications',
                'data' => [
                    'commandName' => 'Illuminate\\Notifications\\SendQueuedNotifications',
                ],
            ], JSON_THROW_ON_ERROR),
            'exception' => 'Mail transport failed',
            'failed_at' => now(),
        ]);

        EmailLog::query()->create([
            'gym_id' => $gym->id,
            'recipient_email' => 'pending@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Pending queue email',
            'status' => EmailLog::STATUS_PENDING,
        ]);
    }

    #[Test]
    public function software_admin_can_view_the_mail_queue_page(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'name' => 'Queue Test Gym',
        ]);

        $this->seedQueueRows($gym);

        $response = $this->actingAs($admin)->get(route('admin.mail-queue.index'));

        $response->assertOk();
        $response->assertSee('Mail Queue');
        $response->assertSee('admin-mail-queue-root');
        $response->assertSee('SendReachEmailCampaignRecipientJob');
        $response->assertSee('Pending queue email');
        $response->assertSee('Mail transport failed');
    }

    #[Test]
    public function data_endpoint_returns_the_queue_payload(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();

        $this->seedQueueRows($gym);

        $response = $this->actingAs($admin)->getJson(route('admin.mail-queue.data'));

        $response->assertOk();
        $response->assertJsonPath('stats.queued.value', 1);
        $response->assertJsonPath('stats.failed.value', 1);
        $response->assertJsonPath('stats.pendingLogs.value', 1);
        $response->assertJsonPath('jobs.0.name', 'SendReachEmailCampaignRecipientJob');
        $response->assertJsonPath('jobs.0.state', 'pending');
        $response->assertJsonPath('pendingLogs.rows.0.subject', 'Pending queue email');
        $response->assertJsonPath('failedJobs.rows.0.failureExcerpt', 'Mail transport failed');
        $response->assertJsonStructure([
            'urls', 'csrf', 'stats', 'health' => ['status', 'workers', 'sparkline'],
            'filters', 'options', 'jobs', 'jobsPagination',
        ]);
    }

    #[Test]
    public function admin_can_release_and_delete_a_queued_job(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();

        $this->seedQueueRows($gym);

        DB::table('jobs')->update(['available_at' => now()->addHour()->timestamp]);
        $jobId = (int) DB::table('jobs')->value('id');

        $this->actingAs($admin)
            ->postJson(route('admin.mail-queue.jobs.release', ['job' => $jobId]))
            ->assertOk();

        $this->assertLessThanOrEqual(
            now()->timestamp,
            (int) DB::table('jobs')->where('id', $jobId)->value('available_at')
        );

        $this->actingAs($admin)
            ->deleteJson(route('admin.mail-queue.jobs.delete', ['job' => $jobId]))
            ->assertOk();

        $this->assertSame(0, DB::table('jobs')->where('id', $jobId)->count());
    }

    #[Test]
    public function run_worker_is_rejected_while_queue_workers_are_paused(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        Setting::set('maintenance.queue.paused', true, 'boolean');

        $this->actingAs($admin)
            ->postJson(route('admin.mail-queue.run-worker'))
            ->assertStatus(409);
    }

    #[Test]
    public function run_worker_keeps_an_email_that_failed_to_send_for_a_later_retry(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('queue.default', 'database');

        // Stand in for a mail server that refuses the connection.
        Notification::extend('mail', fn () => new class
        {
            public function send(object $notifiable, object $notification): void
            {
                throw new \RuntimeException('Connection refused');
            }
        });

        $admin = User::factory()->softwareAdmin()->create();
        $member = User::factory()->create();
        $member->notify(new BrandedResetPasswordNotification('reset-token'));

        $this->assertSame(1, DB::table('jobs')->count());

        $this->actingAs($admin)
            ->postJson(route('admin.mail-queue.run-worker'))
            ->assertOk();

        // One try, then the job waits in the queue instead of using every
        // try within the same pass and landing in failed_jobs.
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $job = DB::table('jobs')->first();
        $this->assertNotNull($job);
        $this->assertSame(1, (int) $job->attempts);
        $this->assertNull($job->reserved_at);
        $this->assertGreaterThan(now()->timestamp, (int) $job->available_at);
    }

    #[Test]
    public function gym_owner_cannot_access_the_mail_queue_page(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner)
            ->get(route('admin.mail-queue.index'))
            ->assertForbidden();

        $this->actingAs($owner)
            ->getJson(route('admin.mail-queue.data'))
            ->assertForbidden();

        $this->actingAs($owner)
            ->postJson(route('admin.mail-queue.run-worker'))
            ->assertForbidden();
    }
}
