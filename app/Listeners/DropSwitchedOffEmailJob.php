<?php

namespace App\Listeners;

use App\Exceptions\EmailSwitchedOffException;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\Log;

/**
 * A queued email job on a client node failed because the admin node has
 * that email switched off. Delete the job instead of letting the worker
 * retry it until it lands in failed_jobs: a later "retry failed jobs" would
 * send it once the switch is back on, undoing a shutdown. The admin node
 * drops the same email quietly, so both nodes behave alike.
 */
class DropSwitchedOffEmailJob
{
    public function handle(JobExceptionOccurred $event): void
    {
        // A sync job fails straight back to the code that dispatched it,
        // which already handles the exception.
        if ($event->connectionName === 'sync' || ! self::causedBySwitchedOffEmail($event->exception)) {
            return;
        }

        $job = $event->job;
        if ($job->isDeleted() || $job->isReleased() || $job->hasFailed()) {
            return;
        }

        $job->delete();

        Log::info('Queued email dropped: it is switched off in System Settings > Email on the admin node.', [
            'job' => $job->resolveName(),
            'connection' => $event->connectionName,
            'queue' => $job->getQueue(),
            'reason' => $event->exception->getMessage(),
        ]);
    }

    private static function causedBySwitchedOffEmail(\Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof EmailSwitchedOffException) {
                return true;
            }
        }

        return false;
    }
}
