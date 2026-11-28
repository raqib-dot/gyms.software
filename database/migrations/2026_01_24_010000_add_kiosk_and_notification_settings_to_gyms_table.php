<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasKiosk = Schema::hasColumn('gyms', 'kiosk_settings');
        $hasNotifications = Schema::hasColumn('gyms', 'notification_settings');

        if ($hasKiosk && $hasNotifications) {
            return;
        }

        Schema::table('gyms', function (Blueprint $table) use ($hasKiosk, $hasNotifications) {
            // Keep these close to the existing `settings` JSON column.
            if (!$hasKiosk) {
                $table->json('kiosk_settings')->nullable()->after('settings');
            }
            if (!$hasNotifications) {
                $table->json('notification_settings')->nullable()->after($hasKiosk ? 'settings' : 'kiosk_settings');
            }
        });
    }

    public function down(): void
    {
        $drop = [];
        if (Schema::hasColumn('gyms', 'kiosk_settings')) {
            $drop[] = 'kiosk_settings';
        }
        if (Schema::hasColumn('gyms', 'notification_settings')) {
            $drop[] = 'notification_settings';
        }

        if (!$drop) {
            return;
        }

        Schema::table('gyms', function (Blueprint $table) use ($drop) {
            $table->dropColumn($drop);
        });
    }
};
