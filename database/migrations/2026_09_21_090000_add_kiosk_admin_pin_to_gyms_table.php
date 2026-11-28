<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The PIN a gym owner types on a kiosk tablet to open its hidden admin menu
 * (eight taps in the bottom-right corner), where the tablet can be signed out
 * and sent back to the three-word pairing screen.
 *
 * One per gym, not per tablet: the owner sets it once on the Terminals page
 * and every tablet asks the gym's own site whether a PIN is right. It is
 * hashed and never read back, the same as a till PIN.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table): void {
            if (! Schema::hasColumn('gyms', 'kiosk_admin_pin_hash')) {
                $table->string('kiosk_admin_pin_hash')->nullable();
            }

            if (! Schema::hasColumn('gyms', 'kiosk_admin_pin_set_at')) {
                $table->timestamp('kiosk_admin_pin_set_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table): void {
            foreach (['kiosk_admin_pin_hash', 'kiosk_admin_pin_set_at'] as $column) {
                if (Schema::hasColumn('gyms', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
