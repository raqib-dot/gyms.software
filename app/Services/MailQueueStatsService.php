<?php

namespace App\Services;

use App\Models\EmailLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared counting of mail-related work in the Laravel queue tables,
 * used by the Mail Queue page and the Email tab of System Settings.
 */
class MailQueueStatsService
{
    /**
     * Payload markers that identify a queued job as mail-related.
     *
     * @return array<int, string>
     */
    public function mailPayloadNeedles(): array
    {
        return [
            'Illuminate\\Mail\\SendQueuedMailable',
            'Illuminate\\Notifications\\SendQueuedNotifications',
            'App\\Jobs\\SendReachEmailCampaignRecipientJob',
            'App\\Jobs\\SendReachAutomationEmailJob',
            'App\\Mail\\',
            'App\\Notifications\\',
        ];
    }

    public function applyMailJobFilter(object $query, string $payloadColumn, string $queueColumn): void
    {
        $driver = method_exists($query, 'getConnection')
            ? $query->getConnection()->getDriverName()
            : DB::getDriverName();

        $query->where(function ($builder) use ($payloadColumn, $queueColumn, $driver): void {
            $builder->where($queueColumn, 'gym-emails');

            foreach ($this->mailPayloadNeedles() as $needle) {
                $builder->orWhere($payloadColumn, 'like', '%'.$this->likePattern($needle, $driver).'%');
            }
        });
    }

    /**
     * Class-name needles live inside a JSON payload column, so every backslash
     * is stored doubled. MySQL/Postgres LIKE additionally treats backslash as
     * an escape character, so each stored backslash must be doubled again.
     */
    private function likePattern(string $needle, string $driver): string
    {
        $stored = str_replace('\\', '\\\\', $needle);

        if ($driver === 'sqlite') {
            return $stored;
        }

        return str_replace('\\', '\\\\', $stored);
    }

    /**
     * @return array{queued: int, reserved: int, failed: int, pendingLogs: int}
     */
    public function counts(): array
    {
        $queued = 0;
        $reserved = 0;
        if (Schema::hasTable('jobs')) {
            $query = DB::table('jobs');
            $this->applyMailJobFilter($query, 'payload', 'queue');
            $queued = (clone $query)->count();
            $reserved = (clone $query)->whereNotNull('reserved_at')->count();
        }

        $failed = 0;
        if (Schema::hasTable('failed_jobs')) {
            $query = DB::table('failed_jobs');
            $this->applyMailJobFilter($query, 'payload', 'queue');
            $failed = $query->count();
        }

        $pendingLogs = 0;
        if (Schema::hasTable('email_logs')) {
            $pendingLogs = EmailLog::query()->where('status', EmailLog::STATUS_PENDING)->count();
        }

        return [
            'queued' => $queued,
            'reserved' => $reserved,
            'failed' => $failed,
            'pendingLogs' => $pendingLogs,
        ];
    }
}
