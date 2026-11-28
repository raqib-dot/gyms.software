<?php

namespace App\Http\Controllers\MemberPortal;

use App\Exceptions\BookingException;
use App\Http\Controllers\Controller;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Services\ClassBookingService;
use App\Services\MemberBookingsPayload;
use App\Services\MemberClassesPayload;
use App\Services\TenantContext;
use App\Support\MemberPortal\LateCancellation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberClassBookingController extends Controller
{
    /**
     * Session times are the gym's wall-clock time, and the booking window,
     * "has it started", the late-cancel cut-off and the waitlist promotion
     * inside book() all compare them with now. Judged in the server's zone
     * (UTC), a gym ahead of UTC could still book, and promote people into,
     * a class already under way. The staff actions do the same.
     */
    private function useGymTimezone(Request $request): void
    {
        TenantContext::applyGymTimezoneByGymId((int) $request->user()?->gym_id);
    }

    public function index(Request $request, MemberClassesPayload $payload): View
    {
        $member = $request->user();
        abort_unless((bool) ($member?->gym?->hasFeature('classes') ?? false), 404);

        // The page shows Book only where book() will accept it.
        $this->useGymTimezone($request);

        return view('member-portal.classes', [
            'classesPayload' => $payload->build($member),
        ]);
    }

    public function data(Request $request, MemberClassesPayload $payload): JsonResponse
    {
        $member = $request->user();
        abort_unless((bool) ($member?->gym?->hasFeature('classes') ?? false), 404);

        $this->useGymTimezone($request);

        return response()->json($payload->browseData($member));
    }

    public function book(
        Request $request,
        int $schedule,
        ClassBookingService $bookings,
        MemberClassesPayload $payload
    ): JsonResponse|RedirectResponse {
        $member = $request->user();
        abort_unless((bool) ($member?->gym?->hasFeature('classes') ?? false), 404);

        $classSchedule = ClassSchedule::query()
            ->where('gym_id', $member->gym_id)
            ->whereKey($schedule)
            ->firstOrFail();

        $this->useGymTimezone($request);

        try {
            $booking = $bookings->book($classSchedule->id, $member->id);
        } catch (BookingException $exception) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['booking' => $exception->getMessage()]);
        }

        $className = $classSchedule->gymClass?->name ?? 'this class';
        $startsAt = $classSchedule->starts_at->format('D j M, H:i');
        $message = $booking->isWaitlisted()
            ? __('member_portal.classes.waitlisted_message', ['class' => $className, 'time' => $startsAt])
            : __('member_portal.classes.booked_message', ['class' => $className, 'time' => $startsAt]);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'payload' => $payload->browseData($member),
            ]);
        }

        return back()->with('success', $message);
    }

    public function cancel(
        Request $request,
        int $booking,
        ClassBookingService $bookings,
        MemberClassesPayload $payload,
        MemberBookingsPayload $bookingsPayload
    ): JsonResponse|RedirectResponse {
        $member = $request->user();

        $classBooking = ClassBooking::query()
            ->where('gym_id', $member->gym_id)
            ->where('user_id', $member->id)
            ->whereKey($booking)
            ->firstOrFail();

        $this->useGymTimezone($request);

        // Worked out before the cancel changes the booking's status.
        $creditCutoff = LateCancellation::creditCutoff($classBooking);

        try {
            $cancelled = $bookings->cancel($classBooking->id, 'Cancelled by member from the member portal');
        } catch (BookingException $exception) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['booking' => $exception->getMessage()]);
        }

        // A late cancellation keeps using the plan's class credit. Say so,
        // or the member thinks they got it back.
        $message = $creditCutoff !== null && $cancelled->late_cancellation
            ? trans_choice('member_portal.classes.cancelled_late_message', $creditCutoff['hours'])
            : __('member_portal.classes.cancelled_message');

        if ($request->wantsJson()) {
            // The bookings page and the classes page share this endpoint but
            // re-render from differently shaped payloads.
            return response()->json([
                'message' => $message,
                'payload' => $request->input('context') === 'bookings'
                    ? $bookingsPayload->data($member)
                    : $payload->browseData($member),
            ]);
        }

        return back()->with('success', $message);
    }
}
