<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (!Schema::hasColumn('users', 'phone_verified_at')) {
                $table->timestamp('phone_verified_at')->nullable()->after('phone');
            }

            if (!Schema::hasColumn('users', 'sms_consent_given_at')) {
                $table->timestamp('sms_consent_given_at')->nullable()->after('phone_verified_at');
            }

            if (!Schema::hasColumn('users', 'sms_opted_out_at')) {
                $table->timestamp('sms_opted_out_at')->nullable()->after('sms_consent_given_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $columns = [];

            if (Schema::hasColumn('users', 'phone_verified_at')) {
                $columns[] = 'phone_verified_at';
            }

            if (Schema::hasColumn('users', 'sms_consent_given_at')) {
                $columns[] = 'sms_consent_given_at';
            }

            if (Schema::hasColumn('users', 'sms_opted_out_at')) {
                $columns[] = 'sms_opted_out_at';
            }

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
