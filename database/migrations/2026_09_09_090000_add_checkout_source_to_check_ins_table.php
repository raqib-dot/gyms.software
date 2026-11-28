<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Say how a visit was closed, so a departure nobody made is not read as one.
 *
 * End of day signs out everybody the board still shows as inside, on a
 * manager's word that the floor is empty. That writes a checked_out_at the
 * member never tapped, and without a mark on it the duration lands in the
 * attendance averages as though they had. Null still means what it always
 * did: the member closed their own visit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->string('checkout_source', 32)->nullable()->after('duration_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropColumn('checkout_source');
        });
    }
};
