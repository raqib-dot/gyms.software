<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds 'refund' to sms_credit_ledger.type, for credit given back when Twilio
 * reports a message as failed (never sent, so the gym should not pay for it).
 * Only widens the enum, so existing rows are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_credit_ledger') || ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement("ALTER TABLE sms_credit_ledger MODIFY type ENUM('topup', 'deduction', 'admin_adjustment', 'refund') NOT NULL");
    }

    public function down(): void
    {
        if (! Schema::hasTable('sms_credit_ledger') || ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        // Keep the rows: record any refunds as adjustments before narrowing.
        DB::table('sms_credit_ledger')->where('type', 'refund')->update(['type' => 'admin_adjustment']);
        DB::statement("ALTER TABLE sms_credit_ledger MODIFY type ENUM('topup', 'deduction', 'admin_adjustment') NOT NULL");
    }
};
