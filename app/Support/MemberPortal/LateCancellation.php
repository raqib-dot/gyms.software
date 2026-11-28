<?php

namespace App\Support\MemberPortal;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Membership;
use Illuminate\Support\Carbon;

/**
 * When a member's cancellation stops giving the class credit back.
 *
 * ClassBooking::cancel() marks a booking that holds a place as a late
 * cancellation when the class starts sooner than the class's
 * cancellation_hours, and Membership::classCreditBookings() keeps counting
 * that booking against the plan. The portal cancelled with one tap and said
 * only "Booking cancelled.", so members lost the credit without being told.
 * Only a plan with a class limit loses anything, so only those bookings get
 * a warning.
 */
final class LateCancellation
{
    /**
     * The moment from which cancelling uses up the credit, and the hours in
     * the class's window, or null when cancelling never costs a credit.
     *
     * @return array{from: Carbon, hours: int}|null
     */
    public static function creditCutoff(ClassBooking $booking, ?ClassSchedule $schedule = null): ?array
    {
        if (! in_array($booking->status, ['confirmed', 'no_show'], true) || $booking->membership_id === null) {
            return null;
        }

        $schedule ??= $booking->classSchedule;
        $hours = (int) ($schedule?->gymClass?->cancellation_hours ?? 0);
        if ($schedule?->starts_at === null || $hours <= 0) {
            return null;
        }

        $membership = $booking->relationLoaded('membership')
            ? $booking->membership
            // A linked gym's booking uses a membership held at another gym.
            : Membership::query()->withoutGlobalScope('gym')->with('membershipPlan')->find($booking->membership_id);

        if ($membership?->membershipPlan?->class_bookings_per_period === null) {
            return null;
        }

        return [
            'from' => $schedule->starts_at->copy()->subHours($hours),
            'hours' => $hours,
        ];
    }

    /**
     * Fields for a booking row on the classes and bookings pages. The page
     * compares late_cancel_from with the clock when Cancel is pressed, so a
     * page left open past the cut-off still warns.
     *
     * @return array{late_cancel_from: string|null, late_cancel_warning: string|null}
     */
    public static function rowFields(ClassBooking $booking, ?ClassSchedule $schedule = null): array
    {
        $cutoff = self::creditCutoff($booking, $schedule);

        return [
            'late_cancel_from' => $cutoff !== null ? $cutoff['from']->toIso8601String() : null,
            'late_cancel_warning' => $cutoff !== null
                ? trans_choice('member_portal.classes.late_cancel_confirm', $cutoff['hours'])
                : null,
        ];
    }
}
