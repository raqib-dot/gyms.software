<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\User;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\ClassSchedule;
use App\Models\ClassBooking;
use App\Models\OfflineHubEvent;
use App\Services\Offline\OfflineOutboxRecorder;
use App\Events\MemberCheckedIn;
use App\Exceptions\BiometricException;
use App\Exceptions\CheckInException;
use App\Support\EmailConsent;
use App\Support\MemberQrPayload;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Carbon\Carbon;

class CheckInService
{
    protected ?BiometricService $biometricService;

    /** Set while staff sign someone in by hand: unpaid members get through. */
    protected bool $staffOverride = false;

    /**
     * How long after signing in a second PIN entry still reads as the same
     * member trying again rather than passback: a mistyped code, or someone
     * held up at the check-in who missed the barrier and has to sign in again.
     * Short enough that handing the PIN to somebody outside does not fit.
     */
    public const PASSBACK_RETRY_SECONDS = 45;

    /** A visit the desk closed to clear an anti-passback block. */
    public const CHECKOUT_SOURCE_DESK_RESET = 'desk_reset';

    /** A visit end of day closed on a manager's word that the floor is empty. */
    public const CHECKOUT_SOURCE_END_OF_DAY = 'end_of_day';

    /**
     * A visit the member left open, closed for them once it was past the
     * presence window. It has no length: nobody knows when they really left.
     */
    public const CHECKOUT_SOURCE_LEFT_OPEN = 'left_open';

    public function __construct(
        ?BiometricService $biometricService = null
    ) {
        // In normal operation Laravel should inject BiometricService. Some
        // deployments bind/construct CheckInService manually, which can result
        // in a null biometricService and permanently broken fingerprint check-in.
        //
        // Prefer the injected instance, but fall back to container resolution.
        $this->biometricService = $biometricService ?: app()->make(BiometricService::class);
    }

    /**
     * Tell the gym's cloud node about a visit this PC let through.
     *
     * Only does anything on a hub: the recorder returns null everywhere else,
     * so a cloud node runs this and nothing happens. That is deliberate — the
     * alternative is asking "are we offline?" here and in every other write
     * path, which is the kind of check that gets forgotten in one branch out
     * of five and loses a day's visits.
     *
     * Called inside the same transaction as the check-in itself, so there is
     * no moment where the gym has a visit and the queue does not.
     *
     * The visit goes up as a row and the counter as a delta. The two are not
     * the same kind of thing: the row is a fact about one person, but
     * check_ins_this_period is a number the front desk is also moving while
     * this PC is offline, and writing our copy of it would throw their visits
     * away.
     */
    private function queueForCloud(CheckIn $checkIn, ?Membership $membership, bool $newVisit): void
    {
        $recorder = app(OfflineOutboxRecorder::class);

        $ops = [$recorder->upsert($checkIn)];

        if ($membership && $newVisit) {
            $ops[] = $recorder->adjust('memberships', (string) $membership->uuid, 'check_ins_this_period', 1);
        }

        $recorder->record(
            OfflineHubEvent::TYPE_CHECK_IN,
            $ops,
            $recorder->streamForMember($checkIn->user?->uuid),
            $checkIn->created_at,
        );
    }

    /**
     * Tell the cloud somebody left.
     *
     * The same row goes up again. It is matched on its uuid at the other end,
     * so this lands as an update to the visit already sent rather than as a
     * second visit — which is also what makes it safe to send twice.
     *
     * Every way out of the building comes through here: a member tapping out,
     * a guest, the desk resetting somebody, end of day, and the sweep that
     * closes visits nobody ever closed. They differ only in checkout_source,
     * which is already on the row.
     */
    private function queueCheckOutForCloud(CheckIn $checkIn): void
    {
        $recorder = app(OfflineOutboxRecorder::class);

        $recorder->record(
            OfflineHubEvent::TYPE_CHECK_OUT,
            [$recorder->upsert($checkIn)],
            $recorder->streamForMember($checkIn->user?->uuid),
            $checkIn->checked_out_at,
        );
    }

    /**
     * Check in a member via PIN code
     */
    public function checkInByPin(int $gymId, string $pin): CheckIn
    {
        $user = $this->findMemberByPin($gymId, $pin);

        if (!$user) {
            throw CheckInException::invalidPin();
        }

        return $this->performCheckIn($gymId, $user, 'pin');
    }

    /**
     * Who a PIN belongs to: a member of this gym, or of a gym linked to it.
     *
     * The gym's own members come first. PINs are only unique within a gym,
     * so a member here must never be signed in as somebody from a partner
     * gym who happens to share their PIN.
     *
     * Failing that, a member of a linked gym whose plan lets them in here.
     * This used to go through User::findByPinAcrossGyms(), but the gym scope
     * pins every user query to the gym whose kiosk this is, so members of
     * the other gyms were never even looked at and linked-gym access turned
     * every one of them away as a wrong PIN. Anybody at a linked gym without
     * that access is still left out: telling them "not valid at this gym"
     * would tell whoever typed it that the PIN is real. Two matches is no
     * answer at all, so two linked members who share a PIN can only use it
     * at their own gyms.
     *
     * Every wrong PIN reaches the second search, so it reads as little as it
     * can: only members of the other gyms with an active membership on a
     * plan that allows linked gyms, and only the columns the PIN check
     * needs. The one match is then loaded in full.
     *
     * Public for the kiosk's PIN sign-out, which has to find the same
     * members that sign-in let in.
     */
    public function findMemberByPin(int $gymId, string $pin): ?User
    {
        $pin = trim($pin);

        $own = User::findByPin($gymId, $pin);
        if ($own) {
            return $own;
        }

        $otherGymIds = array_values(array_diff($this->resolveLinkedGymIdsForGym($gymId), [$gymId]));
        if ($otherGymIds === []) {
            return null;
        }

        $matchIds = User::query()
            ->withoutGlobalScope('gym')
            ->whereIn('gym_id', $otherGymIds)
            ->where('is_active', true)
            ->whereNotNull('pin_code')
            ->whereHas('memberships', fn ($memberships) => $memberships
                ->withoutGlobalScope('gym')
                ->where('status', Membership::STATUS_ACTIVE)
                ->whereHas('membershipPlan', fn ($plan) => $plan
                    ->withoutGlobalScope('gym')
                    ->where('allows_linked_gym_access', true)))
            ->get(['id', 'gym_id', 'pin_code'])
            ->filter(fn (User $candidate) => $candidate->verifyPin($pin))
            ->pluck('id');

        $matches = $matchIds->isEmpty()
            ? collect()
            : User::query()
                ->withoutGlobalScope('gym')
                ->whereKey($matchIds->all())
                ->get()
                ->filter(fn (User $user) => $this->mayUseLinkedGym($user, $gymId))
                ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * Whether the member's current membership lets them in at this linked gym.
     */
    protected function mayUseLinkedGym(User $user, int $gymId): bool
    {
        $membership = $this->currentMembershipOf($user);

        return $membership !== null && $this->linkedGymAllowed($membership, $gymId);
    }

    /**
     * Check in a member via fingerprint
     */
    public function checkInByFingerprint(int $gymId, string $fingerprintData): CheckIn
    {
        $format = str_contains($fingerprintData, ',') ? 'csv_bytes' : 'base64';
        Log::info('Fingerprint check-in attempt', [
            'gym_id' => $gymId,
            'biometric_service_present' => $this->biometricService !== null,
            'biometric_service_available' => $this->biometricService?->isAvailable(),
            'payload_format' => $format,
            'payload_len' => strlen(trim($fingerprintData)),
        ]);

        if (!$this->biometricService || !$this->biometricService->isAvailable()) {
            throw CheckInException::fingerprintNotRecognized(); // Service not available
        }

        try {
            $user = $this->biometricService->identifyMember($gymId, $fingerprintData);
        } catch (BiometricException $e) {
            // Only treat explicit ambiguity as ambiguous; other biometric errors
            // (invalid payload, upstream engine failure) should behave like "not recognized".
            $code = (int) $e->getCode();

            throw match (true) {
                $code === 409 => CheckInException::fingerprintAmbiguous(),
                $code >= 500 => CheckInException::fingerprintServiceOffline(),
                default => CheckInException::fingerprintNotRecognized(),
            };
        }

        if (!$user) {
            try {
                $identification = $this->biometricService?->lastIdentificationResult();
            } catch (\Throwable) {
                $identification = null;
            }

            if (($identification['fingerprint_retryable'] ?? false) === true) {
                throw CheckInException::fingerprintUnclear(
                    is_numeric($identification['match_score'] ?? null) ? (float) $identification['match_score'] : null,
                    is_numeric($identification['threshold'] ?? null) ? (float) $identification['threshold'] : null,
                );
            }

            throw CheckInException::fingerprintNotRecognized();
        }

        return $this->performCheckIn($gymId, $user, 'fingerprint');
    }

    /**
     * Check in a member via QR code
     */
    public function checkInByQrCode(int $gymId, string $qrCode): CheckIn
    {
        // Decode and verify the signed QR payload rather than relying on a stored qr_code column.
        $decoded = MemberQrPayload::decode($qrCode);

        if (!is_array($decoded)) {
            throw CheckInException::invalidQrCode();
        }

        $homeGymId = (int) $decoded['gym_id'];
        $memberId = (int) $decoded['member_id'];

        // Allow QR check-in at a linked gym, but still require the membership plan
        // to explicitly allow linked-gym access.
        if ($homeGymId !== $gymId) {
            $linked = $this->resolveLinkedGymIdsForGym($homeGymId);
            if (!in_array($gymId, $linked, true)) {
                throw CheckInException::invalidQrCode();
            }
        }

        // The gym scope pins users to the gym whose kiosk this is, and saw a
        // linked gym's member as out of bounds: every one of them read as an
        // invalid code. The gym is named here and was checked above.
        $user = User::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $homeGymId)
            ->where('id', $memberId)
            ->where('is_active', true)
            ->first();

        if (!$user) {
            throw CheckInException::invalidQrCode();
        }

        return $this->performCheckIn($gymId, $user, 'qr_code');
    }

    /**
     * Who an RFID card belongs to. Cards carry whatever the gym programmed
     * onto them — the member QR payload (the code on the member card) or the
     * member number — so both resolve, at the sign-in and sign-out door alike.
     */
    public function findMemberByRfidCard(int $gymId, string $cardId): ?User
    {
        $cardId = trim($cardId);
        if ($cardId === '') {
            return null;
        }

        $decoded = MemberQrPayload::decode($cardId);
        if (is_array($decoded)) {
            // A card carrying the member QR payload must be read the same way
            // the camera reads it — including at a partner gym in the same
            // network. Otherwise the identical string is accepted by the
            // scanner and refused by the wedge reader beside it.
            $homeGymId = (int) $decoded['gym_id'];
            $reachable = $homeGymId === $gymId
                || in_array($gymId, $this->resolveLinkedGymIdsForGym($homeGymId), true);

            if ($reachable) {
                // Past the gym scope for the same reason as checkInByQrCode().
                $user = User::query()
                    ->withoutGlobalScope('gym')
                    ->where('gym_id', $homeGymId)
                    ->where('id', (int) $decoded['member_id'])
                    ->where('is_active', true)
                    ->first();

                if ($user) {
                    return $user;
                }
            }
        }

        // The member-number fallback stays scoped to this gym: numbers are
        // only unique per gym, so widening it across a network could resolve
        // one gym's card to another gym's member.
        return User::where('gym_id', $gymId)
            ->where('member_number', $cardId)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Check in a member via an RFID card.
     */
    public function checkInByRfid(int $gymId, string $cardId): CheckIn
    {
        $user = $this->findMemberByRfidCard($gymId, $cardId);

        if (!$user) {
            throw CheckInException::invalidRfidCard();
        }

        return $this->performCheckIn($gymId, $user, 'rfid');
    }

    /**
     * Manual check in by staff
     */
    public function manualCheckIn(int $gymId, int $userId, int $staffId): CheckIn
    {
        $user = User::where('gym_id', $gymId)
            ->where('id', $userId)
            ->where('is_active', true)
            ->first();

        if (!$user) {
            throw CheckInException::memberNotFound();
        }

        // Staff at the desk can let an unpaid member in; that is their call.
        $this->staffOverride = true;
        try {
            $checkIn = $this->performCheckIn($gymId, $user, 'manual', null, enforceDeskHold: false, enforceAntiPassback: false);
        } finally {
            $this->staffOverride = false;
        }
        // Who let them in. Not flagged is_manual_override: that marks a desk
        // review of an entry, and a sign-in by hand is an ordinary visit.
        $checkIn->forceFill(['override_by' => $staffId])->save();

        return $checkIn;
    }

    /**
     * Guest check in
     *
     * A kiosk passes $guestsAllowed for its own terminal: the same answer that
     * decided whether its screen offered the guest tiles. Left null, the gym's
     * setting is used.
     */
    public function guestCheckIn(int $gymId, array $guestData, ?int $hostMemberId = null, ?bool $guestsAllowed = null): CheckIn
    {
        $gym = Gym::findOrFail($gymId);

        // Validate guest check-in is allowed
        $kioskSettings = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : [];
        $allowGuests = $guestsAllowed ?? (array_key_exists('allow_guest_checkin', $kioskSettings)
            ? (bool) $kioskSettings['allow_guest_checkin']
            : (bool) $gym->getSetting('allow_guest_checkins', true));

        if (!$allowGuests) {
            throw CheckInException::guestsNotAllowed();
        }

        return DB::transaction(function () use ($gym, $gymId, $guestData, $hostMemberId) {
            // How many guests one member may bring in a day. This counted
            // guest rows whose user_id was the host's, but a guest row carries
            // the guest's own id (or none) and the host was never saved, so the
            // count was always 0 and a member could bring any number of guests.
            // The host now goes on the guest's row and is counted from there.
            // A gym database without the column yet cannot count, so it lets
            // the guest in rather than turning them away.
            //
            // Zero or less means no limit, the way the plan limits read it:
            // a gym that saved 0 has not banned guests (that is the
            // allow_guest_checkin switch above), and until now nobody was
            // ever held to this number. The count is per gym: a member who
            // trains at two gyms in a network gets each gym's allowance at
            // each.
            $maxGuests = $gym->getSetting('max_guests_per_member', 2);
            $maxGuests = is_numeric($maxGuests) ? (int) $maxGuests : 2;

            if ($hostMemberId && $maxGuests > 0 && CheckIn::supportsHostMember()) {
                // Held until the guest row is written, so two guests signed in
                // at once cannot both take the last place.
                User::query()->withoutGlobalScope('gym')->whereKey($hostMemberId)->lockForUpdate()->first();

                $guestsToday = CheckIn::forGym($gymId)
                    ->successful()
                    ->guests()
                    ->where('host_member_id', $hostMemberId)
                    ->today()
                    ->count();

                if ($guestsToday >= $maxGuests) {
                    throw CheckInException::guestLimitExceeded();
                }
            }

            // Optionally create or re-use a lightweight member record for the guest
            // when an email is provided so that guests appear in the users table
            // (as expected by the feature tests) while still treating the visit as
            // a guest check-in in the check_ins table.
            $user = null;

            // Normalise name parts so that first_name / last_name match what the
            // kiosk sends (and what the feature tests assert on).
            $fullName = $guestData['name'] ?? '';
            $firstName = $guestData['first_name'] ?? null;
            $lastName = $guestData['last_name'] ?? null;

            if ($fullName && (!$firstName || !$lastName)) {
                $parts = preg_split('/\s+/', trim($fullName));
                $firstName = $firstName ?? ($parts[0] ?? null);
                if (!$lastName) {
                    $lastName = count($parts) > 1
                        ? implode(' ', array_slice($parts, 1))
                        : null;
                }
            }

            if (!empty($guestData['email'])) {
                $user = User::firstOrNew([
                    'gym_id' => $gymId,
                    'email' => $guestData['email'],
                ]);

                // The guest form checks nothing about the person: no desk
                // hold, no membership, no payment. Attaching the visit to a
                // real member's account recorded a successful visit on it, so
                // a member on hold, lapsed or unpaid walked in by typing their
                // own email as a "guest", counted as on site and showed as a
                // verified visit. A member has to use their own sign-in, where
                // those checks run. Only a record the guest form itself made
                // (no memberships, no hold, a plain member account) is re-used.
                if ($user->exists && ! $this->mayReuseAsGuestRecord($user)) {
                    throw new CheckInException(
                        'This email belongs to a member here. Please sign in with your PIN or card, or see reception.',
                        403,
                        null,
                        (int) $user->id,
                        ['failure_reason' => 'member_used_guest_form']
                    );
                }

                $existingPreferences = is_array($user->notification_preferences)
                    ? $user->notification_preferences
                    : [];

                $marketingConsent = array_key_exists('marketing_consent', $guestData)
                    ? (bool) $guestData['marketing_consent']
                    : null;
                $transactionalConsent = array_key_exists('transactional_consent', $guestData)
                    ? (bool) $guestData['transactional_consent']
                    : null;

                if ($user->exists) {
                    // A guest form grants consent; it must never withdraw it.
                    // For somebody who already has a record here an unticked box
                    // means "not asked on this visit", not "opt me out" — and a
                    // definite false cleared marketing consent given elsewhere
                    // every time they signed a visitor in.
                    if ($marketingConsent === false) {
                        $marketingConsent = null;
                    }

                    // mergePreferences stamps one shared collected_at/source for
                    // both flags, so re-asserting a preference that has not
                    // changed would overwrite the record of where the original
                    // consent actually came from. Only a real change is an event
                    // worth recording.
                    if ($marketingConsent !== null
                        && array_key_exists('marketing_opt_in', $existingPreferences)
                        && (bool) $existingPreferences['marketing_opt_in'] === $marketingConsent) {
                        $marketingConsent = null;
                    }

                    if ($transactionalConsent !== null
                        && array_key_exists('transactional_opt_in', $existingPreferences)
                        && (bool) $existingPreferences['transactional_opt_in'] === $transactionalConsent) {
                        $transactionalConsent = null;
                    }
                }

                $user->fill([
                    'notification_preferences' => EmailConsent::mergePreferences(
                        existing: $existingPreferences,
                        transactional: $transactionalConsent,
                        marketing: $marketingConsent,
                        source: 'kiosk_guest_check_in',
                    ),
                ]);

                if (!$user->exists) {
                    $user->fill([
                        'role' => 'member',
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'phone' => $guestData['phone'] ?? null,
                        // Guests get a random password nobody knows; they can
                        // be invited to set their own later. This used to be
                        // one fixed string for every guest, so anyone who knew
                        // a guest's email could sign in to the member portal
                        // as them.
                        'password' => bcrypt(Str::random(64)),
                        'is_active' => true,
                    ]);
                }

                $user->save();
            }

            $checkIn = CheckIn::createGuestCheckIn(
                $gymId,
                $guestData['name'],
                $guestData['email'] ?? null,
                $guestData['phone'] ?? null,
                $hostMemberId,
                $user?->id,
                $guestData['company_name'] ?? null,
                $guestData['reason_for_visit'] ?? null,
                $guestData['visitor_category'] ?? null
            );

            return $checkIn;
        });
    }

    /**
     * Can the guest form attach a visit to this existing account?
     *
     * Yes for an account an earlier guest visit made: a plain member record
     * with no membership and no desk hold. Anyone with a membership (active,
     * lapsed or unpaid), anyone on hold, and any staff account has a proper
     * way in that checks them, and must use it.
     */
    protected function mayReuseAsGuestRecord(User $user): bool
    {
        return (string) $user->role === 'member'
            && ! $user->isHeldAtDesk()
            && ! $user->memberships()->withoutGlobalScopes()->exists();
    }

    /**
     * Check in for a specific class
     */
    public function classCheckIn(int $gymId, int $userId, int $scheduleId): CheckIn
    {
        $user = User::findOrFail($userId);
        $schedule = ClassSchedule::findOrFail($scheduleId);

        // Verify user has a booking
        $booking = ClassBooking::where('user_id', $userId)
            ->where('class_schedule_id', $scheduleId)
            ->whereIn('status', ['confirmed', 'waitlist_confirmed'])
            ->first();

        if (!$booking) {
            throw CheckInException::noBookingFound();
        }

        // Check if class is within check-in window
        $checkInWindow = $schedule->gymClass->check_in_window_minutes ?? 30;
        $windowStart = $schedule->starts_at->copy()->subMinutes($checkInWindow);
        $windowEnd = $schedule->ends_at;

        if (!now()->between($windowStart, $windowEnd)) {
            throw CheckInException::outsideCheckInWindow();
        }

        return DB::transaction(function () use ($gymId, $user, $booking, $schedule) {
            $checkIn = $this->performCheckIn($gymId, $user, 'class_booking', $schedule->id);
            
            // Mark booking as attended
            $booking->checkIn();

            return $checkIn;
        });
    }

    /**
     * Check out a member
     */
    public function checkOut(int $checkInId): CheckIn
    {
        // Past the gym scope. Both callers have already found this visit
        // among the ones the terminal may close, which includes a linked
        // gym's visitors. Without a shared dataset the scope hid those, so
        // a visitor who signed in next door got a 404 and could not leave.
        $checkIn = CheckIn::query()->withoutGlobalScope('gym')->findOrFail($checkInId);

        // Held members are stopped on the way out too, so the desk gets to
        // speak to them before they leave. Loaded past the gym scope, which
        // hides a member from a linked gym and let them out unstopped.
        $member = $checkIn->user_id
            ? User::query()->withoutGlobalScope('gym')->find($checkIn->user_id)
            : null;

        if ($member?->isHeldAtDesk()) {
            throw CheckInException::heldAtDesk(
                $checkIn->user_id,
                'Please see the front desk before you sign out.'
            );
        }

        if ($checkIn->checked_out_at) {
            throw CheckInException::alreadyCheckedOut();
        }

        $checkIn->update([
            'checked_out_at' => now(),
            // Carbon 3 signs the diff, and this direction is negative — which
            // stored below-zero durations the confirmation screen showed as "--".
            'duration_minutes' => (int) max(0, $checkIn->checked_in_at->diffInMinutes(now())),
        ]);

        $checkIn = $checkIn->fresh();

        $this->queueCheckOutForCloud($checkIn);

        // A repeat scan (the barrier did not open, a second tap on the reader)
        // leaves the member with more than one open visit. They have walked
        // out of all of them, so close the rest too. Left open, the older one
        // turned their next PIN away as "already signed in" and kept them in
        // the occupancy count for hours after they had gone.
        //
        // Only visits still inside the presence window. Older open visits do
        // no harm left alone: nothing counts them as inside, and every
        // average skips a visit with no sign-out time. Closing them here
        // gave each one a made-up twelve hours, which the visit-length
        // figures (several read the two timestamps, not duration_minutes)
        // then counted as real, and a member who never signs out had every
        // one of them closed inside this one tap. Tidying those up is
        // autoCheckOutStaleCheckIns' job, which marks them as left open.
        if ($checkIn->user_id) {
            $leftovers = CheckIn::forGym((int) $checkIn->gym_id)
                ->successful()
                ->byMember((int) $checkIn->user_id)
                ->stillOnSite()
                ->whereNull('checked_out_at')
                ->whereKeyNot($checkIn->id)
                ->get();

            foreach ($leftovers as $leftover) {
                $leftover->update([
                    'checked_out_at' => now(),
                    'duration_minutes' => (int) max(0, $leftover->checked_in_at->diffInMinutes(now())),
                ]);

                $this->queueCheckOutForCloud($leftover);
            }
        }

        return $checkIn;
    }

    /**
     * Sign a member out of every visit they still have open, on the desk's
     * say-so, and report how many were closed.
     *
     * This is what clears an anti-passback block: somebody left without
     * signing out, so the record says they are inside and their next PIN entry
     * is turned away. It deliberately does not touch the barrier — staff are
     * correcting a record, not letting anybody through a door — and it ignores
     * a desk hold, because the desk is the one asking.
     */
    public function closeOpenVisitsForMember(int $gymId, int $userId): int
    {
        return $this->closeVisits(
            CheckIn::forGym($gymId)->successful()->byMember($userId)->stillOnSite()->get(),
            self::CHECKOUT_SOURCE_DESK_RESET
        );
    }

    /**
     * How many people the board is showing as on site, counted fresh and
     * deduplicated the way the roster is.
     *
     * Deliberately not the cached occupancy figure: end of day asks this to
     * decide whether a manager has to confirm, and a minute-old number could
     * wave through somebody who walked in thirty seconds ago.
     */
    public function countOnSite(int $gymId): int
    {
        return CheckIn::forGym($gymId)
            ->successful()
            ->stillOnSite()
            ->get(['id', 'user_id'])
            ->unique(fn (CheckIn $visit) => $visit->user_id ?? 'guest:' . $visit->id)
            ->count();
    }

    /**
     * Close every visit the gym still has open. End of day runs this once the
     * manager has confirmed the floor is empty, so the new day starts from a
     * roster nobody has to unpick by hand.
     */
    public function closeOpenVisitsForGym(int $gymId): int
    {
        return $this->closeVisits(
            CheckIn::forGym($gymId)->successful()->stillOnSite()->get(),
            self::CHECKOUT_SOURCE_END_OF_DAY
        );
    }

    /**
     * @param  Collection<int, CheckIn>  $visits
     */
    private function closeVisits(Collection $visits, string $source): int
    {
        foreach ($visits as $visit) {
            $visit->update([
                'checked_out_at' => now(),
                'duration_minutes' => (int) max(0, $visit->checked_in_at->diffInMinutes(now())),
                // Nobody tapped out for these, so they are marked apart from
                // the visits members closed themselves.
                'checkout_source' => $source,
            ]);

            $this->queueCheckOutForCloud($visit);
        }

        return $visits->count();
    }

    /**
     * Get current check-ins for a gym
     */
    public function getCurrentOccupancy(int $gymId, ?Gym $gym = null): array
    {
        // Occupancy shown in the UI is "how many people are currently in the gym".
        // We scope to today to avoid stale un-checked-out rows from previous days inflating the count.
        // Multiple sign-ins from the same member (double scan / kiosk retry) should not
        // inflate occupancy — hence the distinct count. An aggregate, not hydrated
        // models: this runs on every kiosk sign-in screen payload, and it used to
        // load every active check-in row with its user just to count them.
        //
        // Guest visits have no user_id, and COUNT(DISTINCT user_id) alone would
        // drop them entirely. Each one is a different person (site visitors
        // give no email, so nothing ties two of them together), so each open
        // guest visit counts once, the way countOnSite and the monitoring
        // roster count them. Counting them all as one showed five contractors
        // on site as a single person.
        //
        // Every sign-in that went through counts, whatever its is_valid flag
        // (CheckIn::createForUser marks an expired membership's sign-in not
        // valid, but the person is still in the building). countOnSite, the
        // dashboard and the monitoring roster count them the same way.
        $counts = CheckIn::forGym($gymId)
            ->successful()
            ->stillOnSite()
            ->selectRaw('COUNT(DISTINCT user_id) as member_count, COUNT(*) - COUNT(user_id) as guest_rows')
            ->first();

        $currentCount = (int) ($counts->member_count ?? 0) + (int) ($counts->guest_rows ?? 0);

        $gym ??= Gym::find($gymId);
        $maxCapacity = (int) ($gym?->getSetting('max_capacity', 100) ?? 100);
        if ($maxCapacity <= 0) {
            $maxCapacity = 100;
        }

        return [
            'current_count' => $currentCount,
            'max_capacity' => $maxCapacity,
            'capacity_percentage' => round(($currentCount / max(1, $maxCapacity)) * 100, 1),
        ];
    }

    /**
     * Get check-in statistics for a gym
     */
    public function getStatistics(int $gymId, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $from = $from ?? now()->startOfMonth();
        $to = $to ?? now();

        $checkIns = CheckIn::forGym($gymId)
            ->whereBetween('checked_in_at', [$from, $to]);

        $totalCheckIns = $checkIns->count();

        $uniqueMembers = (clone $checkIns)
            ->whereNotNull('user_id')
            ->distinct('user_id')
            ->count('user_id');

        $avgDuration = (clone $checkIns)
            ->whereNotNull('duration_minutes')
            ->avg('duration_minutes');

        $byMethod = (clone $checkIns)
            ->selectRaw('check_in_method, COUNT(*) as count')
            ->groupBy('check_in_method')
            ->pluck('count', 'check_in_method')
            ->toArray();

        $byHour = (clone $checkIns)
            ->selectRaw('HOUR(checked_in_at) as hour, COUNT(*) as count')
            ->groupBy('hour')
            ->orderBy('hour')
            ->pluck('count', 'hour')
            ->toArray();

        $byDayOfWeek = (clone $checkIns)
            ->selectRaw('DAYOFWEEK(checked_in_at) as day, COUNT(*) as count')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('count', 'day')
            ->toArray();

        return [
            'total_check_ins' => $totalCheckIns,
            'unique_members' => $uniqueMembers,
            'average_duration_minutes' => round($avgDuration ?? 0),
            'by_method' => $byMethod,
            'peak_hours' => $byHour,
            'by_day_of_week' => $byDayOfWeek,
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
        ];
    }

    /**
     * Whether the member is signed in from long enough ago that another PIN
     * entry cannot be the same person fumbling the keypad.
     */
    protected function hasOpenVisitPastRetryWindow(int $gymId, User $user): bool
    {
        return CheckIn::forGym($gymId)
            ->successful()
            ->byMember($user->id)
            ->stillOnSite()
            ->where('checked_in_at', '<=', now()->subSeconds(self::PASSBACK_RETRY_SECONDS))
            ->exists();
    }

    /**
     * Perform the actual check-in
     */
    protected function performCheckIn(
        int $gymId,
        User $user,
        string $method,
        ?int $classScheduleId = null,
        bool $enforceDeskHold = true,
        bool $enforceAntiPassback = true
    ): CheckIn {
        // The front desk has asked to see this member (monitoring station →
        // Hold at desk). Nothing else about their membership matters until
        // staff clear the hold. Staff signing someone in by hand are the desk,
        // so they are not stopped by it.
        if ($enforceDeskHold && $user->isHeldAtDesk()) {
            throw CheckInException::heldAtDesk($user->id);
        }

        // A PIN is the one credential a member can hand to somebody else, so a
        // second entry on one while their visit is still open is how an unpaid
        // guest gets through the barrier. A fingerprint is exempt: it proves
        // the member is the person at the door, so a repeat scan is them.
        if ($enforceAntiPassback && $method === 'pin' && $this->hasOpenVisitPastRetryWindow($gymId, $user)) {
            throw CheckInException::alreadySignedIn($user->id);
        }

        // Validate membership. The visit limit waits until we know whether
        // this is a new visit (below).
        $validationResult = $this->validateMembership($user, $gymId, checkVisitLimit: false);

        if (!$validationResult['allowed']) {
            throw CheckInException::membershipInvalid($validationResult['reason'], $user->id, $validationResult['message'] ?? null);
        }

        return DB::transaction(function () use ($gymId, $user, $method, $classScheduleId, $validationResult) {
            // Lock the member row so concurrent kiosk retries don't double-count a "new entry"
            // (capacity + membership visit counters). Past the gym scope: a
            // member from a linked gym is not in this gym's scope, and the
            // lock silently took nothing.
            User::query()->withoutGlobalScope('gym')->whereKey($user->id)->lockForUpdate()->first();

            // Determine whether the member is already inside.
            //
            // IMPORTANT: A repeat sign-in (double scan / kiosk retry) must NOT:
            // - auto-checkout the previous visit, or
            // - increase occupancy / consume an extra visit.
            //
            // Presence is bounded by elapsed time, not the calendar day. Scoped
            // to today, a member who signed in at 23:59 and scanned again at
            // 00:05 read as a new arrival: a second visit charged against their
            // limit, and their first one left open with nothing to close it.
            $alreadyInGym = CheckIn::forGym($gymId)
                ->successful()
                ->byMember($user->id)
                ->stillOnSite()
                ->lockForUpdate()
                ->exists();

            // Whether this sign-in starts a new visit, for the plan's visit
            // limit. Occupancy above keeps the whole presence window, but a
            // visit is shorter: only a sign-in soon after the visit began
            // (the member who missed the barrier and signs in again, or
            // scans at a second door) or a class check-in while inside is
            // part of it. A member who never signs out and comes back in the
            // evening is on a new visit. Membership::visitsBetween() counts
            // by the same rule.
            $newVisit = !$alreadyInGym || !CheckIn::repeatsOpenVisit((int) $user->id, $gymId, $method);

            if ($newVisit) {
                // A new visit uses one of the plan's visits, so the limit is
                // checked here. A repeat sign-in uses none, so it is not: it
                // is part of a visit that was allowed. Checked before the
                // transaction, a plan with one visit a day turned that retry
                // away as "visit limit reached" and locked a paying member
                // out for the day. Checked under the lock, two doors at once
                // cannot both take the last visit.
                $refusal = $this->visitLimitRefusal($validationResult['membership'], $user);
                if ($refusal !== null) {
                    throw CheckInException::membershipInvalid($refusal['reason'], $user->id);
                }
            }

            if (!$alreadyInGym) {
                // New occupant entering: enforce capacity.
                $this->validateCapacity($gymId);
            }

            // Always record the check-in attempt as a successful check-in event.
            $checkIn = CheckIn::create([
                'gym_id' => $gymId,
                'user_id' => $user->id,
                'membership_id' => $validationResult['membership']?->id,
                'check_in_method' => $method,
                'status' => 'success',
                'is_valid' => true,
                'validation_status' => 'valid',
            ]);

            // The member is known already. Loading them through the relation
            // goes through the gym scope, which hides a member from a linked
            // gym, and the kiosk's reply and the cloud queue read it.
            $checkIn->setRelation('user', $user);

            // Keep membership counters in sync so visit-limit enforcement is reliable.
            // Only increment "visits" when this sign-in starts a new visit.
            if ($validationResult['membership']) {
                $validationResult['membership']->update([
                    'last_check_in_at' => now(),
                ]);

                if ($newVisit) {
                    $validationResult['membership']->increment('check_ins_this_period');
                }
            }

            // The member's own last visit. Reach's "visited in the last 7
            // days" and "no visits for 14/30 days" segments and the dormant
            // members report read this column, and nothing on this path used
            // to set it: every member looked like they never came, so people
            // who trained that day got win-back mail. Straight to the table,
            // so a sign-in does not move updated_at or fire the user observers.
            User::query()->withoutGlobalScope('gym')->whereKey($user->id)->toBase()->update(['last_check_in_at' => now()]);

            $this->queueForCloud($checkIn, $validationResult['membership'], $newVisit);

            // Fire event for real-time updates; swallow broadcast transport
            // failures (e.g. missing local Pusher server) so they don't break
            // core check-in flows or feature tests.
            try {
                event(new MemberCheckedIn($checkIn));
            } catch (BroadcastException $e) {
                Log::warning('MemberCheckedIn broadcast failed', [
                    'check_in_id' => $checkIn->id,
                    'gym_id' => $gymId,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }

            Log::info('Member checked in', [
                'gym_id' => $gymId,
                'user_id' => $user->id,
                'check_in_id' => $checkIn->id,
                'method' => $method,
            ]);

            return $checkIn;
        });
    }

    /**
     * The member's own memberships, wherever they hold them.
     *
     * Kiosk requests run with the gym scope pinned to the gym whose kiosk it
     * is. A member from a linked gym holds their membership at home, so
     * through that scope they had none, and their plan could not be read
     * either. The member is already known, so their own rows are the whole
     * answer.
     */
    protected function membershipsOf(User $user): HasMany
    {
        return $user->memberships()->withoutGlobalScope('gym');
    }

    /**
     * The member's current membership (as User::getCurrentMembership()),
     * with its plan loaded past the gym scope for the same reason.
     */
    protected function currentMembershipOf(User $user): ?Membership
    {
        $active = $this->membershipsOf($user)
            ->where('status', 'active')
            ->latest('start_date')
            ->get();

        foreach ($active as $candidate) {
            if (! $candidate->relationLoaded('membershipPlan')) {
                $candidate->setRelation(
                    'membershipPlan',
                    $candidate->membershipPlan()->withoutGlobalScope('gym')->withTrashed()->first()
                );
            }
        }

        // The same rule as User::getCurrentMembership(): a one-off pass that
        // has run out does not win over a membership that is still running,
        // or the door turns away a member who is paid up.
        return $active->first(fn (Membership $membership): bool => ! $membership->isLapsedOneOffPass())
            ?? $active->first();
    }

    /**
     * Validate member's membership status
     *
     * @param  int|null  $targetGymId  the gym the member is signing in at;
     *                                 their membership's gym when not given
     * @param  bool  $checkVisitLimit  false when the caller checks the visit
     *                                 limit itself, once it knows whether
     *                                 this is a new visit (performCheckIn)
     */
    protected function validateMembership(User $user, ?int $targetGymId = null, bool $checkVisitLimit = true): array
    {
        // Use the concrete Membership model rather than the relation object
        $membership = $this->currentMembershipOf($user);

        // All they have running is a day pass whose day has gone, and they
        // have since signed up to something not yet paid for. That is what
        // they are asked to pay, not another day pass.
        if ($membership?->isLapsedOneOffPass() && $user->hasUnpaidMembership()) {
            $membership = null;
        }

        if (!$membership) {
            $awaitingReceptionPayment = $this->membershipsOf($user)
                ->where('status', Membership::STATUS_AWAITING_RECEPTION_PAYMENT)
                ->latest('start_date')
                ->first();

            if ($awaitingReceptionPayment) {
                return [
                    'allowed' => false,
                    'reason' => 'awaiting_reception_payment',
                    'membership' => $awaitingReceptionPayment,
                ];
            }

            $pendingMembership = $this->membershipsOf($user)
                ->where('status', Membership::STATUS_PENDING)
                ->latest('start_date')
                ->first();

            if ($pendingMembership) {
                return [
                    'allowed' => false,
                    'reason' => 'membership_unpaid',
                    'membership' => $pendingMembership,
                ];
            }

            // Check if they ever had a membership
            $hasExpired = $this->membershipsOf($user)
                ->where('status', 'expired')
                ->exists();

            return [
                'allowed' => false,
                'reason' => $hasExpired ? 'membership_expired' : 'no_membership',
                'membership' => null,
            ];
        }

        // Check if membership is paused
        if ($membership->isPaused()) {
            return [
                'allowed' => false,
                'reason' => 'membership_paused',
                'membership' => $membership,
            ];
        }

        // Sold to start on a later date: active, but not usable yet.
        if ($membership->hasNotStarted()) {
            return [
                'allowed' => false,
                'reason' => 'membership_not_started',
                'membership' => $membership,
            ];
        }

        // The last recurring payment failed and has not been made good. This
        // comes before the plain overdue check so the kiosk can say why. A gym
        // can allow a few days' grace (Settings > Billing); inside it the
        // member gets in, and the owner is still told they are here.
        // Inside the grace period the member still has to pass every other
        // rule below (access hours, visit limits, which gyms they may use);
        // returning straight away here let an off-peak or single-site member
        // in at any hour and at any linked gym while their payment was late.
        $graceWarning = null;
        if ($membership->isPastDue()) {
            if (!$this->staffOverride && !$this->withinPaymentGracePeriod($membership)) {
                return [
                    'allowed' => false,
                    'reason' => 'payment_failed',
                    'membership' => $membership,
                ];
            }

            $graceWarning = 'payment_failed';
        }

        // Cancelled at the end of its period, and that period is over. It is
        // not overdue: nothing is owed and nothing will be taken.
        if ($membership->cancelled_at !== null && $membership->isExpired()) {
            return [
                'allowed' => false,
                'reason' => 'membership_expired',
                'membership' => $membership,
            ];
        }

        // Membership overdue (treat as inactive)
        if ($membership->isOverdue() && !$membership->isPastDue()) {
            return [
                'allowed' => false,
                'reason' => 'membership_overdue',
                'membership' => $membership,
                'message' => $this->overdueWhileCollectingMessage($membership),
            ];
        }

        $targetGymId = $targetGymId ?? (int) $membership->gym_id;

        // Check access restrictions (e.g., time-based)
        if (!$membership->canAccessNow($graceWarning !== null)) {
            return [
                'allowed' => false,
                'reason' => 'access_restricted',
                'membership' => $membership,
            ];
        }

        // Check visit limits
        if ($checkVisitLimit && ($refusal = $this->visitLimitRefusal($membership, $user)) !== null) {
            return $refusal;
        }

        // Cross-gym check-in: only allow when the plan explicitly grants linked-gym access
        // AND the target gym is in the same linked group.
        if ($targetGymId !== (int) $membership->gym_id && ! $this->linkedGymAllowed($membership, $targetGymId)) {
            return [
                'allowed' => false,
                'reason' => 'linked_gym_not_allowed',
                'membership' => $membership,
            ];
        }

        $result = [
            'allowed' => true,
            'reason' => null,
            'membership' => $membership,
        ];

        if ($graceWarning !== null) {
            $result['warning'] = $graceWarning;
        }

        return $result;
    }

    /**
     * The refusal to give when the membership has used up its visits, or
     * null when it has not (or there is no membership to count against).
     */
    protected function visitLimitRefusal(?Membership $membership, User $user): ?array
    {
        if (!$membership || !$membership->hasReachedVisitLimit()) {
            return null;
        }

        Log::info('Check-in blocked: visit limit reached', [
            'membership_id' => $membership->id,
            'user_id' => $user->id,
            'gym_id' => $membership->gym_id,
            'plan_id' => $membership->membership_plan_id,
            'visit_limit_per_period' => $membership->membershipPlan?->visit_limit_per_period,
            'max_access_per_day' => $membership->membershipPlan?->max_access_per_day,
            'check_ins_this_period_cached' => $membership->check_ins_this_period,
            'last_billing_date' => $membership->last_billing_date?->toDateString(),
            'next_billing_date' => $membership->next_billing_date?->toDateString(),
        ]);

        return [
            'allowed' => false,
            'reason' => 'visit_limit_reached',
            'membership' => $membership,
        ];
    }

    /**
     * Whether this membership may be used at another gym: its plan grants
     * linked-gym access, the gym is in the same network, and it is one of
     * the gyms the plan names (when it names any).
     */
    protected function linkedGymAllowed(Membership $membership, int $targetGymId): bool
    {
        $plan = $membership->membershipPlan;
        if (!$plan || !($plan->allows_linked_gym_access ?? false)) {
            return false;
        }

        $linked = $this->resolveLinkedGymIdsForGym((int) $membership->gym_id);
        if (!in_array($targetGymId, $linked, true)) {
            return false;
        }

        $subset = $plan->linked_gym_access_gym_ids ?? null;
        if (is_array($subset) && count($subset) > 0) {
            $subset = array_values(array_unique(array_map('intval', $subset)));
            if (!in_array($targetGymId, $subset, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What an overdue member is told when their Direct Debit or card takes
     * the period by itself: the payment has not come through yet (GoCardless
     * moves the due date on only once it confirms). The kiosk offers them no
     * way to pay, so "Please renew" would ask for something they cannot do.
     * Null for everyone else, who keeps the usual wording.
     */
    private function overdueWhileCollectingMessage(Membership $membership): ?string
    {
        return match (app(MembershipRenewalChargeService::class)->automaticPaymentProvider($membership)) {
            null => null,
            'stripe' => 'Your card is charged automatically, but your latest payment has not come through yet. Please see reception.',
            default => 'Your Direct Debit is active, but your latest payment has not come through yet. Please see reception.',
        };
    }

    /**
     * Whether a past-due member is still inside the gym's grace period. With
     * no grace period saved they are stopped straight away.
     */
    public function withinPaymentGracePeriod(Membership $membership): bool
    {
        if (!$membership->isPastDue() || !$membership->past_due_since) {
            return false;
        }

        $gym = $membership->gym ?? Gym::find($membership->gym_id);
        $graceDays = (int) ($gym?->getSetting('payments.direct_debit.grace_period_days', 0) ?? 0);

        if ($graceDays <= 0) {
            return false;
        }

        return $membership->past_due_since->copy()->addDays($graceDays)->isFuture();
    }

    /**
     * Resolve gym ids in the same linked-gym network as the given gym.
     */
    protected function resolveLinkedGymIdsForGym(int $gymId): array
    {
        $gym = Gym::find($gymId);
        if (!$gym) {
            return [$gymId];
        }

        $network = $gym->gymNetwork;
        if (!$network) {
            return [$gymId];
        }

        $ids = $network->gyms()->pluck('id')->all();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!in_array($gymId, $ids, true)) {
            $ids[] = $gymId;
        }

        return $ids;
    }

    /**
     * Validate gym is not at capacity
     */
    protected function validateCapacity(int $gymId): void
    {
        $gym = Gym::find($gymId);
        $maxCapacity = $gym?->getSetting('max_capacity');

        if (!$maxCapacity) {
            return; // No limit set
        }

        // Capacity should reflect *unique people currently in the gym*, not raw check-in rows.
        // Members are counted once however often they scanned. Visitors signed
        // in without an email have no user_id, and a plain COUNT(DISTINCT
        // user_id) skipped them, so a gym at its fire limit kept letting
        // members in while contractors and visitors were on site.
        $counts = CheckIn::forGym($gymId)
            ->successful()
            ->stillOnSite()
            ->selectRaw('COUNT(DISTINCT user_id) as member_count, COUNT(*) - COUNT(user_id) as guest_rows')
            ->first();

        $currentCount = (int) ($counts->member_count ?? 0) + (int) ($counts->guest_rows ?? 0);

        if ($currentCount >= $maxCapacity) {
            throw CheckInException::gymAtCapacity();
        }
    }

    /**
     * Auto check-out members who have been in too long
     */
    public function autoCheckOutStaleCheckIns(int $gymId, int $maxHours = 12): int
    {
        $staleCheckIns = CheckIn::forGym($gymId)
            ->currentlyInGym()
            ->where('checked_in_at', '<', now()->subHours($maxHours))
            ->get();

        foreach ($staleCheckIns as $checkIn) {
            // Marked left_open, so the sign-out board and reports can tell it
            // from a member walking out, and with no length: nobody knows when
            // they left, and a made-up $maxHours on every forgotten sign-out
            // would pull up the average visit the reports show. (This used to
            // write a note, but check_ins has no notes column and the model
            // silently dropped it.)
            $checkIn->update([
                'checked_out_at' => $checkIn->checked_in_at->copy()->addHours($maxHours),
                'duration_minutes' => null,
                'checkout_source' => self::CHECKOUT_SOURCE_LEFT_OPEN,
            ]);

            $this->queueCheckOutForCloud($checkIn);
        }

        return $staleCheckIns->count();
    }
}
