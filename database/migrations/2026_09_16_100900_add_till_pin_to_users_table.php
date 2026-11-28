<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A staff PIN for signing on to a till.
 *
 * This is not users.pin_code. That one is the member's door PIN: it is
 * reversibly encrypted so the gym can read it back, it is exactly five digits
 * (User::encodePinForStorage refuses anything else), it is generated for every
 * member automatically, and every member in the gym shares one PIN namespace.
 * Reusing it would mean a member whose door PIN matched a cashier's could open
 * a shift as that cashier.
 *
 * A till PIN is hashed and never read back. Forgetting it means setting a new
 * one, which is the right answer for something that opens a cash drawer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'till_pin_hash')) {
                $table->string('till_pin_hash')->nullable();
            }

            if (! Schema::hasColumn('users', 'till_pin_set_at')) {
                $table->timestamp('till_pin_set_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            foreach (['till_pin_hash', 'till_pin_set_at'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
