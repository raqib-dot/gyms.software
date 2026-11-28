<?php

use App\Services\AuditLogSecretsRepair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Take member secrets and unneeded personal details out of old audit rows
     * in a gym's own database.
     *
     * Saving a member copied their whole row into audit_logs twice, including
     * their fingerprint template, password hash and PIN, plus their date of
     * birth, address and medical notes. AuditLogSecretsRepair does to the rows
     * already written what AuditLog now does to new ones. This database holds
     * one gym's rows only, so it runs to the end here; progress is logged
     * every 20,000 rows.
     *
     * Not covered here: rows about members who were permanently deleted
     * before this change keep their other copied details (such as address
     * and date of birth), without any secret. Users live on the central
     * database, so this database cannot tell who is gone, and the central
     * copy of this migration only cleans the central audit_logs. Purges from
     * now on clear those rows as they go.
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

            $result = (new AuditLogSecretsRepair)->repair();

            if ($result['cleaned'] > 0) {
                Log::info('Took member secrets and personal details out of old audit rows.', [
                    'rows_cleaned' => $result['cleaned'],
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
};
