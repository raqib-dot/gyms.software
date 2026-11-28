<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('gym_packages')) {
            return;
        }

        DB::table('gym_packages')
            ->whereRaw('LOWER(code) = ?', ['basic'])
            ->orderBy('id')
            ->get(['id', 'features', 'limits'])
            ->each(function ($package): void {
                $features = json_decode((string) ($package->features ?? ''), true);
                $features = is_array($features) ? $features : [];

                $features['kiosk_pin'] = true;

                foreach ([
                    'kiosk_qr_code',
                    'access_qr',
                    'fingerprint',
                    'fingerprint_explicit',
                    'access_fingerprint',
                    'kiosk_rfid',
                    'access_rfid',
                    'rfid_access',
                    'kiosk_signin_register_plus_enabled',
                    'kiosk_signout_plus_enabled',
                    'kiosk_register_plus_enabled',
                ] as $key) {
                    $features[$key] = false;
                }

                $limits = json_decode((string) ($package->limits ?? ''), true);
                $limits = is_array($limits) ? $limits : [];

                if (! is_numeric($limits['kiosk_licenses'] ?? null) || (int) $limits['kiosk_licenses'] < 1) {
                    $limits['kiosk_licenses'] = 1;
                }

                foreach ([
                    'kiosk_signin_register_plus_licenses',
                    'kiosk_signout_plus_licenses',
                    'kiosk_register_plus_licenses',
                ] as $key) {
                    $limits[$key] = 0;
                }

                DB::table('gym_packages')
                    ->where('id', $package->id)
                    ->update([
                        'features' => json_encode($features),
                        'limits' => json_encode($limits),
                    ]);
            });
    }

    public function down(): void
    {
        // Data-only normalization; do not re-enable paid access methods on rollback.
    }
};
