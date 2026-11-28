<?php

namespace Tests\Unit;

use App\Jobs\LaunchServerNodeJob;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

class LaunchServerNodeJobAgentReadinessTest extends TestCase
{
    private function isReady(string $status): bool
    {
        $method = new ReflectionMethod(LaunchServerNodeJob::class, 'nodePanelAgentIsReady');
        $method->setAccessible(true);

        return (bool) $method->invoke(new LaunchServerNodeJob(1), $status);
    }

    #[Test]
    public function online_agents_are_ready(): void
    {
        $this->assertTrue($this->isReady('online'));
    }

    /**
     * NodePanel enrolls before the agent's listener is up, so the first push
     * verification fails by design and a healthy node settles in poll_only.
     * Treating it as not-ready stalled every launch until the timeout.
     */
    #[Test]
    public function poll_only_agents_are_ready(): void
    {
        $this->assertTrue($this->isReady('poll_only'));
        $this->assertTrue($this->isReady('  POLL_ONLY  '));
    }

    #[Test]
    public function in_progress_and_disconnected_states_are_not_ready(): void
    {
        foreach (['installing', 'enrolling', 'reconnecting', 'offline', 'error', ''] as $status) {
            $this->assertFalse($this->isReady($status), "Expected '{$status}' to not be ready.");
        }
    }
}
