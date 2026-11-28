<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const REDACTED = '[REDACTED]';

    /** Secrets the admin node sends to client nodes with the same copy rule. */
    private const SECRET_SETTING_KEYS = [
        'services.stripe_connect.partner_client_secret',
        'services.stripe_connect.webhook_secret_sandbox',
        'services.stripe_connect.webhook_secret_live',
        'services.gocardless.partner_client_secret',
        'services.gocardless.webhook_secret',
        'services.gocardless.webhook_secret_sandbox',
        'services.gocardless.webhook_secret_live',
        'services.mailcast.api_token',
    ];

    /**
     * Undo the text "[REDACTED]" saved on a client node as a gym owner's
     * password or as a partner secret.
     *
     * When an owner password change or a partner settings save could not
     * reach a node, the admin kept a copy of the request with those values
     * replaced by "[REDACTED]". Retry on the sync queue page sent that copy,
     * so the node set the owner's password to the known text "[REDACTED]" and
     * stored it as its Stripe Connect, GoCardless or MailCast secrets.
     *
     * An owner whose password is that text gets a random password and is
     * signed out everywhere on this node; they set a new one with "Forgot
     * password". Sessions can only be ended here when they are kept in the
     * database (the session driver this app runs with); with another driver
     * the log says so. A secret that is that text is emptied, so the node fetches
     * the real one from the admin node again (or the admin saves the settings
     * again). Only client nodes are checked. Running this again changes
     * nothing.
     *
     * Each gym owner's password is checked against that text, which takes
     * about a quarter of a second per owner. On a node that hosts hundreds
     * of gyms the migrate can take a few minutes longer than usual.
     */
    public function up(): void
    {
        if ((string) config('cluster.node_role', 'admin') !== 'client') {
            return;
        }

        $this->clearRedactedSecrets();
        $this->replaceRedactedOwnerPasswords();
    }

    private function clearRedactedSecrets(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            if (! Schema::hasTable('settings')) {
                return;
            }

            $rows = DB::table('settings')->whereIn('key', self::SECRET_SETTING_KEYS)->get(['id', 'key', 'value', 'type']);
            foreach ($rows as $row) {
                $value = (string) $row->value;
                if ((string) $row->type === 'encrypted' && $value !== '') {
                    try {
                        $value = Crypt::decryptString($value);
                    } catch (\Throwable) {
                        continue;
                    }
                }

                if (trim($value) !== self::REDACTED) {
                    continue;
                }

                DB::table('settings')->where('id', $row->id)->update([
                    'value' => '',
                    'updated_at' => now(),
                ]);
                Cache::forget('setting.'.$row->key);

                Log::warning('A partner secret saved as "[REDACTED]" was emptied. Save the settings again on the admin node if it does not come back by itself.', [
                    'key' => $row->key,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not check partner secrets for "[REDACTED]" during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function replaceRedactedOwnerPasswords(): void
    {
        try {
            if (! Schema::hasTable('users')) {
                return;
            }

            $owners = DB::table('users')
                ->where('role', 'gym_owner')
                ->whereNotNull('password')
                ->get(['id', 'password']);

            $sessionTable = (string) config('session.table', 'sessions');
            $canRevokeSessions = (string) config('session.driver') === 'database' && Schema::hasTable($sessionTable);

            foreach ($owners as $owner) {
                try {
                    if (! Hash::check(self::REDACTED, (string) $owner->password)) {
                        continue;
                    }
                } catch (\Throwable) {
                    // A hash this app cannot read is not the redaction text.
                    continue;
                }

                // Straight to the table: no account sync or observers for this.
                DB::table('users')->where('id', $owner->id)->update([
                    'password' => Hash::make(Str::random(48)),
                    'remember_token' => null,
                    'updated_at' => now(),
                ]);

                if ($canRevokeSessions) {
                    DB::table($sessionTable)->where('user_id', $owner->id)->delete();
                }

                Log::warning($canRevokeSessions
                    ? 'A gym owner password set to "[REDACTED]" was replaced and their sessions were ended; the owner must use Forgot password.'
                    : 'A gym owner password set to "[REDACTED]" was replaced; the owner must use Forgot password. Sessions are not kept in the database here, so any open session was NOT ended: clear the session store to be sure.', [
                    'user_id' => (int) $owner->id,
                    'session_driver' => (string) config('session.driver'),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not check gym owner passwords for "[REDACTED]" during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the old values were the literal text "[REDACTED]".
     */
    public function down(): void
    {
    }
};
