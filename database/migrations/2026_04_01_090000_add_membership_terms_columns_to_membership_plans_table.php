<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('membership_plans')) {
            return;
        }

        Schema::table('membership_plans', function (Blueprint $table): void {
            if (!Schema::hasColumn('membership_plans', 'joining_fee')) {
                $table->decimal('joining_fee', 10, 2)->default(0)->after('price');
            }

            if (!Schema::hasColumn('membership_plans', 'commitment_type')) {
                $table->string('commitment_type', 20)->default('rolling')->after('auto_renew');
            }

            if (!Schema::hasColumn('membership_plans', 'minimum_contract_months')) {
                $table->unsignedInteger('minimum_contract_months')->nullable()->after('commitment_type');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('membership_plans')) {
            return;
        }

        Schema::table('membership_plans', function (Blueprint $table): void {
            $dropColumns = [];

            if (Schema::hasColumn('membership_plans', 'minimum_contract_months')) {
                $dropColumns[] = 'minimum_contract_months';
            }

            if (Schema::hasColumn('membership_plans', 'commitment_type')) {
                $dropColumns[] = 'commitment_type';
            }

            if (Schema::hasColumn('membership_plans', 'joining_fee')) {
                $dropColumns[] = 'joining_fee';
            }

            if ($dropColumns !== []) {
                $table->dropColumn($dropColumns);
            }
        });
    }
};
