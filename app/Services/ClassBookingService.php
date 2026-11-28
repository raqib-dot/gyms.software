<?php

namespace App\Services;

use App\Events\ClassAttendanceRecorded;
use App\Exceptions\BookingException;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\Membership;
use App\Models\OfflineHubEvent;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\Offline\OfflineOutboxRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ClassBookingService
{
    /**
     * The note on a drop-in staff booked without saying the money was taken.
     */
    public const DROP_IN_UNPAID_NOTE = 'Drop-in not paid yet.';

    /**
     * Whether this booking is a drop-in still waiting for its money.
     *
     * The marker sits alongside any other note on the booking (a kiosk note,
     * a staff note), so it is looked for, not matched whole.
     */
    public static function isUnpaidDropIn(ClassBooking $booking): bool
    {
        return !$booking->is_paid
            && str_contains((string) $booking->notes, self::DROP_IN_UNPAID_NOTE);
    }

    /**
     * Add the unpaid marker to a booking's notes, keeping what was there.
     * Promotion used to overwrite the notes with it, which threw away the
     * kiosk or staff note the booking already had.
     */
    private static function notesWithUnpaidMarker(?string $notes): string
    {
        $notes = trim((string) $notes);

        if (str_contains($notes, self::DROP_IN_UNPAID_NOTE)) {
            return $notes;
        }

        return $notes === '' ? self::DROP_IN_UNPAID_NOTE : $notes.' '.self::DROP_IN_UNPAID_NOTE;
    }

    /**
     * The notes with the unpaid marker taken out, or null when nothing is left.
     */
    private static function notesWithoutUnpaidMarker(?string $notes): ?string
    {
        $notes = trim(str_replace(self::DROP_IN_UNPAID_NOTE, '', (string) $notes));

        return $notes === '' ? null : preg_replace('/\s{2,}/', ' ', $notes);
    }

    /**
     * Tell the gym's cloud node about a booking this PC handled.
     *
     * Only does anything on the offline hub; the recorder returns null
     * everywhere else, so a cloud node runs this and nothing happens.
     *
     * The booking row goes up whole, but the counters go as deltas. They are
     * not the same kind of thing: the row is a fact about one member, while
     * booked_count is a number the front desk is also moving. Sending our copy
     * of the total would silently throw away every booking taken at the desk
     * while this PC was offline, and the class would come back oversold or
     * half empty depending on which write landed last.
     *
     * $rowsFirst are rows the booking points at that the cloud has never
     * seen, such as a drop-in sale taken here. They go ahead of the booking so
     * its transaction link resolves at the other end.
     *
     * @param  array<int, array{table: string, uuid: ?string, column: string, by: int}>  $counters
     * @param  array<int, \Illuminate\Database\Eloquent\Model>  $rowsFirst
     */
    private function queueBookingForCloud(ClassBooking $booking, string $eventType, array $counters = [], array $rowsFirst = []): void
    {
        $recorder = app(OfflineOutboxRecorder::class);

        $ops = [];
        foreach ($rowsFirst as $row) {
            $ops[] = $recorder->upsert($row);
        }

        $ops[] = $recorder->upsert($booking);

        foreach ($counters as $counter) {
            if ($counter['uuid'] === null || $counter['uuid'] === '') {
                continue;
            }

            $ops[] = $recorder->adjust(
                $counter['table'],
                $counter['uuid'],
                $counter['column'],
                $counter['by'],
            );
        }

        $recorder->record(
            $eventType,
            $ops,
            $recorder->streamForMember($booking->user?->uuid),
            now(),
        );
    }

    /**
     * Book a user onto a schedule.
     *
     * Used by:
     * - Web controller (staff booking)
     * - Authenticated API
     * - Kiosk booking endpoints
     */
    public function book(int $scheduleId, int $userId, array $options = []): ClassBooking
    {
        $terminalId = isset($options['terminal_id']) ? (string) $options['terminal_id'] : null;
        $kioskMethod = isset($options['kiosk_method']) ? (string) $options['kiosk_method'] : null;
        // Set by staff booking a member in at the desk.
        $staffId = isset($options['staff_id']) ? (int) $options['staff_id'] : null;
        // Staff say they have taken the drop-in money, and how. Nothing else
        // may write a paid sale: no screen here takes a payment itself.
        $dropInPaid = $staffId !== null && filter_var($options['drop_in_paid'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $dropInMethod = in_array($options['drop_in_payment_method'] ?? null, ['cash', 'card'], true)
            ? (string) $options['drop_in_payment_method']
            : 'cash';

        return DB::transaction(function () use ($scheduleId, $userId, $terminalId, $kioskMethod, $staffId, $dropInPaid, $dropInMethod) {
            // Lock the member before anything else is read. Two bookings by
            // one member on different sessions lock different session rows,
            // so each counted the same used class credits and a member with
            // one credit left got both classes. With the member locked the
            // second booking waits, and because this is the first read of the
            // transaction its credit count below sees the first booking.
            $user = User::query()->whereKey($userId)->where('is_active', true)->lockForUpdate()->firstOrFail();
            $schedule = ClassSchedule::query()->with(['gymClass'])->lockForUpdate()->findOrFail($scheduleId);
            $gymClass = $schedule->gymClass;

            if (!$schedule->isScheduled() || $schedule->hasStarted()) {
                throw BookingException::classNotBookable();
            }

            $this->assertBookingWindowOpen($schedule, $gymClass);

            // Prevent duplicates (we also have a UNIQUE constraint, but this gives a nicer error).
            $existingBooking = ClassBooking::query()
                ->where('class_schedule_id', $schedule->id)
                ->where('user_id', $user->id)
                ->whereNotIn('status', ['cancelled'])
                ->exists();

            if ($existingBooking) {
                throw BookingException::alreadyBooked();
            }

            // Determine which membership (if any) we can attach to this booking.
            $membership = $this->resolveMembershipForBooking($user, $schedule->gym_id);

            // GymClass-level restrictions:
            // - If the class requires membership, GymClass::canUserBook() enforces that.
            // - If the class does NOT require membership, bookings should be allowed without
            //   requiring a membership or payment.
            //
            // If the user is disallowed by class policy, allow drop-in only when enabled.
            $requiresPayment = false;

            $allowedByClassPolicy = $gymClass->canUserBook($user);
            if (!$allowedByClassPolicy) {
                if (!($gymClass->allow_drop_in ?? false) || (float) ($gymClass->drop_in_price ?? 0) <= 0) {
                    // A member booking themselves is told the real reason
                    // (no membership, payment overdue, credits used up)
                    // rather than that their plan leaves the class out.
                    throw $staffId === null
                        ? BookingException::forRefusal($this->selfBookingRefusal($user, $gymClass) ?? 'not_in_plan')
                        : BookingException::noAccess();
                }

                // A drop-in is sold only by staff at the desk, where someone
                // takes the money. A member booking themselves in the portal
                // or the browser API has no payment step, so that path handed
                // out a free place and wrote a completed cash sale into the
                // gym's books that nobody had taken.
                if ($staffId === null) {
                    // The classes kiosk has no payment step either, and wrote
                    // the same cash sale. Send the member to reception.
                    throw $kioskMethod !== null
                        ? BookingException::dropInAtReception()
                        : BookingException::forRefusal($this->selfBookingRefusal($user, $gymClass) ?? 'not_in_plan');
                }

                $requiresPayment = true;
                $membership = null;
            } else {
                // The class lets anyone book, but a member at the kiosk with
                // no class access on their membership is a drop-in the gym
                // charges for. The kiosk used to record that as a cash sale
                // with no money taken; it now sends them to reception.
                $hasMembershipAccess = $membership ? $membership->canBookClass() : false;
                if ($kioskMethod && $staffId === null && !$hasMembershipAccess && ($gymClass->allow_drop_in ?? false) && (float) ($gymClass->drop_in_price ?? 0) > 0) {
                    throw BookingException::dropInAtReception();
                }
            }

            // People already waiting come first. A place can open with
            // nobody promoted there and then: staff raise the session's
            // capacity, or the class type's own capacity goes up. The next
            // member to book took that place ahead of the queue, and the
            // promotion job then found the class full again. The session row
            // is locked, so nobody can take these places meanwhile.
            $this->promoteWhileSpaceAllows($schedule);

            $isFull = $schedule->isFull();
            $status = $isFull ? 'waitlisted' : 'confirmed';

            // Staff have taken money for a place, and there is none. Say so
            // now, before anything is written, so the money goes straight
            // back. A queued booking would hold the payment with no sale
            // recorded for it.
            if ($isFull && $requiresPayment && $dropInPaid) {
                throw BookingException::classFull();
            }

            if ($isFull && !$schedule->hasWaitlistSpace()) {
                throw ($gymClass->allows_waitlist ?? false)
                    ? BookingException::waitlistFull()
                    : BookingException::classFull();
            }

            $waitlistPosition = null;
            if ($status === 'waitlisted') {
                // Behind the last person waiting. waitlist_count + 1 is not
                // that: it drops as people are promoted while the others keep
                // their numbers, so a newcomer could land ahead of someone who
                // had waited longer. The schedule row is locked, so this read
                // cannot race another booking.
                $waitlistPosition = (int) ClassBooking::query()
                    ->where('class_schedule_id', $schedule->id)
                    ->where('status', 'waitlisted')
                    ->max('waitlist_position') + 1;
            }

            $notes = $this->formatBookingNotes($kioskMethod);
            if ($requiresPayment && !$dropInPaid) {
                $notes = self::notesWithUnpaidMarker($notes);
            }

            // The unique_booking_per_user index covers cancelled and
            // soft-deleted rows too, so rebooking must reuse the old row
            // rather than insert a fresh one.
            $booking = $this->reuseExistingBooking($schedule->id, $user->id, [
                'membership_id' => $membership?->id,
                'status' => $status,
                'waitlist_position' => $waitlistPosition,
                'booked_at' => now(),
                'confirmed_at' => $status === 'confirmed' ? now() : null,
                'checked_in_at' => null,
                'cancelled_at' => null,
                'cancellation_reason' => null,
                'cancelled_by' => null,
                'late_cancellation' => false,
                'notes' => $notes,
                // The old row's payment belongs to the old booking. Kept, a
                // drop-in paid for, cancelled and booked again unpaid still
                // read as paid, so staff were never asked to take the money.
                // A paid drop-in sets these again in chargeDropIn() below.
                'is_paid' => false,
                'amount_paid' => null,
                'payment_method' => null,
                'transaction_id' => null,
            ]) ?? ClassBooking::create([
                'uuid' => (string) Str::uuid(),
                'gym_id' => $schedule->gym_id,
                'class_schedule_id' => $schedule->id,
                'user_id' => $user->id,
                'membership_id' => $membership?->id,
                'status' => $status,
                'waitlist_position' => $waitlistPosition,
                'booked_at' => now(),
                'confirmed_at' => $status === 'confirmed' ? now() : null,
                'notes' => $notes,
            ]);

            $counters = [];
            $saleRows = [];

            if ($status === 'confirmed') {
                $schedule->incrementBookedCount();
                $counters[] = ['table' => 'class_schedules', 'uuid' => $schedule->uuid, 'column' => 'booked_count', 'by' => 1];

                if ($membership) {
                    $membership->increment('classes_booked_this_period');
                    $counters[] = ['table' => 'memberships', 'uuid' => $membership->uuid, 'column' => 'classes_booked_this_period', 'by' => 1];
                }

                // Only a payment staff confirmed becomes a sale. Unconfirmed,
                // the member is booked unpaid and the note says so; the money
                // is taken at the till like any other sale.
                if ($requiresPayment && $dropInPaid) {
                    $saleRows = $this->chargeDropIn($booking, $gymClass, $user, $terminalId, $staffId, $dropInMethod);
                }
            } else {
                // Waitlisted
                $schedule->incrementWaitlistCount();
                $counters[] = ['table' => 'class_schedules', 'uuid' => $schedule->uuid, 'column' => 'waitlist_count', 'by' => 1];
            }

            $booking = $booking->fresh();

            // A drop-in sold here travels with the booking. Nothing else sends
            // it: the sale is written directly, not through TransactionService,
            // so without this the cloud got a paid booking and no money.
            $this->queueBookingForCloud($booking, OfflineHubEvent::TYPE_CLASS_BOOKED, $counters, $saleRows);

            return $booking;
        });
    }

    /**
     * Revive the member's previous (cancelled or soft-deleted) booking row
     * for this schedule, if one exists. The duplicate check in book() has
     * already rejected any live booking by this point.
     *
     * @param array<string, mixed> $attributes
     */
    private function reuseExistingBooking(int $scheduleId, int $userId, array $attributes): ?ClassBooking
    {
        $existing = ClassBooking::withTrashed()
            ->where('class_schedule_id', $scheduleId)
            ->where('user_id', $userId)
            ->first();

        if ($existing === null) {
            return null;
        }

        if ($existing->trashed()) {
            $existing->restore();
        }

        $existing->update($attributes);

        return $existing;
    }

    /**
     * Cancel a booking.
     */
    public function cancel(int $bookingId, ?string $reason = null): ClassBooking
    {
        return DB::transaction(function () use ($bookingId, $reason) {
            // Lock the session first, in the same order book() takes its
            // locks. Without it a booking landing at the same moment could
            // take the place this cancel frees while the waitlist promotion
            // below hands the same place on, and the class went one over.
            $scheduleId = ClassBooking::query()->whereKey($bookingId)->value('class_schedule_id');
            $schedule = $scheduleId !== null
                ? ClassSchedule::query()->with('gymClass')->lockForUpdate()->find($scheduleId)
                : null;

            /** @var ClassBooking $booking */
            $booking = ClassBooking::query()->lockForUpdate()->findOrFail($bookingId);

            // The counters and the promotion must work on the locked row.
            if ($schedule !== null && (int) $schedule->id === (int) $booking->class_schedule_id) {
                $booking->setRelation('classSchedule', $schedule);
            }

            if (!$booking->canCancel()) {
                throw BookingException::cannotCancel();
            }

            // Which counter cancel() is about to move depends on what the
            // booking was a moment ago, and cancel() overwrites that. A
            // no-show still holds its place in booked_count, so cancelling
            // one frees a place just as a confirmed booking does.
            $wasHoldingPlace = $booking->isConfirmed() || $booking->isNoShow();
            $wasWaitlisted = $booking->isWaitlisted();
            $schedule = $booking->classSchedule;

            $booking->cancel(null, $reason);

            $counters = [];

            if ($wasHoldingPlace) {
                $counters[] = ['table' => 'class_schedules', 'uuid' => $schedule->uuid, 'column' => 'booked_count', 'by' => -1];
            } elseif ($wasWaitlisted) {
                $counters[] = ['table' => 'class_schedules', 'uuid' => $schedule->uuid, 'column' => 'waitlist_count', 'by' => -1];
            }

            $booking = $booking->fresh();

            $this->queueBookingForCloud($booking, OfflineHubEvent::TYPE_CLASS_CANCELLED, $counters);

            // If a confirmed booking was cancelled, a waitlisted booking may be promotable.
            // That promotion queues an event of its own: it is a different
            // member's booking changing, and it belongs in their stream.
            $this->promoteFromWaitlist($schedule);

            return $booking;
        });
    }

    /**
     * Mark a booking as attended.
     */
    public function markAttended(int $bookingId, ?int $staffId = null): ClassBooking
    {
        $booking = DB::transaction(function () use ($bookingId) {
            // Lock the session first, then the booking: the order book() and
            // cancel() take them in. Locking the booking first meant a member
            // cancelling while staff ticked them attended could each hold the
            // row the other was waiting for, and MySQL threw one of the two
            // out with a server error.
            $scheduleId = ClassBooking::query()->whereKey($bookingId)->value('class_schedule_id');
            $lockedSchedule = $scheduleId !== null
                ? ClassSchedule::query()->lockForUpdate()->find($scheduleId)
                : null;

            /** @var ClassBooking $booking */
            $booking = ClassBooking::query()->lockForUpdate()->findOrFail($bookingId);

            // checkIn() moves attended_count through this copy of the session.
            if ($lockedSchedule !== null && (int) $lockedSchedule->id === (int) $booking->class_schedule_id) {
                $booking->setRelation('classSchedule', $lockedSchedule);
            }

            if (!$booking->isConfirmed()) {
                throw BookingException::notConfirmed();
            }

            $schedule = $booking->classSchedule;

            if (!$booking->attendanceCanBeMarked($schedule)) {
                // The same lead attendanceCanBeMarked() allows: a session that
                // opens check-in earlier than 30 minutes opens attendance then too.
                throw BookingException::tooEarlyToMarkAttendance(max(
                    ClassBooking::STAFF_ATTENDANCE_LEAD_MINUTES,
                    (int) ($schedule?->checkin_opens_minutes ?? 0),
                ));
            }

            // $staffId only decides who gets the coach alert below. It used to
            // be written to checked_in_by, a column class_bookings does not
            // have, so the write was always thrown away.
            $booking->checkIn();

            $booking = $booking->fresh();

            $this->queueBookingForCloud($booking, OfflineHubEvent::TYPE_CLASS_BOOKED, [
                ['table' => 'class_schedules', 'uuid' => $schedule->uuid, 'column' => 'attended_count', 'by' => 1],
            ]);

            return $booking;
        });

        $this->announceAttendance($booking, 'attended', $staffId);

        return $booking;
    }

    /**
     * Mark a booking as no-show.
     */
    public function markNoShow(int $bookingId, ?int $staffId = null): ClassBooking
    {
        $booking = DB::transaction(function () use ($bookingId) {
            /** @var ClassBooking $booking */
            $booking = ClassBooking::query()->lockForUpdate()->findOrFail($bookingId);

            if (!$booking->isConfirmed()) {
                throw BookingException::notConfirmed();
            }

            if (!$booking->noShowCanBeMarked()) {
                throw BookingException::tooEarlyToMarkNoShow();
            }

            $booking->markNoShow();

            $booking = $booking->fresh();

            $this->queueBookingForCloud($booking, OfflineHubEvent::TYPE_CLASS_BOOKED);

            return $booking;
        });

        $this->announceAttendance($booking, 'no_show', $staffId);

        return $booking;
    }

    /**
     * Tell the session's coach that a member came or did not.
     *
     * The coach alert listened for this event, but nothing ever fired it, so
     * coaches never heard who attended or missed their class. Fired once the
     * attendance is saved, and a failed alert never undoes or blocks it.
     */
    private function announceAttendance(ClassBooking $booking, string $status, ?int $staffId): void
    {
        try {
            event(new ClassAttendanceRecorded($booking, $status, $staffId));
        } catch (\Throwable $e) {
            Log::warning('Class attendance alert to the coach failed', [
                'booking_id' => $booking->id,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Staff took the money for an unpaid drop-in at the desk: record the
     * sale against the booking.
     *
     * A drop-in booked without payment, or moved off the waitlist, only ever
     * showed "not paid yet". Nothing let staff say the money was then taken,
     * so it went through the till with no link to the class, or was not
     * written down at all.
     */
    public function recordDropInPayment(int $bookingId, int $staffId, string $method = 'cash'): ClassBooking
    {
        $method = in_array($method, ['cash', 'card'], true) ? $method : 'cash';

        return DB::transaction(function () use ($bookingId, $staffId, $method) {
            /** @var ClassBooking $booking */
            $booking = ClassBooking::query()
                ->with(['classSchedule.gymClass', 'user'])
                ->lockForUpdate()
                ->findOrFail($bookingId);

            // Read under the lock, so two staff pressing it at once, or a
            // double click, cannot write the sale twice.
            if (!self::isUnpaidDropIn($booking) || $booking->transaction_id !== null) {
                throw BookingException::dropInNotOwed();
            }

            // Only a booking holding a place is paid for. A waitlisted one may
            // never get in, and book() refuses money for a full class for the
            // same reason.
            if (!in_array($booking->status, ['confirmed', 'attended', 'no_show'], true)) {
                throw BookingException::dropInNotOwed();
            }

            $gymClass = $booking->classSchedule?->gymClass;
            $user = $booking->user;
            if (!$gymClass || !$user) {
                throw BookingException::dropInNotOwed();
            }

            // The sale is recorded at the class's drop-in price now. With no
            // price set there is nothing to record.
            if ((float) ($gymClass->drop_in_price ?? 0) <= 0) {
                throw BookingException::dropInHasNoPrice();
            }

            $saleRows = $this->chargeDropIn($booking, $gymClass, $user, null, $staffId, $method);

            $booking->update(['notes' => self::notesWithoutUnpaidMarker($booking->notes)]);

            $booking = $booking->fresh();

            // The sale goes up with the booking, as a desk drop-in sold in
            // book() does, so the cloud does not get a paid booking and no money.
            $this->queueBookingForCloud($booking, OfflineHubEvent::TYPE_CLASS_BOOKED, [], $saleRows);

            return $booking;
        });
    }

    /**
     * Promote the next waitlisted booking into a confirmed spot (if any).
     */
    public function promoteFromWaitlist(ClassSchedule $schedule): ?ClassBooking
    {
        // Only promote if there is a real spot (booked_count is authoritative here).
        if ($schedule->isFull()) {
            return null;
        }

        $schedule->loadMissing('gymClass');

        $waiting = ClassBooking::query()
            ->with('user')
            ->where('class_schedule_id', $schedule->id)
            ->where('status', 'waitlisted')
            ->orderBy('waitlist_position')
            ->orderBy('created_at')
            ->lockForUpdate()
            ->get();

        // The first person in the queue who could still book this class now.
        // Joining a waitlist uses no class credit, so a member can queue for
        // more classes than their plan allows, and a membership can lapse
        // while they wait. Anyone who fails the check keeps their place and
        // is looked at again next time a place frees up.
        /** @var ClassBooking|null $next */
        $next = $waiting->first(fn (ClassBooking $booking) => $this->canStillTakePlace($booking, $schedule));

        if (!$next) {
            return null;
        }

        // The credit belongs on the membership the member holds now. The
        // check above looked at that one, but the booking still points at
        // the membership they queued on. After a renewal onto a new row, or a
        // plan change, the place was charged to the old membership and the
        // new one never counted it, so the waitlist let a member go past
        // their plan's limit.
        //
        // This applies to anyone the class rules let in now, not only people
        // who queued on a membership. A drop-in who queued with no membership
        // and has bought one since was confirmed with membership_id still
        // empty: no credit used, no unpaid note and no money, so the class
        // was free. book() attaches the membership the same way.
        $membership = null;
        $allowedByClassPolicy = $schedule->gymClass->canUserBook($next->user);
        if ($allowedByClassPolicy) {
            $membership = $this->resolveMembershipForBooking($next->user, (int) $schedule->gym_id);
            $next->membership_id = $membership?->id;

            // Queued at the desk as an unpaid drop-in, and now let in on
            // their plan: the place uses a credit, so there is no drop-in
            // money to collect any more. Only when a membership was actually
            // attached. canUserBook() does not look at which gym the
            // membership belongs to, so a member of another gym with no
            // linked access passes it with nothing here to charge; they keep
            // the marker and staff still see the money is owed.
            if (!$next->is_paid && $membership !== null) {
                $next->notes = self::notesWithoutUnpaidMarker($next->notes);
            }
        }

        // A drop-in let through only because the class sells them has not
        // paid: nothing on the waitlist takes money. Mark the place unpaid,
        // as a desk drop-in booked without payment is, so the session page
        // shows staff there is money to collect. Before, the promoted member
        // looked like any paid booking.
        if (!$next->is_paid && !$allowedByClassPolicy) {
            $next->notes = self::notesWithUnpaidMarker($next->notes);
        }

        // confirm() moves booked_count through the booking's own copy of the
        // schedule. Hand it this one, so a caller promoting in a loop sees the
        // class fill up and stops at capacity. It also saves membership_id.
        $next->setRelation('classSchedule', $schedule);
        $next->confirm();
        $schedule->decrementWaitlistCount();

        // confirm() moves booked_count up; the line below moves waitlist_count
        // down. Both have to travel, or the cloud's copy of the class drifts
        // one place further out with every promotion.
        $counters = [
            ['table' => 'class_schedules', 'uuid' => $schedule->uuid, 'column' => 'booked_count', 'by' => 1],
            ['table' => 'class_schedules', 'uuid' => $schedule->uuid, 'column' => 'waitlist_count', 'by' => -1],
        ];

        // Kept moving as book() does, so the offline copy agrees.
        if ($membership !== null) {
            $membership->increment('classes_booked_this_period');
            $counters[] = ['table' => 'memberships', 'uuid' => $membership->uuid, 'column' => 'classes_booked_this_period', 'by' => 1];
        }

        // Close the gap, so the numbers members see stay 1, 2, 3 in order.
        $this->renumberWaitlist($schedule);

        $next = $next->fresh();

        $this->queueBookingForCloud($next, OfflineHubEvent::TYPE_CLASS_BOOKED, $counters);

        return $next;
    }

    /**
     * Give every free place to the people waiting, in queue order, until the
     * class is full or nobody waiting can take one. The caller must hold the
     * lock on the session row. Returns the promoted bookings.
     *
     * @return array<int, ClassBooking>
     */
    public function promoteWhileSpaceAllows(ClassSchedule $schedule): array
    {
        if ($schedule->isFull() || !$schedule->isScheduled() || $schedule->hasStarted()) {
            return [];
        }

        $promoted = [];

        // Bounded by the waitlist: each pass confirms one booking, and
        // promoteFromWaitlist() returns null once nobody can take a place.
        while ($booking = $this->promoteFromWaitlist($schedule)) {
            $promoted[] = $booking;
        }

        return $promoted;
    }

    /**
     * Why a member booking themselves (member portal, browser API, kiosk)
     * cannot book this class under its rules, or null when they can.
     *
     * One of: no_membership, payment_due, no_credits, not_in_plan. The same
     * checks as GymClass::canUserBook(), so the member portal can show the
     * reason instead of a Book button the booking would then refuse.
     */
    public function selfBookingRefusal(User $user, GymClass $gymClass): ?string
    {
        if ($gymClass->canUserBook($user)) {
            return null;
        }

        if (!$gymClass->requires_membership || !$gymClass->is_active) {
            return 'not_in_plan';
        }

        $membership = $user->getCurrentMembership();
        if (!$membership) {
            return 'no_membership';
        }

        if ($membership->isOverdue() || $membership->isPastDue()) {
            return 'payment_due';
        }

        $plan = $membership->membershipPlan;
        $limit = $plan?->class_bookings_per_period;
        $planAllowsClass = $gymClass->allowed_membership_plans === null
            || in_array($membership->membership_plan_id, $gymClass->allowed_membership_plans);

        if ($plan && $plan->has_class_access && $planAllowsClass && $limit !== null
            && $membership->classesBookedThisPeriod() >= $limit) {
            return 'no_credits';
        }

        return 'not_in_plan';
    }

    /**
     * Whether a waitlisted booking can be given a place right now.
     */
    protected function canStillTakePlace(ClassBooking $booking, ClassSchedule $schedule): bool
    {
        $user = $booking->user;
        if (!$user || !$user->is_active) {
            return false;
        }

        $gymClass = $schedule->gymClass;
        if ($gymClass->canUserBook($user)) {
            return true;
        }

        // Queued as a drop-in (no membership attached) at a class that still
        // sells them. The place is paid for at the desk, as it always was.
        return $booking->membership_id === null
            && ($gymClass->allow_drop_in ?? false)
            && (float) ($gymClass->drop_in_price ?? 0) > 0;
    }

    /**
     * Number the people still waiting 1, 2, 3 in their current order.
     */
    protected function renumberWaitlist(ClassSchedule $schedule): void
    {
        $position = 1;

        ClassBooking::query()
            ->where('class_schedule_id', $schedule->id)
            ->where('status', 'waitlisted')
            ->orderBy('waitlist_position')
            ->orderBy('created_at')
            ->get()
            ->each(function (ClassBooking $booking) use (&$position) {
                if ((int) $booking->waitlist_position !== $position) {
                    $booking->update(['waitlist_position' => $position]);
                }
                $position++;
            });
    }

    protected function assertBookingWindowOpen(ClassSchedule $schedule, GymClass $gymClass): void
    {
        // Default to always open if the class type didn’t configure a window.
        $opensHours = (int) ($gymClass->booking_opens_hours ?? 0);
        $closesHours = (int) ($gymClass->booking_closes_hours ?? 0);

        // booking_opens_hours is "how many hours before start booking opens".
        $opensAt = $schedule->starts_at->copy()->subHours($opensHours);

        // The session-level close (Schedule a Class form) overrides the class type.
        $closesAt = $schedule->booking_closes_minutes !== null
            ? $schedule->starts_at->copy()->subMinutes((int) $schedule->booking_closes_minutes)
            : $schedule->starts_at->copy()->subHours($closesHours);

        if (now()->lt($opensAt)) {
            throw BookingException::bookingNotOpenYet($opensAt);
        }

        if (now()->gt($closesAt)) {
            throw BookingException::bookingClosed();
        }
    }

    protected function resolveMembershipForBooking(User $user, int $targetGymId): ?Membership
    {
        $membership = $user->getCurrentMembership();
        if (!$membership) {
            return null;
        }

        // Same-gym booking
        if ((int) $membership->gym_id === (int) $targetGymId) {
            return $membership;
        }

        // Cross-gym booking: mirror the linked-gym policy used by kiosk check-in.
        $plan = $membership->membershipPlan;
        if (!$plan || !($plan->allows_linked_gym_access ?? false)) {
            return null;
        }

        $homeGym = Gym::find($membership->gym_id);
        $linkedIds = $homeGym?->gymNetwork?->gyms()->pluck('id')->all() ?? [(int) $membership->gym_id];
        $linkedIds = array_values(array_unique(array_map('intval', $linkedIds)));

        if (!in_array((int) $targetGymId, $linkedIds, true)) {
            return null;
        }

        $subset = $plan->linked_gym_access_gym_ids ?? null;
        if (is_array($subset) && count($subset) > 0) {
            $subset = array_values(array_unique(array_map('intval', $subset)));
            if (!in_array((int) $targetGymId, $subset, true)) {
                return null;
            }
        }

        return $membership;
    }

    /**
     * Record a drop-in staff took the money for at the desk, and return the
     * rows it wrote so the offline hub can send them up with the booking.
     *
     * Only called once staff have said the money was taken (drop_in_paid).
     * The kiosk used to call this too, with no payment step, and every one of
     * those rows was a cash sale the gym never received.
     *
     * @return array<int, \Illuminate\Database\Eloquent\Model>
     */
    protected function chargeDropIn(ClassBooking $booking, GymClass $gymClass, User $user, ?string $terminalId, ?int $staffId = null, string $method = 'cash'): array
    {
        $amount = (float) ($gymClass->drop_in_price ?? 0);
        if ($amount <= 0) {
            return [];
        }

        // The gym's own trading currency. This was 'GBP' for every gym, which
        // filed a euro gym's drop-ins under pounds in the platform reports.
        $currency = strtoupper(trim((string) (Gym::query()
            ->withoutGlobalScopes()
            ->whereKey($booking->gym_id)
            ->value('currency') ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $currency = 'GBP';
        }

        // Create a basic Transaction + TransactionItem.
        $transaction = Transaction::create([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $booking->gym_id,
            'user_id' => $user->id,
            'staff_id' => $staffId,
            'membership_id' => $booking->membership_id,
            'type' => 'sale',
            'source' => 'class_booking',
            'subtotal' => $amount,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'total_amount' => $amount,
            'currency' => $currency,
            'payment_status' => 'paid',
            'amount_paid' => $amount,
            'amount_due' => 0,
            'change_given' => 0,
            'status' => 'completed',
            'completed_at' => now(),
            'terminal_id' => $terminalId,
            'notes' => 'Drop-in class payment (desk)',
        ]);

        $item = TransactionItem::create([
            'uuid' => (string) Str::uuid(),
            'transaction_id' => $transaction->id,
            'product_id' => null,
            'name' => $gymClass->name . ' - Drop-in',
            'sku' => null,
            'description' => null,
            'item_type' => 'class',
            'quantity' => 1,
            'unit_price' => $amount,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'line_total' => $amount,
            'membership_plan_id' => null,
            'class_booking_id' => $booking->id,
        ]);

        // The payment staff took at the desk, in the way they said.
        // This uses the newer provider_* columns which are added on newer DBs.
        $payment = Payment::create([
            'gym_id' => $booking->gym_id,
            'transaction_id' => $transaction->id,
            'membership_id' => $booking->membership_id,
            'user_id' => $user->id,
            'payment_method' => $method,
            'payment_provider' => 'manual',
            'amount' => $amount,
            'currency' => $currency,
            'status' => 'succeeded',
            'processed_at' => now(),
            'metadata' => [
                'source' => 'desk',
                'staff_id' => $staffId,
                'terminal_id' => $terminalId,
                'class_booking_id' => $booking->id,
            ],
        ]);

        $booking->update([
            'is_paid' => true,
            'amount_paid' => $amount,
            'payment_method' => $method,
            'transaction_id' => $transaction->id,
        ]);

        return [$transaction, $item, $payment];
    }

    protected function formatBookingNotes(?string $kioskMethod): ?string
    {
        if (!$kioskMethod) {
            return null;
        }

        return 'Booked via kiosk (' . $kioskMethod . ').';
    }
}
