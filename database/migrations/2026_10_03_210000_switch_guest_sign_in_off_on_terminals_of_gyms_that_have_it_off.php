<?php

use App\Models\KioskLink;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guest sign-in is now decided by the terminal's own switch, the one its
 * screen already used to show or hide the guest tiles.
 *
 * Until now the submit was checked against the gym's switch instead. A gym
 * that had guests off on Settings → Access, with a terminal still holding
 * "on" from the day it was issued, showed the guest form and then refused it.
 * Those guests were being turned away, so the terminals are switched off to
 * match: the same guests are still refused, without being handed a form first.
 *
 * Only gyms with guest sign-in off are touched, and only the terminal types
 * that take guest sign-ins.
 */
return new class extends Migration
{
    private const GUEST_SIGN_IN_TYPES = [
        KioskLink::TYPE_CHECK_IN,
        KioskLink::TYPE_REGISTRATION,
    ];

    public function up(): void
    {
        if (! Schema::hasTable('kiosk_links')
            || ! Schema::hasColumn('kiosk_links', 'settings')
            || ! Schema::hasColumn('gyms', 'kiosk_settings')) {
            return;
        }

        DB::table('gyms')
            ->select(['id', 'settings', 'kiosk_settings'])
            ->orderBy('id')
            ->chunkById(200, function ($gyms): void {
                foreach ($gyms as $gym) {
                    if ($this->gymAllowsGuests($gym)) {
                        continue;
                    }

                    $links = DB::table('kiosk_links')
                        ->where('gym_id', $gym->id)
                        ->whereIn('type', self::GUEST_SIGN_IN_TYPES)
                        ->whereNull('revoked_at')
                        ->whereNotNull('settings')
                        ->get(['id', 'settings']);

                    foreach ($links as $link) {
                        $settings = json_decode((string) $link->settings, true);
                        if (! is_array($settings) || ! ($settings['allow_guest_checkin'] ?? false)) {
                            continue;
                        }

                        $settings['allow_guest_checkin'] = false;

                        DB::table('kiosk_links')
                            ->where('id', $link->id)
                            ->update(['settings' => json_encode($settings)]);
                    }
                }
            });
    }

    public function down(): void
    {
        // These terminals were refusing guests before the change as well.
        // Switching them back on would start letting guests in at gyms that
        // have guest sign-in off.
    }

    /**
     * The gym's own switch, read the way the guest sign-in check read it.
     */
    private function gymAllowsGuests(object $gym): bool
    {
        $kiosk = json_decode((string) ($gym->kiosk_settings ?? ''), true);
        if (is_array($kiosk) && array_key_exists('allow_guest_checkin', $kiosk)) {
            return (bool) $kiosk['allow_guest_checkin'];
        }

        $settings = json_decode((string) ($gym->settings ?? ''), true);

        return (bool) data_get(is_array($settings) ? $settings : [], 'allow_guest_checkins', true);
    }
};
