<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When staff last pressed "Generate New QR" for a member.
 *
 * A member's sign-in QR code is signed, not stored, so nothing could switch
 * an old one off: a lost card or a shared screenshot kept opening the door
 * although the page said the old code stops working. Every code carries the
 * time it was made, and MemberQrPayload refuses one made before this.
 *
 * Unix seconds rather than a timestamp column: a code's time is Unix seconds,
 * and a timestamp column reads back an hour out when the request that reads
 * it is in another timezone than the one that wrote it, which would refuse
 * the member's new code for that hour.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'qr_codes_valid_from')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('qr_codes_valid_from')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'qr_codes_valid_from')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('qr_codes_valid_from');
        });
    }
};
