<?php

namespace App\Http\Controllers\Api;

use App\Models\GymClass;
use App\Models\ClassSchedule;
use App\Models\ClassBooking;
use App\Services\ClassBookingService;
use App\Services\TenantContext;
use App\Exceptions\BookingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Carbon\Carbon;

class ClassApiController extends BaseApiController
{
    public function __construct(
        protected ClassBookingService $bookingService
    ) {}

    /**
     * List all classes for authenticated user's gym.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $classes = GymClass::where('gym_id', $user->gym_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return $this->successResponse($classes);
    }

    /**
     * Get class schedules with availability.
     */
    public function schedules(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'class_id' => ['nullable', 'integer', 'exists:gym_classes,id'],
            'trainer_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $fromDate = isset($validated['from_date'])
            ? Carbon::parse($validated['from_date'])
            : Carbon::today();

        $toDate = isset($validated['to_date'])
            ? Carbon::parse($validated['to_date'])
            : $fromDate->copy()->addDays(7);

        $query = ClassSchedule::whereHas('gymClass', function ($q) use ($user) {
                $q->where('gym_id', $user->gym_id);
            })
            ->with(['gymClass', 'trainer:id,first_name,last_name'])
            ->withCount(['bookings as booked_count' => function ($q) {
                $q->whereIn('status', ['confirmed', 'attended']);
            }])
            ->whereBetween('starts_at', [$fromDate->startOfDay(), $toDate->endOfDay()])
            ->where('status', 'scheduled')
            ->orderBy('starts_at');

        // Filter by class
        if (isset($validated['class_id'])) {
            $query->where('gym_class_id', $validated['class_id']);
        }

        // Filter by trainer
        if (isset($validated['trainer_id'])) {
            $query->where('trainer_id', $validated['trainer_id']);
        }

        $schedules = $query->get()->map(function ($schedule) {
            $schedule->available_spots = $schedule->getEffectiveCapacity() - $schedule->booked_count;
            $schedule->is_full = $schedule->available_spots <= 0;
            return $schedule;
        });

        return $this->successResponse($schedules);
    }

    /**
     * Book a class.
     */
    public function book(Request $request, ClassSchedule $schedule): JsonResponse
    {
        $user = $this->getUser($request);

        // Verify schedule belongs to user's gym
        if (!$this->verifyGymOwnership($request, $schedule->gymClass)) {
            return $this->notFoundResponse('Class');
        }

        // Session times are the gym's wall-clock time. In UTC, a gym ahead
        // of UTC could still book, and promote people into, a class already
        // under way.
        TenantContext::applyGymTimezoneByGymId((int) $user->gym_id);

        try {
            $booking = $this->bookingService->book(
                scheduleId: $schedule->id,
                userId: $user->id
            );

            $message = $booking->status === 'waitlisted'
                ? 'You have been added to the waitlist.'
                : 'Class booked successfully.';

            return $this->successResponse(
                $booking->load(['classSchedule.gymClass']),
                $message,
                201
            );
        } catch (BookingException $e) {
            return $this->errorResponse($e->getMessage());
        }
    }

    /**
     * Cancel a booking.
     */
    public function cancelBooking(Request $request, ClassBooking $booking): JsonResponse
    {
        $user = $this->getUser($request);

        // Verify booking belongs to user
        if ($booking->user_id !== $user->id) {
            return $this->notFoundResponse('Booking');
        }

        // The late-cancel cut-off is judged against the session's wall-clock
        // start, so it needs the gym's zone too.
        TenantContext::applyGymTimezoneByGymId((int) $user->gym_id);

        try {
            $this->bookingService->cancel($booking->id, 'Cancelled by member');

            return $this->successResponse(null, 'Booking cancelled successfully.');
        } catch (BookingException $e) {
            return $this->errorResponse($e->getMessage());
        }
    }

    /**
     * Get user's upcoming bookings.
     */
    public function myBookings(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $bookings = ClassBooking::where('user_id', $user->id)
            ->with(['classSchedule.gymClass', 'classSchedule.trainer:id,first_name,last_name'])
            ->whereHas('classSchedule', function ($q) {
                $q->where('starts_at', '>=', now());
            })
            ->whereIn('status', ['confirmed', 'waitlisted'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Group by status
        $grouped = [
            'confirmed' => $bookings->where('status', 'confirmed')->values(),
            'waitlisted' => $bookings->where('status', 'waitlisted')->values(),
        ];

        return $this->successResponse($grouped);
    }
}