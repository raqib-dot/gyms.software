<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * The password every kiosk guest account was created with. It was the
     * same for all of them, so anyone who knew a guest's email could sign in
     * to the member portal as that guest.
     */
    private const SHARED_GUEST_PASSWORD = 'temporary-guest-password';

    /**
     * Give every account that still has the shared guest password a random
     * one instead.
     *
     * Only accounts that were signed in as a guest at the kiosk are checked,
     * and only a password that is exactly the shared one is replaced. Anyone
     * who set their own password keeps it. A guest who later wants to use the
     * member portal sets a password through the normal reset, which they
     * would have needed anyway because nobody was ever told the shared one.
     */
    public function up(): void
    {
        if (! Schema::hasTable('users')
            || ! Schema::hasTable('check_ins')
            || ! Schema::hasColumn('check_ins', 'is_guest')) {
            return;
        }

        DB::table('users')
            ->whereIn('id', function ($query) {
                $query->select('user_id')
                    ->from('check_ins')
                    ->where('is_guest', true)
                    ->whereNotNull('user_id');
            })
            ->select(['id', 'password'])
            ->chunkById(200, function ($users) {
                foreach ($users as $user) {
                    $hash = (string) ($user->password ?? '');

                    // password_verify rather than Hash::check: it reads any
                    // hash format, where the configured hasher can refuse a
                    // hash made by a different algorithm.
                    if ($hash === '' || ! password_verify(self::SHARED_GUEST_PASSWORD, $hash)) {
                        continue;
                    }

                    DB::table('users')
                        ->where('id', $user->id)
                        ->update(['password' => Hash::make(Str::random(64))]);
                }
            });
    }

    /**
     * Nothing to undo: putting a shared password back would reopen the hole.
     */
    public function down(): void
    {
    }
};
