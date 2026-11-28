<?php

use App\Models\KioskLink;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            $table->string('license_tier', 16)
                ->default(KioskLink::TIER_STANDARD)
                ->after('type');

            $table->index(['gym_id', 'type', 'license_tier', 'revoked_at'], 'kiosk_links_type_tier_active_idx');
        });

        // Existing links are all standard licenses.
        DB::table('kiosk_links')
            ->whereNull('license_tier')
            ->update(['license_tier' => KioskLink::TIER_STANDARD]);
    }

    public function down(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            $table->dropIndex('kiosk_links_type_tier_active_idx');
            $table->dropColumn('license_tier');
        });
    }
};
