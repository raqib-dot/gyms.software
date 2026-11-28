<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gym_email_usage_counters') && Schema::hasColumn('gym_email_usage_counters', 'transactional_sent')) {
            Schema::table('gym_email_usage_counters', function (Blueprint $table): void {
                $table->dropColumn('transactional_sent');
            });
        }

        if (! Schema::hasTable('gym_packages')) {
            return;
        }

        foreach (DB::table('gym_packages')->select(['id', 'limits'])->get() as $package) {
            $limits = json_decode((string) ($package->limits ?? ''), true);
            if (! is_array($limits)) {
                continue;
            }

            unset(
                $limits['monthly_transactional_email_limit'],
                $limits['transactional_email_limit'],
                $limits['transactional_emails_monthly'],
                $limits['transactional_email_sends_monthly'],
                $limits['monthly_transactional_emails'],
                $limits['max_transactional_email_sends']
            );

            DB::table('gym_packages')
                ->where('id', $package->id)
                ->update([
                    'limits' => json_encode($limits),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('gym_email_usage_counters') && ! Schema::hasColumn('gym_email_usage_counters', 'transactional_sent')) {
            Schema::table('gym_email_usage_counters', function (Blueprint $table): void {
                $table->unsignedInteger('transactional_sent')->default(0)->after('total_sent');
            });
        }
    }
};
