<?php

namespace App\Http\Controllers\Api;

use App\Models\Pass;
use App\Models\User;
use App\Services\PassService;
use App\Exceptions\PassException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PassUsageApiController extends BaseApiController
{
    public function __construct(
        protected PassService $passService
    ) {}

    /**
     * Use a pass for gym entry.
     */
    public function useForEntry(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'check_in_id' => ['nullable', 'integer', 'exists:check_ins,id'],
        ]);

        // Verify user belongs to this gym
        $member = User::where('id', $validated['user_id'])
            ->where('gym_id', $user->gym_id)
            ->first();

        if (!$member) {
            return $this->errorResponse('Member not found.', 404);
        }

        try {
            $usage = $this->passService->usePassForEntry(
                userId: $member->id,
                checkInId: $validated['check_in_id'] ?? null
            );

            return $this->successResponse($usage->load('pass'), 'Pass used successfully for gym entry.');
        } catch (PassException $e) {
            return $this->errorResponse($e->getMessage());
        }
    }

    /**
     * Use a pass for class attendance.
     */
    public function useForClass(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'class_booking_id' => ['required', 'integer', 'exists:class_bookings,id'],
        ]);

        // Verify user belongs to this gym
        $member = User::where('id', $validated['user_id'])
            ->where('gym_id', $user->gym_id)
            ->first();

        if (!$member) {
            return $this->errorResponse('Member not found.', 404);
        }

        try {
            $usage = $this->passService->usePassForClass(
                userId: $member->id,
                classBookingId: $validated['class_booking_id']
            );

            return $this->successResponse($usage->load('pass'), 'Pass used successfully for class attendance.');
        } catch (PassException $e) {
            return $this->errorResponse($e->getMessage());
        }
    }

    /**
     * Get usage history for a pass.
     */
    public function usageHistory(Request $request, Pass $pass): JsonResponse
    {
        // Ensure pass belongs to user's gym or is the user's pass
        if ($pass->gym_id !== $this->getUser($request)->gym_id && $pass->user_id !== $this->getUser($request)->id) {
            return $this->notFoundResponse('Pass');
        }

        $usages = $pass->usages()
            ->with(['checkIn', 'classBooking.classSchedule.gymClass'])
            ->orderBy('used_at', 'desc')
            ->paginate($request->input('per_page', 20));

        return $this->successResponse($usages);
    }

    /**
     * Get passes expiring soon.
     */
    public function expiringSoon(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $days = $request->input('days', 7);

        $passes = $this->passService->getExpiringPasses($user->gym_id, $days);

        return $this->successResponse($passes);
    }

    /**
     * Get passes with low remaining quantity.
     */
    public function lowQuantity(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $threshold = $request->input('threshold', 2);

        $passes = $this->passService->getLowQuantityPasses($user->gym_id, $threshold);

        return $this->successResponse($passes);
    }

    /**
     * Get pass statistics for the gym.
     */
    public function statistics(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $stats = $this->passService->getPassStats($user->gym_id);

        return $this->successResponse($stats);
    }

    /**
     * Check if member has valid pass.
     */
    public function checkValidity(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'type' => ['nullable', 'in:day,multi_day,trial,class,trainer_bundle'],
        ]);

        // Verify user belongs to this gym
        $member = User::where('id', $validated['user_id'])
            ->where('gym_id', $user->gym_id)
            ->first();

        if (!$member) {
            return $this->errorResponse('Member not found.', 404);
        }

        if (isset($validated['type'])) {
            $hasValid = $this->passService->hasValidPassOfType($member->id, $validated['type']);
        } else {
            $hasValid = $this->passService->hasValidPass($member->id);
        }

        return $this->successResponse([
            'has_valid_pass' => $hasValid,
            'user_id' => $member->id,
            'type' => $validated['type'] ?? 'any',
        ]);
    }
}