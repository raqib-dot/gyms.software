<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            $table->json('settings')->nullable();
        });

        $gymSettings = DB::table('gyms')->pluck('kiosk_settings', 'id');

        DB::table('kiosk_links')
            ->select(['id', 'gym_id'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($gymSettings): void {
                foreach ($rows as $row) {
                    $raw = $gymSettings[$row->gym_id] ?? null;
                    $settings = [];

                    if (is_array($raw)) {
                        $settings = $raw;
                    } elseif (is_string($raw) && trim($raw) !== '') {
                        $decoded = json_decode($raw, true);
                        if (is_array($decoded)) {
                            $settings = $decoded;
                        }
                    }

                    if ($settings === []) {
                        continue;
                    }

                    DB::table('kiosk_links')
                        ->where('id', (int) $row->id)
                        ->update([
                            'settings' => json_encode($settings),
                        ]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            $table->dropColumn('settings');
        });
    }
};

