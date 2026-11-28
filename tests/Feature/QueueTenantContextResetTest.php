<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Services\TenantContext;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Queue\Jobs\SyncJob;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A long-running queue worker handles jobs for many gyms in one PHP process.
 * A job without a gym (ProcessBilling, the dormancy sweep) must not run inside
 * whatever gym the previous job left behind.
 */
class QueueTenantContextResetTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clearCurrentGym();

        parent::tearDown();
    }

    #[Test]
    public function a_worker_job_without_a_gym_does_not_inherit_the_previous_jobs_gym(): void
    {
        $gymA = Gym::factory()->create(['timezone' => 'Asia/Tokyo']);
        $gymB = Gym::factory()->create();
        $membershipB = Membership::factory()->create(['gym_id' => $gymB->id, 'status' => 'active']);

        $baseTimezone = (string) config('app.timezone');

        // The worker ran a gym A job first (e.g. a queued email).
        event(new JobProcessing('database', $this->workerJob(['gym_id' => $gymA->id])));
        $this->assertSame($gymA->id, app('current_gym'));

        // Then it picks up ProcessBilling, which carries no gym.
        event(new JobProcessing('database', $this->workerJob([])));

        $this->assertFalse(app()->has('current_gym'));
        $this->assertSame([], TenantContext::tenantGymIds());
        $this->assertSame($baseTimezone, date_default_timezone_get());

        // ProcessBilling's per-gym query must still see gym B's memberships.
        $this->assertTrue(
            Membership::where('gym_id', $gymB->id)->whereKey($membershipB->id)->exists(),
            'Gym B memberships were hidden by gym A context left over from the previous job.'
        );
    }

    #[Test]
    public function a_worker_job_with_a_gym_still_runs_in_that_gym(): void
    {
        $gymA = Gym::factory()->create();
        $gymB = Gym::factory()->create();

        event(new JobProcessing('database', $this->workerJob(['gym_id' => $gymA->id])));
        event(new JobProcessing('database', $this->workerJob(['gym_id' => $gymB->id])));

        $this->assertSame($gymB->id, app('current_gym'));
        $this->assertSame([$gymB->id], TenantContext::tenantGymIds());
    }

    #[Test]
    public function a_sync_job_without_a_gym_leaves_the_callers_context_alone(): void
    {
        $gym = Gym::factory()->create();
        TenantContext::setCurrentGym($gym->id);

        $syncJob = new SyncJob($this->app, json_encode(['job' => 'x', 'data' => []]), 'sync', 'default');
        event(new JobProcessing('sync', $syncJob));

        $this->assertSame($gym->id, app('current_gym'));
    }

    private function workerJob(array $payload): JobContract
    {
        $raw = json_encode(array_merge(['job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => []], $payload));

        return new class($raw) extends FakeJob
        {
            public function __construct(private string $raw)
            {
            }

            public function getRawBody()
            {
                return $this->raw;
            }
        };
    }
}
