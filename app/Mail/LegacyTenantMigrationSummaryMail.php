<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class LegacyTenantMigrationSummaryMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function __construct(
        public readonly int $totalCandidates,
        public readonly int $migratedCount,
        public readonly int $failedCount,
        public readonly array $rows = [],
    ) {
    }

    public function build(): self
    {
        $subject = sprintf(
            '[Cluster] Legacy tenant migration summary: %d migrated, %d failed',
            $this->migratedCount,
            $this->failedCount
        );

        return $this
            ->subject($subject)
            ->view('emails.cluster.legacy-tenant-migration-summary');
    }
}
