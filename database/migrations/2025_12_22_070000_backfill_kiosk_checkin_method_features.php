<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Backfill JSON feature flags so existing packages don't suddenly lose PIN/QR check-in
        // when we start enforcing these per-method package gates.
        \App\Models\GymPackage::query()
            ->orderBy('id')
            ->chunkById(100, function ($packages) {
                foreach ($packages as $package) {
                    $features = $package->features ?? [];
                    $kioskEnabled = (bool) data_get($features, 'kiosk', false);

                    if (!array_key_exists('kiosk_pin', $features)) {
                        $features['kiosk_pin'] = $kioskEnabled;
                    }

                    if (!array_key_exists('kiosk_qr_code', $features)) {
                        $features['kiosk_qr_code'] = $kioskEnabled;
                    }

                    $package->features = $features;
                    $package->save();
                }
            });
    }

    public function down(): void
    {
        \App\Models\GymPackage::query()
            ->orderBy('id')
            ->chunkById(100, function ($packages) {
                foreach ($packages as $package) {
                    $features = $package->features ?? [];

                    unset($features['kiosk_pin'], $features['kiosk_qr_code']);

                    $package->features = $features;
                    $package->save();
                }
            });
    }
};
