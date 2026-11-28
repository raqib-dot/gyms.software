<?php

namespace App\Http\Controllers\Api;

use App\Models\Pass;
use App\Models\User;
use App\Services\PassService;
use App\Exceptions\PassException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Carbon\Carbon;

class PassApiController extends BaseApiController
{
    public function __construct(
        protected PassService $passService
    ) {}

    /**
     * List all passes for authenticated user's gym.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $query = Pass::where('gym_id', $user->gym_id)
            ->with(['user:id,first_name,last_name,email']);

        // Filter by user
        if ($request->has('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }

        // Filter by type
        if ($request->has('type')) {
            $query->ofType($request->input('type'));
        }

        // Filter by status
        if ($request->has('status')) {
            $status = $request->input('status');
            if ($status === 'active') {
                $query->active();
            } elseif ($status === 'expired') {
                $query->expired();
            } elseif ($status === 'inactive') {
                $query->where('is_active', false);
            }
        }

        // Search by user
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $passes = $query->orderBy('created_at', 'desc')
            ->paginate($request->input('per_page', 20));

        return $this->successResponse($passes);
    }

    /**
     * Get passes for a specific member.
     */
    public function memberPasses(Request $request, User $member): JsonResponse
    {
        $user = $request->user();

        // Ensure member belongs to user's gym or is the member themselves
        if ($member->gym_id !== $user->gym_id && $user->id !== $member->id) {
            return response()->json([
                'success' => false,
                'message' => 'Member not found.',
            ], 404);
        }

        $passes = Pass::where('user_id', $member->id)
            ->with(['usages' => fn($q) => $q->latest()->limit(5)])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $passes,
        ]);
    }

    /**
     * Store a new pass.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        // Only owners and trainers can create passes
        if (!in_array($user->role, ['gym_owner', 'gym_trainer', 'software_admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'type' => ['required', 'in:day,multi_day,trial,class,trainer_bundle'],
            'label' => ['nullable', 'string', 'max:100'],
            'total_quantity' => ['required', 'integer', 'min:1'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'expires_at' => ['nullable', 'date', 'after:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        // Verify user belongs to this gym
        $member = User::where('id', $validated['user_id'])
            ->where('gym_id', $user->gym_id)
            ->firstOrFail();

        try {
            $pass = $this->passService->createPass(
                gymId: $user->gym_id,
                userId: $member->id,
                type: $validated['type'],
                quantity: $validated['total_quantity'],
                price: $validated['price'] ?? null,
                label: $validated['label'] ?? null,
                expiresAt: isset($validated['expires_at']) ? Carbon::parse($validated['expires_at']) : null
            );

            if (isset($validated['notes'])) {
                $pass->update(['notes' => $validated['notes']]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Pass created successfully.',
                'data' => $pass->fresh(['user']),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create pass: ' . $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Show pass details.
     */
    public function show(Request $request, Pass $pass): JsonResponse
    {
        $user = $request->user();

        // Ensure pass belongs to user's gym or is the user's pass
        if ($pass->gym_id !== $user->gym_id && $pass->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Pass not found.',
            ], 404);
        }

        $pass->load([
            'user:id,first_name,last_name,email',
            'usages' => fn($q) => $q->with(['checkIn', 'classBooking'])->latest()->limit(20),
        ]);

        return response()->json([
            'success' => true,
            'data' => $pass,
        ]);
    }

    /**
     * Update pass details.
     */
    public function update(Request $request, Pass $pass): JsonResponse
    {
        $user = $request->user();

        // Ensure pass belongs to user's gym
        if ($pass->gym_id !== $user->gym_id) {
            return response()->json([
                'success' => false,
                'message' => 'Pass not found.',
            ], 404);
        }

        // Only owners and trainers can update passes
        if (!in_array($user->role, ['gym_owner', 'gym_trainer', 'software_admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:100'],
            'expires_at' => ['nullable', 'date'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (isset($validated['expires_at'])) {
            $validated['expires_at'] = Carbon::parse($validated['expires_at']);
        }

        $pass->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Pass updated successfully.',
            'data' => $pass->fresh(['user']),
        ]);
    }

    /**
     * Cancel/deactivate a pass.
     */
    public function cancel(Request $request, Pass $pass): JsonResponse
    {
        $user = $request->user();

        // Ensure pass belongs to user's gym
        if ($pass->gym_id !== $user->gym_id) {
            return response()->json([
                'success' => false,
                'message' => 'Pass not found.',
            ], 404);
        }

        // Only owners and trainers can cancel passes
        if (!in_array($user->role, ['gym_owner', 'gym_trainer', 'software_admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->passService->cancelPass($pass, $validated['reason'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Pass cancelled successfully.',
            'data' => $pass->fresh(['user']),
        ]);
    }

}