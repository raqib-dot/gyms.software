<?php

namespace App\Services;

use App\Exceptions\Sms\SmsOperationException;
use App\Exceptions\Sms\SmsSentButNotRecordedException;
use App\Models\GymSmsAddon;
use App\Models\SmsCreditLedger;
use App\Models\SmsDestinationRate;
use App\Models\SmsMessage;
use App\Models\User;
use App\Support\SmsPhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;
use Twilio\Exceptions\RestException;
use Twilio\Exceptions\TwilioException;

class SmsAddonService
{
    // The full GSM 03.38 alphabet. Leaving out £, _, é, ü and the rest made a
    // UK message with a price in it count (and charge) as Unicode at 70
    // characters per SMS, or be refused when Unicode SMS is switched off.
    private const GSM7_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?"
        . "¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
    // Extension table: each of these takes two of the 160 places.
    private const GSM7_EXTENDED = "^{}\\[~]|€\f";

    public function __construct(
        protected TwilioService $twilioService,
        protected SmsNotificationSettingsService $notificationSettings,
        protected SmsSendingPolicyService $sendingPolicy,
    ) {
    }

    /**
     * @return array{eligible: bool, reason: string|null}
     */
    public function getMemberEligibilityStatus(User $member): array
    {
        $phone = $this->memberSmsNumber($member);
        if ($phone === null) {
            return ['eligible' => false, 'reason' => 'no_phone'];
        }

        if (!$member->hasVerifiedPhone()) {
            return ['eligible' => false, 'reason' => 'not_verified'];
        }

        if (!$member->hasSmsConsent()) {
            return ['eligible' => false, 'reason' => 'no_consent'];
        }

        if ($member->hasSmsOptedOut()) {
            return ['eligible' => false, 'reason' => 'opted_out'];
        }

        if ($this->getDestinationRate($phone) === null) {
            return ['eligible' => false, 'reason' => 'no_rate_for_country'];
        }

        return ['eligible' => true, 'reason' => null];
    }

    /**
     * The member's phone in the +447700900123 form Twilio needs, or null
     * when it cannot be read as a phone number. Numbers are stored as typed,
     * with spaces or without a country code, so this is what SMS is sent to.
     */
    public function memberSmsNumber(User $member): ?string
    {
        $region = SmsPhoneNumber::needsRegion($member->phone) ? $member->smsPhoneRegion() : null;

        return SmsPhoneNumber::toE164($member->phone, $region);
    }

    /**
     * The member of this gym who owns the number a reply came from. Twilio
     * sends +447700900123, while the stored number may be "+44 7700 900123"
     * or "07700 900123", so an exact match alone misses those members.
     */
    public function findInboundMember(GymSmsAddon $addon, string $from): ?User
    {
        return $this->usersWithNumber(
            User::query()
                ->where('gym_id', $addon->gym_id)
                ->where('role', User::ROLE_MEMBER),
            $from,
            firstOnly: true,
        )->first();
    }

    /**
     * Staff of this gym (anyone who is not a member) whose stored number a
     * reply came from. Staff alerts go to these numbers, so a STOP from one
     * of them, including from a stranger behind a mistyped staff number, has
     * to be heard.
     *
     * @return Collection<int, User>
     */
    public function findInboundStaff(GymSmsAddon $addon, string $from): Collection
    {
        return $this->usersWithNumber(
            User::query()
                ->where('gym_id', $addon->gym_id)
                ->where('role', '!=', User::ROLE_MEMBER),
            $from,
            firstOnly: false,
        );
    }

    /**
     * @param  Builder<User>  $users
     * @return Collection<int, User>
     */
    private function usersWithNumber(Builder $users, string $from, bool $firstOnly): Collection
    {
        $from = trim($from);
        if ($from === '') {
            return new Collection;
        }

        $exact = (clone $users)->where('phone', $from)->orderBy('id')->limit($firstOnly ? 1 : 50)->get();
        if ($firstOnly && $exact->isNotEmpty()) {
            return $exact;
        }

        $digits = (string) preg_replace('/\D+/', '', $from);
        if (strlen($digits) < 7) {
            return $exact;
        }

        // Narrow the search in SQL by the last seven digits with the same
        // formatting taken out as SmsPhoneNumber::compact(), then compare the
        // whole number here.
        $sql = 'phone';
        $bindings = [];
        foreach ([' ', "\u{00A0}", '-', '.', '(', ')', '/'] as $separator) {
            $sql = "REPLACE({$sql}, ?, '')";
            $bindings[] = $separator;
        }
        $bindings[] = '%' . substr($digits, -7);

        $candidates = (clone $users)
            ->whereNotNull('phone')
            ->whereRaw($sql . ' LIKE ?', $bindings)
            ->with('gym')
            ->orderBy('id')
            ->limit(50)
            ->get();

        $matches = $exact;
        foreach ($candidates as $candidate) {
            if ($this->memberSmsNumber($candidate) !== $from || $matches->contains('id', $candidate->id)) {
                continue;
            }

            $matches->push($candidate);

            if ($firstOnly) {
                break;
            }
        }

        return $matches->values();
    }

    public function getDestinationRate(string $e164Number): ?SmsDestinationRate
    {
        try {
            $phoneUtil = PhoneNumberUtil::getInstance();
            $phoneNumber = $phoneUtil->parse($e164Number, null);
            $isoCode = strtoupper((string) $phoneUtil->getRegionCodeForNumber($phoneNumber));
            if ($isoCode === '') {
                $isoCode = strtoupper((string) $phoneUtil->getRegionCodeForCountryCode((int) $phoneNumber->getCountryCode()));
            }
        } catch (NumberParseException) {
            return null;
        }

        if ($isoCode === '') {
            return null;
        }

        // Rates are edited on the admin node; a client node reads its copy.
        app(SmsCatalogueService::class)->refreshFromAdminNode();

        return SmsDestinationRate::query()
            ->where('iso_code', $isoCode)
            ->where('is_active', true)
            ->first();
    }

    public function calculateSegments(string $body): int
    {
        $body = trim($body);
        if ($body === '') {
            return 1;
        }

        $chars = preg_split('//u', $body, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($this->isGsm7($body)) {
            // An extension character (€, [, ] and the like) takes two places.
            $units = array_map(fn (string $char): int => str_contains(self::GSM7_EXTENDED, $char) ? 2 : 1, $chars);

            return $this->segmentsFor($units, 160, 153);
        }

        // Unicode texts are counted the way Twilio bills them, in UTF-16
        // units: an emoji or other character outside the basic plane takes
        // two of the 70 (or 67) places. Counting characters charged the gym
        // one segment for a text Twilio billed as two.
        $units = array_map(fn (string $char): int => mb_ord($char, 'UTF-8') > 0xFFFF ? 2 : 1, $chars);

        return $this->segmentsFor($units, 70, 67);
    }

    /**
     * How many parts a text is sent in. A character is never split across
     * two parts, so a part can end a place short and the text can need one
     * more part than a plain division gives.
     *
     * @param  list<int>  $units  places each character takes, in order
     */
    private function segmentsFor(array $units, int $single, int $perPart): int
    {
        if (array_sum($units) <= $single) {
            return 1;
        }

        $segments = 1;
        $used = 0;
        foreach ($units as $size) {
            if ($used + $size > $perPart) {
                $segments++;
                $used = 0;
            }
            $used += $size;
        }

        return $segments;
    }

    public function calculateDeduction(SmsDestinationRate $rate, int $segments): int
    {
        return (int) $rate->rate_pence_per_segment * max(1, $segments);
    }

    public function sendToMember(GymSmsAddon $addon, User $member, string $body): SmsMessage
    {
        if (!$this->notificationSettings->enabled('member_messages')) {
            throw new SmsOperationException('Member SMS messages are switched off in System Settings.', 'notifications_disabled');
        }

        if (!$this->sendingPolicy->unicodeEnabled() && !$this->isGsm7($body)) {
            throw new SmsOperationException(
                'This message contains characters outside the basic SMS character set, and Unicode SMS is switched off in System Settings.',
                'unicode_disabled',
            );
        }

        if (!$addon->isActive() || (!$addon->hasNumber() && !$addon->hasMessagingService())) {
            throw new SmsOperationException('No active SMS number configured.', 'no_number');
        }

        $eligibility = $this->getMemberEligibilityStatus($member);
        if (!$eligibility['eligible']) {
            throw match ($eligibility['reason']) {
                'not_verified' => new SmsOperationException('Member phone number is not verified.', 'not_verified'),
                'no_consent' => new SmsOperationException('Member has not consented to SMS.', 'no_consent'),
                'opted_out' => new SmsOperationException('Member has opted out of SMS.', 'opted_out'),
                'no_rate_for_country' => new SmsOperationException('No SMS rate is configured for the member destination country.', 'no_rate_for_country'),
                default => new SmsOperationException('This member\'s phone number cannot get texts. Save it with the country code, for example +44 7700 900123.', 'no_phone'),
            };
        }

        $toNumber = (string) $this->memberSmsNumber($member);
        $rate = $this->getDestinationRate($toNumber);
        if (!$rate instanceof SmsDestinationRate) {
            throw new SmsOperationException('No SMS rate is configured for the member destination country.', 'no_rate_for_country');
        }

        return $this->sendAndCharge($addon, $member, $toNumber, $body, $rate, 'SMS to ' . $toNumber);
    }

    /**
     * Text one of the gym's own staff an alert the gym switched on under
     * Settings → Notifications (a failed payment, a membership ending).
     *
     * Staff are not asked to verify their number or agree to texts the way
     * members are: no staff screen can record either, so every staff alert
     * was refused. The gym chose to send these to its own staff, and a staff
     * member who replies STOP is never texted again (handleStaffReply, or
     * Twilio's own STOP block). Everything else a member text checks still
     * applies: the admin's switches, Unicode, the gym's credit and a rate for
     * the country. GymStaffNotifier sends these from SendStaffSmsAlertJob,
     * after the transaction that raised the alert is committed.
     */
    public function sendToStaff(GymSmsAddon $addon, User $staff, string $body): SmsMessage
    {
        if ($staff->role === User::ROLE_MEMBER || (int) $staff->gym_id !== (int) $addon->gym_id) {
            throw new SmsOperationException('Staff alerts only go to staff of this gym.', 'not_staff');
        }

        if (!$this->notificationSettings->enabled('member_messages')) {
            throw new SmsOperationException('Member SMS messages are switched off in System Settings.', 'notifications_disabled');
        }

        if (!$this->sendingPolicy->unicodeEnabled() && !$this->isGsm7($body)) {
            throw new SmsOperationException(
                'This message contains characters outside the basic SMS character set, and Unicode SMS is switched off in System Settings.',
                'unicode_disabled',
            );
        }

        if (!$addon->isActive() || (!$addon->hasNumber() && !$addon->hasMessagingService())) {
            throw new SmsOperationException('No active SMS number configured.', 'no_number');
        }

        if ($staff->hasSmsOptedOut()) {
            throw new SmsOperationException('This staff member has opted out of SMS.', 'opted_out');
        }

        $toNumber = $this->memberSmsNumber($staff);
        if ($toNumber === null) {
            throw new SmsOperationException('This staff member\'s phone number cannot get texts. Save it with the country code, for example +44 7700 900123.', 'no_phone');
        }

        $rate = $this->getDestinationRate($toNumber);
        if (!$rate instanceof SmsDestinationRate) {
            throw new SmsOperationException('No SMS rate is configured for the destination country.', 'no_rate_for_country');
        }

        return $this->sendAndCharge($addon, $staff, $toNumber, $body, $rate, 'Staff alert SMS to ' . $toNumber);
    }

    /**
     * Charge the gym's credit, send one SMS through Twilio and record it.
     * Every outbound SMS a gym pays for goes through here, phone
     * verification codes included, so they all share the same row lock.
     */
    public function sendAndCharge(
        GymSmsAddon $addon,
        User $member,
        string $toNumber,
        string $body,
        SmsDestinationRate $rate,
        string $ledgerDescription,
    ): SmsMessage {
        $segments = $this->calculateSegments($body);
        $deduction = $this->calculateDeduction($rate, $segments);

        // Take the credit before calling Twilio, under a row lock. Checking a
        // stale balance and writing an absolute value afterwards let two
        // overlapping sends both pass the check and both send, with one of
        // the deductions lost. The ledger row is written with the balance
        // change, so every deduction can be traced even if recording the
        // message fails later.
        $ledgerId = $this->reserveCredit($addon, $deduction, $ledgerDescription);

        $sendOptions = [];

        if (trim((string) $addon->twilio_messaging_service_sid) !== '') {
            $sendOptions['messagingServiceSid'] = (string) $addon->twilio_messaging_service_sid;
        } else {
            $sendOptions['from'] = (string) $addon->twilio_phone_number;
        }

        try {
            $twilioMessage = $this->twilioService->sendMessage($toNumber, $body, $sendOptions);
        } catch (\Throwable $e) {
            // Nothing was sent, so give the reserved credit back.
            $this->releaseCredit($addon, $deduction, $ledgerId);

            // Twilio turning a message down is an everyday answer (a landline,
            // a member who replied STOP, a message that is too long). Left as
            // Twilio's own exception it reached the owner as a 500 page.
            if ($e instanceof TwilioException) {
                throw $this->twilioRefusal($e, $member);
            }

            throw $e;
        }

        $twilioSid = (string) ($twilioMessage->sid ?? '');

        try {
            return DB::connection($addon->getConnectionName())->transaction(function () use ($addon, $member, $toNumber, $body, $rate, $segments, $deduction, $twilioMessage, $twilioSid, $ledgerId): SmsMessage {
                $fromNumber = $addon->hasNumber() ? (string) $addon->twilio_phone_number : '';

                $message = SmsMessage::query()->create([
                    'gym_sms_addon_id' => $addon->id,
                    'member_user_id' => $member->id,
                    'direction' => 'outbound',
                    'body' => $body,
                    'from_number' => $fromNumber,
                    'to_number' => $toNumber,
                    'twilio_message_sid' => $twilioSid,
                    'twilio_status' => (string) ($twilioMessage->status ?? 'queued'),
                    'country_iso' => (string) $rate->iso_code,
                    'rate_pence_per_segment' => (int) $rate->rate_pence_per_segment,
                    'segments' => $segments,
                    'amount_deducted_pence' => $deduction,
                ]);

                SmsCreditLedger::query()->whereKey($ledgerId)->update(['reference' => $twilioSid]);

                return $message;
            });
        } catch (\Throwable $e) {
            // Twilio has the message, so the credit stays taken. Without a
            // message row a "failed" callback cannot refund it, so leave
            // enough here to match it up by hand.
            Log::error('SMS was sent and charged but could not be recorded', [
                'gym_sms_addon_id' => $addon->id,
                'ledger_id' => $ledgerId,
                'twilio_sid' => $twilioSid,
                'amount_deducted_pence' => $deduction,
                'to' => $toNumber,
                'error' => $e->getMessage(),
            ]);

            // A distinct type so a caller can tell "sent, not recorded" from
            // "not sent". It keeps the original message and wraps the error.
            throw new SmsSentButNotRecordedException($twilioSid, $e);
        }
    }

    /**
     * Turn Twilio's refusal into a message staff can act on. The credit has
     * already been given back.
     */
    private function twilioRefusal(TwilioException $e, User $member): SmsOperationException
    {
        if (!$e instanceof RestException) {
            Log::warning('Could not reach Twilio to send an SMS', ['error' => $e->getMessage()]);

            // A timeout can come after Twilio has taken the message, so it
            // may have gone out. Saying "nothing was sent" invited owners to
            // send it again and text the member twice.
            return new SmsOperationException(
                'The text service did not answer, so the text may not have gone out. You have not been charged. Check the conversation before you send it again.',
                'twilio_unreachable',
                503,
            );
        }

        $code = (int) $e->getCode();

        // 21610: the member replied STOP, UNSUBSCRIBE, CANCEL or a word like
        // it, and Twilio blocks texts to them. Record the opt-out here too,
        // so the member stops showing as someone the gym can text.
        if ($code === 21610) {
            if ($member->exists && $member->sms_opted_out_at === null) {
                $this->handleStop($member);
            }

            return new SmsOperationException(
                'This member has opted out of texts from your gym. They can reply START to opt back in.',
                'opted_out',
            );
        }

        $message = match ($code) {
            21211 => 'This phone number is not valid. Check the number and try again.',
            21614 => 'This number cannot receive texts. It may be a landline.',
            21617 => 'This message is too long. A text can be up to 1,600 characters.',
            21408 => 'Texts cannot be sent to this country.',
            21612 => 'This number cannot get texts from your gym\'s SMS number.',
            default => 'The text could not be sent, so you have not been charged. Error code: ' . $code . '.',
        };

        return new SmsOperationException($message, 'twilio_rejected');
    }

    /**
     * Lock the add-on row, check the balance covers the send, take it off and
     * write the deduction to the ledger in the same transaction. Returns the
     * ledger row id; its reference is set to the Twilio SID once sent.
     */
    private function reserveCredit(GymSmsAddon $addon, int $deduction, string $description): int
    {
        return DB::connection($addon->getConnectionName())->transaction(function () use ($addon, $deduction, $description): int {
            $locked = $addon->newQueryWithoutScopes()->whereKey($addon->getKey())->lockForUpdate()->first();
            $balance = (int) ($locked?->credit_balance_pence ?? 0);

            if ($locked === null || $balance < $deduction) {
                $addon->credit_balance_pence = $balance;
                $addon->syncOriginalAttribute('credit_balance_pence');

                throw new SmsOperationException('Insufficient SMS credit balance.', 'insufficient_balance');
            }

            $locked->credit_balance_pence = $balance - $deduction;
            $locked->save();

            $addon->credit_balance_pence = $locked->credit_balance_pence;
            $addon->syncOriginalAttribute('credit_balance_pence');

            return (int) SmsCreditLedger::query()->create([
                'gym_sms_addon_id' => $addon->id,
                'type' => 'deduction',
                'amount_pence' => -$deduction,
                'balance_after_pence' => (int) $locked->credit_balance_pence,
                'description' => $description,
                'reference' => null,
            ])->getKey();
        });
    }

    /**
     * Give back credit reserved for a send Twilio refused. The message never
     * went out, so the reservation's ledger row goes too.
     */
    private function releaseCredit(GymSmsAddon $addon, int $amount, int $ledgerId): void
    {
        DB::connection($addon->getConnectionName())->transaction(function () use ($addon, $amount, $ledgerId): void {
            $locked = $addon->newQueryWithoutScopes()->whereKey($addon->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            $locked->credit_balance_pence = (int) $locked->credit_balance_pence + $amount;
            $locked->save();

            SmsCreditLedger::query()->whereKey($ledgerId)->delete();

            $addon->credit_balance_pence = $locked->credit_balance_pence;
            $addon->syncOriginalAttribute('credit_balance_pence');
        });
    }

    public function applyTopUp(GymSmsAddon $addon, int $amountPence, string $reference): SmsCreditLedger
    {
        return DB::connection($addon->getConnectionName())->transaction(function () use ($addon, $amountPence, $reference): SmsCreditLedger {
            // Lock the row and add to what is there now. A plain read and an
            // absolute write overwrote any send that took credit in between.
            $locked = $addon->newQueryWithoutScopes()->whereKey($addon->getKey())->lockForUpdate()->firstOrFail();

            // Checked under the lock, so a second delivery of the same payment
            // waits for the first and then finds its ledger row.
            $existing = SmsCreditLedger::query()
                ->where('type', 'topup')
                ->where('reference', $reference)
                ->first();

            if ($existing instanceof SmsCreditLedger) {
                return $existing;
            }

            $locked->credit_balance_pence = (int) $locked->credit_balance_pence + $amountPence;
            $locked->save();

            $addon->credit_balance_pence = $locked->credit_balance_pence;
            $addon->syncOriginalAttribute('credit_balance_pence');

            return SmsCreditLedger::query()->create([
                'gym_sms_addon_id' => $addon->id,
                'type' => 'topup',
                'amount_pence' => $amountPence,
                'balance_after_pence' => (int) $locked->credit_balance_pence,
                'description' => 'SMS credit top-up',
                'reference' => $reference,
            ]);
        });
    }

    public function handleInbound(GymSmsAddon $addon, User $member, string $from, string $body, string $twilioSid): SmsMessage
    {
        $message = SmsMessage::query()->create([
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'direction' => 'inbound',
            'body' => $body,
            'from_number' => $from,
            'to_number' => (string) $addon->twilio_phone_number,
            'twilio_message_sid' => $twilioSid,
            'twilio_status' => 'received',
            'country_iso' => $this->getDestinationRate($from)?->iso_code,
        ]);

        if ($this->sendingPolicy->matchesOptOut($body)) {
            $this->handleStop($member);
        } elseif ($this->sendingPolicy->matchesOptIn($body) && $member->sms_opted_out_at !== null) {
            $this->handleOptIn($member);
        }

        return $message;
    }

    public function handleStop(User $member): void
    {
        $member->forceFill([
            'sms_opted_out_at' => now(),
        ])->save();
    }

    public function handleOptIn(User $member): void
    {
        $member->forceFill([
            'sms_opted_out_at' => null,
        ])->save();
    }

    /**
     * A reply from a staff number: only the opt-out and opt-in words count.
     * The reply is not kept as a conversation, because staff have no thread
     * page; a staff member who replied STOP gets no more staff alerts until
     * they reply START.
     *
     * @param  Collection<int, User>  $staff
     */
    public function handleStaffReply(Collection $staff, string $body): void
    {
        if ($this->sendingPolicy->matchesOptOut($body)) {
            foreach ($staff as $user) {
                if ($user->sms_opted_out_at === null) {
                    $this->handleStop($user);
                }
            }

            return;
        }

        if ($this->sendingPolicy->matchesOptIn($body)) {
            foreach ($staff as $user) {
                if ($user->sms_opted_out_at !== null) {
                    $this->handleOptIn($user);
                }
            }
        }
    }

    public function handleStatusCallback(string $twilioSid, string $status): void
    {
        SmsMessage::query()
            ->where('twilio_message_sid', $twilioSid)
            ->update(['twilio_status' => $status]);

        // Credit is taken when Twilio accepts the message. "failed" means
        // Twilio never sent it (and does not bill it), so give the gym its
        // credit back. "undelivered" reached the carrier and Twilio bills it,
        // so it stays charged.
        if (strtolower(trim($status)) === 'failed') {
            $this->refundFailedMessage($twilioSid);
        }
    }

    private function refundFailedMessage(string $twilioSid): void
    {
        $twilioSid = trim($twilioSid);
        if ($twilioSid === '') {
            return;
        }

        $message = SmsMessage::query()
            ->where('twilio_message_sid', $twilioSid)
            ->where('direction', 'outbound')
            ->first();

        $amount = (int) ($message?->amount_deducted_pence ?? 0);
        if (!$message || $amount <= 0) {
            return;
        }

        $addon = GymSmsAddon::query()->withoutGlobalScopes()->find($message->gym_sms_addon_id);
        if (!$addon instanceof GymSmsAddon) {
            return;
        }

        $reference = 'refund:' . $twilioSid;

        DB::connection($addon->getConnectionName())->transaction(function () use ($addon, $message, $amount, $reference): void {
            $locked = $addon->newQueryWithoutScopes()->whereKey($addon->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            // Twilio repeats callbacks; the add-on row lock serialises them,
            // so this check stops a second credit for the same message.
            $alreadyRefunded = SmsCreditLedger::query()
                ->where('gym_sms_addon_id', $addon->id)
                ->where('type', 'refund')
                ->where('reference', $reference)
                ->exists();
            if ($alreadyRefunded) {
                return;
            }

            $locked->credit_balance_pence = (int) $locked->credit_balance_pence + $amount;
            $locked->save();

            SmsCreditLedger::query()->create([
                'gym_sms_addon_id' => $addon->id,
                'type' => 'refund',
                'amount_pence' => $amount,
                'balance_after_pence' => (int) $locked->credit_balance_pence,
                'description' => 'Refund: SMS to ' . (string) $message->to_number . ' failed',
                'reference' => $reference,
            ]);
        });
    }

    private function isGsm7(string $body): bool
    {
        $chars = preg_split('//u', $body, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($chars as $char) {
            if (!str_contains(self::GSM7_BASIC, $char) && !str_contains(self::GSM7_EXTENDED, $char)) {
                return false;
            }
        }

        return true;
    }
}
