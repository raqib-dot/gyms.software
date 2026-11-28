<?php

namespace App\Console\Commands;

use App\Models\EmailLog;
use App\Services\MailcowProvisioningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Mail History says "Sent" as soon as the Mailcow server takes a message.
 * The receiving server can still turn it away a second later, and that
 * rejection only goes back to the noreply mailbox, which nobody reads.
 * This reads the Mailcow Postfix log and marks those rows as failed, with
 * the receiving server's own reply as the reason.
 *
 * Rows become "failed", never "bounced": one bounced row blocks all later
 * mail to that address (EmailRecipientComplianceService::isSuppressed), and
 * many rejections are about our server, not the recipient's address.
 */
class SyncMailcowDeliveryFailures extends Command
{
    protected $signature = 'mail:sync-mailcow-delivery
        {--lines=3000 : How many Postfix log lines to read}';

    protected $description = 'Mark Mail History rows as failed when the receiving mail server rejected them';

    /**
     * Postfix reuses queue IDs over time, so only recent rows are matched.
     */
    private const MATCH_WINDOW_DAYS = 7;

    private const FRESH_MINUTES = 10;

    private const SWEEP_EVERY_MINUTES = 15;

    public function handle(MailcowProvisioningService $mailcow): int
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->info('Only the admin node sends through Mailcow; nothing to check.');

            return self::SUCCESS;
        }

        if (! $mailcow->isConfigured()) {
            $this->info('The Mailcow API is not configured; nothing to check.');

            return self::SUCCESS;
        }

        // A rejection lands seconds after the send, so mail sent in the last
        // few minutes is checked every run. Older mail can only fail by
        // Postfix giving up on its retries, which a slower sweep catches.
        $sentSince = now()->minute % self::SWEEP_EVERY_MINUTES === 0
            ? now()->subDays(self::MATCH_WINDOW_DAYS)
            : now()->subMinutes(self::FRESH_MINUTES);

        $hasSendsToCheck = EmailLog::query()
            ->where('status', EmailLog::STATUS_SENT)
            ->where('created_at', '>=', $sentSince)
            ->whereNotNull('message_id')
            ->exists();

        if (! $hasSendsToCheck) {
            $this->info('No recent sent mail to check.');

            return self::SUCCESS;
        }

        try {
            $rows = $mailcow->postfixLog(max(100, min(9999, (int) $this->option('lines'))));
        } catch (\Throwable $exception) {
            $this->warn('Could not read the Mailcow Postfix log: '.$exception->getMessage());

            return self::SUCCESS;
        }

        $marked = 0;
        foreach ($this->failures($rows) as $failure) {
            $marked += $this->markFailed($failure);
        }

        $this->info("Marked {$marked} sent email(s) as failed.");

        return self::SUCCESS;
    }

    /**
     * Final rejections found in the log: a recipient the receiving server
     * refused, or one Postfix gave up on after retrying for days.
     *
     * @param  array<int,array{time:int,program:string,message:string}>  $rows
     * @return array<int,array{queue_id:string,recipient:string,dsn:string,reason:string}>
     */
    private function failures(array $rows): array
    {
        // Oldest first, so a retry line is seen before the line that gives up.
        // Times are whole seconds and Mailcow sends the newest line first, so
        // the rows are flipped before the sort to keep lines that share a
        // second in the order Postfix wrote them.
        $rows = array_reverse($rows);
        usort($rows, fn (array $a, array $b): int => $a['time'] <=> $b['time']);

        $failures = [];
        $deferred = [];

        foreach ($rows as $row) {
            $line = $row['message'];

            if (preg_match('/^([0-9A-Za-z]{6,20}): to=<([^>]+)>,.*?\bdsn=(\d\.\d{1,3}\.\d{1,3}), status=(bounced|deferred) \((.*)\)\s*$/s', $line, $m) === 1) {
                $entry = [
                    'queue_id' => $m[1],
                    'recipient' => strtolower(trim($m[2])),
                    'dsn' => $m[3],
                    'reason' => trim((string) preg_replace('/\s+/', ' ', $m[5])),
                ];

                if ($m[4] === 'bounced') {
                    $failures[] = $entry;
                } else {
                    $deferred[$m[1]][$entry['recipient']] = $entry;
                }

                continue;
            }

            if (preg_match('/^([0-9A-Za-z]{6,20}): from=<[^>]*>, status=expired\b/', $line, $m) === 1) {
                foreach ($deferred[$m[1]] ?? [] as $entry) {
                    $failures[] = $entry;
                }
            }
        }

        return $failures;
    }

    /**
     * @param  array{queue_id:string,recipient:string,dsn:string,reason:string}  $failure
     */
    private function markFailed(array $failure): int
    {
        $updated = EmailLog::query()
            ->where('status', EmailLog::STATUS_SENT)
            ->where('message_id', $failure['queue_id'])
            ->where('recipient_email', $failure['recipient'])
            ->where('created_at', '>=', now()->subDays(self::MATCH_WINDOW_DAYS))
            ->update([
                'status' => EmailLog::STATUS_FAILED,
                'status_code' => $failure['dsn'],
                'error_message' => Str::limit($failure['reason'], 2000),
            ]);

        if ($updated > 0) {
            Log::warning('The receiving mail server rejected an email after Mail History recorded it as sent.', [
                'recipient' => $failure['recipient'],
                'queue_id' => $failure['queue_id'],
                'dsn' => $failure['dsn'],
                'reason' => $failure['reason'],
            ]);

            $this->line("Failed: {$failure['recipient']} ({$failure['dsn']})");
        }

        return $updated;
    }
}
