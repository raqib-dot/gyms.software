<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\Setting;
use App\Services\MailcowInboundSettingsService;
use App\Services\MailcowProvisioningService;
use App\Services\Pop3Client;
use App\Services\ReachInboundEmailIngestService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Pulls inbound mail from provisioned Mailcow reply mailboxes over POP3S
 * and feeds it through the same ingestion path as the inbound webhook.
 * Messages are deleted from the mailbox only after they have been
 * ingested (the raw MIME is stored by the ingestion service).
 */
class PullMailcowInboundEmail extends Command
{
    protected $signature = 'reach:pull-mailcow-inbound
        {--limit=50 : Maximum messages to pull per mailbox per run}';

    protected $description = 'Pull inbound Mailcow reply-mailbox mail into Reach conversations';

    /**
     * Failed tries in a row before an email is only tried once an hour.
     */
    private const FAILURES_BEFORE_BACKOFF = 3;

    private const BACKOFF_MINUTES = 60;

    /**
     * How long a failing email's count is kept after its last try.
     */
    private const FAILURE_MEMORY_DAYS = 7;

    public function handle(
        MailcowInboundSettingsService $inboundSettings,
        MailcowProvisioningService $provisioning,
        ReachInboundEmailIngestService $ingest,
    ): int {
        if (! $inboundSettings->mailcowActive()) {
            $this->info('Mailcow is not the active inbound provider; nothing to pull.');

            return self::SUCCESS;
        }

        $host = $inboundSettings->resolveMxHost();
        if ($host === '') {
            $this->info('No Mailcow host is configured; nothing to pull.');

            return self::SUCCESS;
        }

        $limit = max(1, min(500, (int) $this->option('limit')));
        $totalPulled = 0;

        foreach ($this->provisionedMailboxes() as $mailbox) {
            $password = $provisioning->replyMailboxPassword($mailbox['identity'], $mailbox['address']);
            $totalPulled += $this->pullMailbox($host, $mailbox['address'], $password, $limit, $ingest);
        }

        $this->info("Pulled {$totalPulled} inbound message(s).");

        return self::SUCCESS;
    }

    /**
     * Every provisioned reply mailbox: the platform inbox plus one per gym
     * with a provisioned BYOD domain.
     *
     * @return array<int,array{address:string,identity:string}>
     */
    private function provisionedMailboxes(): array
    {
        $mailboxes = [];

        $platform = Setting::get('mail.mailcow.inbound.platform_provisioning');
        if (is_array($platform)
            && (string) data_get($platform, 'status') === 'provisioned'
            && filter_var((string) data_get($platform, 'reply_mailbox'), FILTER_VALIDATE_EMAIL) !== false) {
            $domain = strtolower(trim((string) data_get($platform, 'domain')));
            $mailboxes[] = [
                'address' => strtolower((string) data_get($platform, 'reply_mailbox')),
                'identity' => 'platform|'.$domain,
            ];
        }

        foreach (Gym::query()->whereNotNull('custom_domain')->get() as $gym) {
            $settings = is_array($gym->settings) ? $gym->settings : [];
            if ((string) data_get($settings, 'mailcow.provisioning.status') !== 'provisioned') {
                continue;
            }

            // The admin node provisioned this mailbox with its own app key and
            // pulls it itself, forwarding the mail to the gym's node.
            if ((string) data_get($settings, 'mailcow.provisioning.managed_by') === 'admin') {
                continue;
            }

            $replyMailbox = strtolower(trim((string) data_get($settings, 'mailcow.provisioning.reply_mailbox')));
            if (filter_var($replyMailbox, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }

            $domain = strtolower(trim((string) data_get($settings, 'mailcow.provisioning.domain')));
            $mailboxes[] = [
                'address' => $replyMailbox,
                'identity' => (string) ($gym->uuid ?? $gym->id ?? $domain),
            ];
        }

        return $mailboxes;
    }

    private function pullMailbox(
        string $host,
        string $address,
        string $password,
        int $limit,
        ReachInboundEmailIngestService $ingest,
    ): int {
        $client = $this->laravel->make(Pop3Client::class);
        $pulled = 0;

        try {
            $client->connect($host);
            $client->login($address, $password);

            $numbers = array_slice(array_keys($client->listMessages()), 0, $limit);
            foreach ($numbers as $number) {
                $rawMime = $client->retrieve($number);
                $failureKey = $this->failureKey($address, $rawMime);
                $failures = $this->failures($failureKey);

                // An email that failed several tries in a row stays in the
                // mailbox and is only tried once an hour. Retrying it every
                // minute repeated whatever it did before failing (a new
                // enquiry and an email to every admin, another copy on disk),
                // and while it sat first in line nothing behind it was read.
                if ($failures['count'] >= self::FAILURES_BEFORE_BACKOFF
                    && now()->getTimestamp() - $failures['last'] < self::BACKOFF_MINUTES * 60) {
                    $this->warn("Skipped message {$number} in {$address}: it failed {$failures['count']} times in a row. It stays in the mailbox and is tried again within the hour.");

                    continue;
                }

                try {
                    $result = $ingest->ingest($rawMime);
                } catch (\Throwable $exception) {
                    // Leave the message on the server for the next run and
                    // stop this mailbox — the failure is likely systemic.
                    $this->recordFailure($failureKey, $failures, $address, $exception);
                    $this->warn("Ingest failed for {$address} message {$number}: {$exception->getMessage()}");
                    break;
                }

                if ($failures['count'] > 0) {
                    Cache::forget($failureKey);
                }

                $client->delete($number);
                $pulled++;
                $this->line("Pulled message {$number} from {$address}: {$result['message']}");
            }
        } catch (\Throwable $exception) {
            $this->warn("Mailbox {$address} pull failed: {$exception->getMessage()}");
        } finally {
            try {
                $client->quit();
            } catch (\Throwable) {
                // The connection may already be gone; deletions committed so far stand.
            }
        }

        return $pulled;
    }

    /**
     * POP3 message numbers change as mail is deleted, so a failing email is
     * known by its content.
     */
    private function failureKey(string $address, string $rawMime): string
    {
        return 'reach:mailcow-pull:failures:'.sha1(strtolower($address)).':'.hash('sha256', $rawMime);
    }

    /**
     * @return array{count:int,last:int}
     */
    private function failures(string $key): array
    {
        $stored = Cache::get($key);

        return [
            'count' => is_array($stored) ? (int) ($stored['count'] ?? 0) : 0,
            'last' => is_array($stored) ? (int) ($stored['last'] ?? 0) : 0,
        ];
    }

    /**
     * @param  array{count:int,last:int}  $failures
     */
    private function recordFailure(string $key, array $failures, string $address, \Throwable $exception): void
    {
        $count = $failures['count'] + 1;

        Cache::put($key, ['count' => $count, 'last' => now()->getTimestamp()], now()->addDays(self::FAILURE_MEMORY_DAYS));

        if ($count === self::FAILURES_BEFORE_BACKOFF) {
            Log::warning('An inbound email keeps failing; it stays in the mailbox and is now tried once an hour.', [
                'mailbox' => $address,
                'failures' => $count,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
