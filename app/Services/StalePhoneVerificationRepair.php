<?php

namespace App\Services;

use App\Support\SmsPhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clears "phone verified" marks that do not belong to the number saved now.
 *
 * Only MemberPhoneVerificationService sets phone_verified_at, and until
 * numbers were read through SmsPhoneNumber::toE164() it sent codes only to
 * numbers saved in the exact +447700900123 form. Members could then change
 * their number in the portal, the staff API or profile settings and keep the
 * mark. A new number typed with spaces or without a country code did no harm
 * while sending needed the exact form. Sending now reads those numbers too,
 * so the old marks would let the gym pay to text numbers nobody checked.
 *
 * A mark is kept only when:
 *  - the last code texted to the member before the mark went to the number
 *    saved now (read in the gym's country, as sending reads it), or
 *  - no code for the member is recorded on this database (a gym on its own
 *    database keeps its texts there) and the number is in the exact form,
 *    the only form a code could have gone to.
 * Every other mark is cleared, and staff send the member a new code. Running
 * it again changes nothing.
 */
final class StalePhoneVerificationRepair
{
    /** How MemberPhoneVerificationService::send() starts every code text. */
    public const CODE_TEXT_START = 'Your gym verification code is ';

    /**
     * @return array{checked: int, not_e164: int, code_sent_elsewhere: int}
     */
    public function repair(int $chunkSize = 500): array
    {
        $result = ['checked' => 0, 'not_e164' => 0, 'code_sent_elsewhere' => 0];
        $canReadCodes = Schema::hasTable('sms_messages') && Schema::hasTable('gym_sms_addons');

        DB::table('users')
            ->whereNotNull('phone_verified_at')
            ->select(['id', 'gym_id', 'phone', 'phone_verified_at'])
            ->chunkById($chunkSize, function ($rows) use (&$result, $canReadCodes): void {
                $members = [];
                foreach ($rows as $row) {
                    $members[(int) $row->id] = $row;
                }

                $result['checked'] += count($members);
                $countries = $this->gymCountries($members);
                $codes = $canReadCodes ? $this->lastCodeNumbers($members) : [];
                $clear = [];

                foreach ($members as $userId => $member) {
                    if (array_key_exists($userId, $codes)) {
                        $region = SmsPhoneNumber::needsRegion($member->phone)
                            ? ($countries[(int) $member->gym_id] ?? null)
                            : null;
                        $savedNumber = SmsPhoneNumber::toE164($member->phone, $region);

                        if ($savedNumber === null || $savedNumber !== $codes[$userId]) {
                            $clear[] = $userId;
                            $result['code_sent_elsewhere']++;
                        }

                        continue;
                    }

                    if (! SmsPhoneNumber::isE164($member->phone)) {
                        $clear[] = $userId;
                        $result['not_e164']++;
                    }
                }

                if ($clear !== []) {
                    DB::table('users')
                        ->whereIn('id', $clear)
                        ->update(['phone_verified_at' => null]);
                }
            }, 'id');

        return $result;
    }

    /**
     * @param  array<int, object>  $members  keyed by user id
     * @return array<int, string>  gym id => two-letter country
     */
    private function gymCountries(array $members): array
    {
        $gymIds = $this->gymIds($members);
        if ($gymIds === [] || ! Schema::hasTable('gyms')) {
            return [];
        }

        return DB::table('gyms')
            ->whereIn('id', $gymIds)
            ->pluck('country', 'id')
            ->map(fn ($country) => trim((string) $country))
            ->filter()
            ->mapWithKeys(fn ($country, $gymId) => [(int) $gymId => $country])
            ->all();
    }

    /**
     * For each member, the number the last code before their mark went to.
     * Members with no such code on this database are left out.
     *
     * @param  array<int, object>  $members  keyed by user id
     * @return array<int, string>
     */
    private function lastCodeNumbers(array $members): array
    {
        $gymIds = $this->gymIds($members);
        if ($gymIds === []) {
            return [];
        }

        $addonIds = DB::table('gym_sms_addons')->whereIn('gym_id', $gymIds)->pluck('id')->all();
        if ($addonIds === []) {
            return [];
        }

        $codes = DB::table('sms_messages')
            ->whereIn('gym_sms_addon_id', $addonIds)
            ->whereIn('member_user_id', array_keys($members))
            ->where('direction', 'outbound')
            ->where('body', 'like', self::CODE_TEXT_START . '%')
            ->orderBy('id')
            ->get(['member_user_id', 'to_number', 'created_at']);

        $last = [];
        foreach ($codes as $code) {
            $userId = (int) $code->member_user_id;
            $verifiedAt = (string) $members[$userId]->phone_verified_at;

            // A code sent after the mark (to a number the member has not
            // confirmed yet) is not the one that earned it.
            if ($code->created_at !== null && (string) $code->created_at > $verifiedAt) {
                continue;
            }

            // Codes always went to the exact +447700900123 form.
            $last[$userId] = SmsPhoneNumber::compact($code->to_number);
        }

        return $last;
    }

    /**
     * @param  array<int, object>  $members
     * @return array<int, int>
     */
    private function gymIds(array $members): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (object $member) => (int) $member->gym_id,
            $members,
        ))));
    }
}
