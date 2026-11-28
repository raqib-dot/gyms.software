<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table): void {
            if (!Schema::hasColumn('gyms', 'billing_currency')) {
                $table->string('billing_currency', 3)->nullable()->after('currency');
            }
        });
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table): void {
            if (Schema::hasColumn('gyms', 'billing_currency')) {
                $table->dropColumn('billing_currency');
            }
        });
    }
};
