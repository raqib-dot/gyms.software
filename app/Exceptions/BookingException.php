<?php

namespace App\Exceptions;

use Exception;
use Carbon\Carbon;

class BookingException extends Exception
{
    public static function classNotBookable(): self
    {
        return new self('This class is not available for booking', 400);
    }

    public static function alreadyBooked(): self
    {
        return new self('You have already booked this class', 400);
    }

    public static function bookingNotOpenYet(Carbon $opensAt): self
    {
        return new self('Booking opens on ' . $opensAt->format('d M Y \a\t H:i'), 400);
    }

    public static function bookingClosed(): self
    {
        return new self('Booking for this class has closed', 400);
    }

    public static function noAccess(): self
    {
        return new self('Your membership does not include access to this class', 403);
    }

    public static function noActiveMembership(): self
    {
        return new self('You need an active membership to book this class.', 403);
    }

    public static function membershipPaymentDue(): self
    {
        return new self('Your membership payment is overdue. You can book classes again once it is paid.', 403);
    }

    public static function noClassCreditsLeft(): self
    {
        return new self('You have used all your class credits for this period.', 403);
    }

    /**
     * The refusal for a reason code from ClassBookingService::selfBookingRefusal().
     */
    public static function forRefusal(string $reason): self
    {
        return match ($reason) {
            'no_membership' => self::noActiveMembership(),
            'payment_due' => self::membershipPaymentDue(),
            'no_credits' => self::noClassCreditsLeft(),
            default => self::noAccess(),
        };
    }

    /**
     * $leadMinutes is how early this session lets staff mark attendance: 30
     * minutes, or the session's check-in window when that opens earlier.
     * The message said 30 for every session, which was wrong for those.
     */
    public static function tooEarlyToMarkAttendance(int $leadMinutes = 30): self
    {
        $leadMinutes = max(1, $leadMinutes);

        return new self('Attendance can be marked from '.$leadMinutes.' minutes before the class starts.', 400);
    }

    public static function dropInNotOwed(): self
    {
        return new self('There is no unpaid drop-in on this booking.', 400);
    }

    public static function dropInHasNoPrice(): self
    {
        return new self('This class has no drop-in price, so there is no payment to record.', 400);
    }

    public static function tooEarlyToMarkNoShow(): self
    {
        return new self('A no-show can be marked once the class has started.', 400);
    }

    public static function dropInAtReception(): self
    {
        return new self('This class needs a drop-in payment. Please book it at reception.', 403);
    }

    public static function cannotCancel(): self
    {
        return new self('This booking cannot be cancelled', 400);
    }

    public static function notConfirmed(): self
    {
        return new self('Booking is not confirmed', 400);
    }

    public static function alreadyAttended(): self
    {
        return new self('Already marked as attended', 400);
    }

    public static function classFull(): self
    {
        return new self('This class is full', 400);
    }

    public static function waitlistFull(): self
    {
        return new self('The waitlist for this class is full', 400);
    }
}