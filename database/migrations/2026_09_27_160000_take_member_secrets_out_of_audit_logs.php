<?php

use App\Jobs\RepairAuditLogSecretsJob;
use App\Services\AuditLogSecretsRepair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How long the deploy waits on this before the rest goes to the queue. */
    private const SECONDS_DURING_DEPLOY = 120;

    /**
     * Take member secrets and unneeded personal details out of old audit rows.
     *
     * Saving a member copied their whole row into audit_logs twice, including
     * their fingerprint template, password hash and PIN, plus their date of
     * birth, address and medical notes. AuditLogSecretsRepair does to the rows
     * already written what AuditLog now does to new ones, and clears the
     * copies in rows about users who were since permanently deleted.
     *
     * A busy node can hold a very large number of these rows. This cleans
     * for up to two minutes, then hands the rest to RepairAuditLogSecretsJob
     * so the deploy is not held up. The job carries on from where this
     * stopped, a few minutes per run, until every row is done.
     *
     * Running it twice changes nothing.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            if (! Schema::hasTable('audit_logs')) {
                return;
            }

            $repair = new AuditLogSecretsRepair;
            $result = $repair->repair(0, null, self::SECONDS_DURING_DEPLOY);

            if (! $result['done']) {
                Log::info('Taking member secrets out of old audit rows continues on the queue.', [
                    'rows_cleaned' => $result['cleaned'],
                    'rows_looked_at' => $result['scanned'],
                    'carry_on_after_id' => $result['last_id'],
                ]);

                $this->carryOnInQueue($result['last_id']);

                return;
            }

            $forgotten = $repair->forgetPurgedUsers();

            if ($result['cleaned'] > 0 || $forgotten > 0) {
                Log::info('Took member secrets and personal details out of old audit rows.', [
                    'rows_cleaned' => $result['cleaned'],
                    'rows_about_purged_users' => $forgotten,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not take member secrets out of audit rows during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the removed values must not come back.
     */
    public function down(): void {}

    private function carryOnInQueue(int $afterId): void
    {
        try {
            RepairAuditLogSecretsJob::dispatch($afterId);
        } catch (\Throwable $e) {
            Log::error('Could not queue the rest of the audit row clean-up. Run it by hand.', [
                'command' => 'php artisan audit:hide-member-secrets --after-id='.$afterId,
                'error' => $e->getMessage(),
            ]);
        }
    }
};
