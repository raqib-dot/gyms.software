<?php

use App\Models\KioskLink;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Check-out, classes and POS terminals were storing an allow_guest_checkin
 * flag their own settings card never rendered.
 *
 * The card posted a hidden field carrying whatever was already there, so the
 * first save of any check-out terminal froze the flag at false. That false
 * merged over the gym's real setting, the sign-out screen read it as "guest
 * check-in is off" and rendered no Visitor tile — leaving every site visitor
 * who signed in at reception with no way to sign out, and no switch anywhere
 * in the admin UI to explain it or undo it.
 *
 * The tile no longer depends on the flag, but the stored value is still a lie
 * about what those terminals do, so clear it.
 */
return new class extends Migration
{
    /** The only terminal types whose settings card actually asks about guests. */
    private const GUEST_AWARE_TYPES = [
        KioskLink::TYPE_CHECK_IN,
        KioskLink::TYPE_REGISTRATION,
    ];

    private const KEYS = ['allow_guest_checkin', 'require_waiver'];

    public function up(): void
    {
        DB::table('kiosk_links')
            ->whereNotIn('type', self::GUEST_AWARE_TYPES)
            ->whereNotNull('settings')
            ->orderBy('id')
            ->chunkById(200, function ($links): void {
                foreach ($links as $link) {
                    $settings = json_decode((string) $link->settings, true);
                    if (! is_array($settings)) {
                        continue;
                    }

                    $trimmed = array_diff_key($settings, array_flip(self::KEYS));
                    if ($trimmed === $settings) {
                        continue;
                    }

                    DB::table('kiosk_links')
                        ->where('id', $link->id)
                        ->update(['settings' => json_encode($trimmed)]);
                }
            });
    }

    public function down(): void
    {
        // Restoring a value that was never the terminal's to hold would put the
        // sign-out screens straight back where they were.
    }
};
