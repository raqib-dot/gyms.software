<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class QueueAutomationScheduleTest extends TestCase
{
    #[Test]
    public function it_registers_a_background_queue_worker_for_gym_emails_and_launches(): void
    {
        $queueWorkerEvent = $this->scheduledEvent('queue-work-emails-launches');

        $this->assertNotNull($queueWorkerEvent);
        $this->assertSame('* * * * *', $queueWorkerEvent->expression);
        $this->assertTrue((bool) $queueWorkerEvent->runInBackground);
        $this->assertStringContainsString('queue:work', (string) $queueWorkerEvent->command);
        $this->assertStringContainsString('--queue=gym-emails,launches ', (string) $queueWorkerEvent->command);
        $this->assertStringContainsString('--tries=5', (string) $queueWorkerEvent->command);
        $this->assertStringContainsString('--stop-when-empty', (string) $queueWorkerEvent->command);
    }

    #[Test]
    public function the_default_queue_has_a_worker_of_its_own(): void
    {
        // One worker used to serve gym-emails, launches, default in that
        // order, so a large campaign or an hour-long node launch held back
        // password resets, receipts and the nightly billing run.
        $defaultWorkerEvent = $this->scheduledEvent('queue-work-default');
        $bulkWorkerEvent = $this->scheduledEvent('queue-work-emails-launches');

        $this->assertNotNull($defaultWorkerEvent);
        $this->assertNotNull($bulkWorkerEvent);
        $this->assertSame('* * * * *', $defaultWorkerEvent->expression);
        $this->assertTrue((bool) $defaultWorkerEvent->runInBackground);
        $this->assertTrue((bool) $defaultWorkerEvent->withoutOverlapping);
        $this->assertStringContainsString('queue:work', (string) $defaultWorkerEvent->command);
        $this->assertStringContainsString('--queue=default ', (string) $defaultWorkerEvent->command);
        $this->assertStringContainsString('--tries=5', (string) $defaultWorkerEvent->command);
        $this->assertStringContainsString('--stop-when-empty', (string) $defaultWorkerEvent->command);

        // Separate locks, so a busy bulk worker cannot stop this one starting.
        $this->assertNotSame($bulkWorkerEvent->mutexName(), $defaultWorkerEvent->mutexName());

        $workersOnDefault = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'queue:work')
                && preg_match('/--queue=\S*\bdefault\b/', (string) $event->command) === 1);

        $this->assertCount(1, $workersOnDefault);
    }

    #[Test]
    public function the_scheduled_workers_wait_before_retrying_a_failed_job(): void
    {
        // With no wait a job uses every try within seconds, so a mail outage
        // of a few seconds sent password resets and receipts to failed_jobs.
        foreach (['queue-work-emails-launches', 'queue-work-default'] as $name) {
            $queueWorkerEvent = $this->scheduledEvent($name);

            $this->assertNotNull($queueWorkerEvent, $name);
            $this->assertStringContainsString('--backoff=60 ', (string) $queueWorkerEvent->command, $name);
        }
    }

    #[Test]
    public function it_registers_a_schedule_to_pull_mailcow_inbound_mail_into_reach_conversations(): void
    {
        // The old reach:reconcile-inbound-s3 schedule was removed with the SES
        // integration; inbound reply-mailbox mail is now polled from Mailcow
        // over POP3S every minute.
        $pullEvent = $this->scheduledEvent('reach-pull-mailcow-inbound');

        $this->assertNotNull($pullEvent);
        $this->assertSame('* * * * *', $pullEvent->expression);
        $this->assertTrue((bool) $pullEvent->runInBackground);
        $this->assertStringContainsString('reach:pull-mailcow-inbound', (string) $pullEvent->command);
    }

    private function scheduledEvent(string $name): ?Event
    {
        return collect(app(Schedule::class)->events())
            ->first(fn ($event) => ($event->description ?? null) === $name);
    }
}
