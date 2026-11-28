<?php

use App\Services\MemberCsvService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Members added from a CSV import or through the members API were saved
     * without a verified email, so the recipient check held back every email
     * to them: password reset links, logins, receipts and reminders. The gym
     * supplied those addresses, the same trust the member form gets, and new
     * imports and API members are now saved verified. This fixes the ones
     * already saved.
     *
     * Only rows that are certainly import or API rows are touched: an import
     * row without a photo still has the "ask at next sign-on" marker in
     * photo_path, and the API records 'member_api_create' as where the email
     * consent came from. Kiosk sign-ups without an email code stay unverified
     * on purpose, and so do the placeholder email and erased (GDPR) members.
     * Running it again changes nothing.
     *
     * The marker goes once the kiosk takes the member's photo, so imported
     * members who have visited since cannot be told apart from other
     * unverified members and are left as they are. They are counted and
     * logged per gym instead (never verified: no sign-up source recorded), so
     * the size of that gap is known before anyone decides what to do about it.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            $marker = MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN;

            $verified = DB::table('users')
                ->where('role', 'member')
                ->whereNull('deleted_at')
                ->whereNull('email_verified_at')
                ->whereNull('registration_email_otp_verified_at')
                ->whereNotNull('email')
                ->where('email', 'like', '%@%')
                ->where('email', '!=', $marker)
                ->where('email', 'not like', '%@anonymized.local')
                ->where(function ($query) use ($marker) {
                    $query->where('photo_path', $marker)
                        ->orWhere('notification_preferences->email_consent_source', 'member_api_create');
                })
                ->update(['email_verified_at' => now()]);

            if ($verified > 0) {
                Log::info('Marked the emails of imported and API-created members as verified.', [
                    'members' => $verified,
                ]);
            }

            // Imports never record where the email came from; every other
            // sign-up does (kiosk, forms, API). Read only.
            $unsure = DB::table('users')
                ->where('role', 'member')
                ->whereNull('deleted_at')
                ->whereNull('email_verified_at')
                ->whereNull('registration_email_otp_verified_at')
                ->whereNull('notification_preferences')
                ->whereNotNull('email')
                ->where('email', 'like', '%@%')
                ->where('email', '!=', $marker)
                ->where('email', 'not like', '%@anonymized.local')
                ->selectRaw('gym_id, count(*) as members')
                ->groupBy('gym_id')
                ->orderByDesc('members')
                ->get();

            if ($unsure->isNotEmpty()) {
                Log::warning('Members who may have been imported still have an unverified email, so no email reaches them. They were left as they are.', [
                    'members' => (int) $unsure->sum('members'),
                    'gyms' => $unsure->count(),
                    'members_by_gym' => $unsure->take(50)
                        ->mapWithKeys(fn ($row) => [(string) $row->gym_id => (int) $row->members])
                        ->all(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Verifying the emails of imported and API-created members failed during migrate. It will not retry by itself.', [
                'database' => DB::connection()->getDatabaseName(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the old values held back mail the gym meant to send.
     */
    public function down(): void
    {
    }
};
