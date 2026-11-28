<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'approved_at')) {
            return;
        }

        // Members are gym-local entities and should not require software-admin approval.
        DB::table('users')
            ->where('role', 'member')
            ->whereNull('approved_at')
            ->update([
                'approved_at' => now(),
                'is_active' => true,
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // No-op: we do not want to revert member approvals automatically.
    }
};
