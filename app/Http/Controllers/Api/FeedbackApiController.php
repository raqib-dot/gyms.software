<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\KioskFeedbackRequest;
use App\Models\Feedback;
use App\Models\Gym;
use App\Models\KioskLink;
use App\Models\User;
use App\Services\FeedbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class FeedbackApiController extends BaseApiController
{
    public function __construct(
        protected FeedbackService $feedbackService
    ) {}

    /**
     * List all feedback for authenticated user's gym.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $query = Feedback::where('gym_id', $user->gym_id)
            ->with(['user:id,first_name,last_name,email'])
            ->orderBy('created_at', 'desc');

        // Filter by category
        if ($request->has('category')) {
            $query->where('category', $request->input('category'));
        }

        // Filter by rating
        if ($request->has('rating')) {
            $query->where('rating', $request->input('rating'));
        }

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        // Date range
        if ($request->has('from_date')) {
            $query->whereDate('created_at', '>=', $request->input('from_date'));
        }
        if ($request->has('to_date')) {
            $query->whereDate('created_at', '<=', $request->input('to_date'));
        }

        $feedback = $query->paginate($request->input('per_page', 20));

        return $this->successResponse($feedback);
    }

    /**
     * Store new feedback from authenticated user.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['required', 'string', 'in:facilities,cleanliness,staff,equipment,classes,general'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $this->getUser($request);

        $feedback = $this->feedbackService->submit(
            gymId: $user->gym_id,
            userId: $user->id,
            category: $validated['category'],
            rating: $validated['rating'],
            comment: $validated['comment'] ?? null
        );

        return $this->successResponse($feedback, 'Feedback submitted successfully.', 201);
    }

    /**
     * Get single feedback details.
     */
    public function show(Request $request, Feedback $feedback): JsonResponse
    {
        // Ensure feedback belongs to user's gym
        if (!$this->verifyGymOwnership($request, $feedback)) {
            return $this->notFoundResponse('Feedback');
        }

        // The reply is stored on the feedback row itself; there is no
        // responses relation, and asking for one made every call a 500.
        $feedback->load(['user:id,first_name,last_name,email', 'responder:id,first_name,last_name']);

        return $this->successResponse($feedback);
    }

    /**
     * Respond to feedback (owners/trainers only).
     */
    public function respond(Request $request, Feedback $feedback): JsonResponse
    {
        // Ensure feedback belongs to user's gym
        if (!$this->verifyGymOwnership($request, $feedback)) {
            return $this->notFoundResponse('Feedback');
        }

        // Only owners and trainers can respond
        if (!$this->authorizeRole($request, ['gym_owner', 'gym_trainer', 'software_admin'])) {
            return $this->unauthorizedResponse('You are not authorized to respond to feedback.');
        }

        $validated = $request->validate([
            'response' => ['required', 'string', 'max:1000'],
        ]);

        $user = $this->getUser($request);

        $feedback = $this->feedbackService->respond(
            feedback: $feedback,
            responderId: $user->id,
            response: $validated['response']
        );

        return $this->successResponse($feedback, 'Response submitted successfully.');
    }

    /**
     * Submit feedback from kiosk (unauthenticated).
     */
    public function submitKioskFeedback(KioskFeedbackRequest $request, int $gymId): JsonResponse
    {
        // Verify gym exists
        $gym = Gym::findOrFail($gymId);
        $memberId = $this->resolveKioskFeedbackMemberId($request, $gym);

        $feedback = $this->feedbackService->submit(
            gymId: $gym->id,
            userId: $memberId,
            category: $request->input('category'),
            rating: $request->input('rating'),
            comment: $request->input('comment'),
            source: 'kiosk'
        );

        return $this->successResponse([
            'id' => $feedback->id,
            'category' => $feedback->category,
            'rating' => $feedback->rating,
        ], 'Thank you for your feedback!', 201);
    }

    /**
     * Submit feedback from kiosk (unauthenticated) using a kiosk-link token.
     */
    public function submitKioskFeedbackToken(KioskFeedbackRequest $request, string $token): JsonResponse
    {
        $link = KioskLink::resolveToken($token);
        if (!$link || $link->type !== KioskLink::TYPE_CHECK_OUT) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid kiosk link',
            ], 404);
        }

        $gym = Gym::findOrFail((int) $link->gym_id);
        $memberId = $this->resolveKioskFeedbackMemberId($request, $gym);

        $feedback = $this->feedbackService->submit(
            gymId: $gym->id,
            userId: $memberId,
            category: $request->input('category'),
            rating: $request->input('rating'),
            comment: $request->input('comment'),
            source: 'kiosk'
        );

        return $this->successResponse([
            'id' => $feedback->id,
            'category' => $feedback->category,
            'rating' => $feedback->rating,
        ], 'Thank you for your feedback!', 201);
    }

    private function resolveKioskFeedbackMemberId(KioskFeedbackRequest $request, Gym $gym): ?int
    {
        if ($request->boolean('anonymous')) {
            return null;
        }

        $memberId = (int) $request->input('member_id', 0);
        if ($memberId <= 0) {
            return null;
        }

        // The sign-out kiosk finds members across the whole gym network (a
        // member of a linked gym can sign in and out here), so their named
        // feedback must be accepted here too, not only this gym's own members.
        $gymIds = [(int) $gym->id];
        if ($gym->gymNetwork) {
            $gymIds = array_values(array_unique(array_merge(
                $gymIds,
                $gym->gymNetwork->gyms()->pluck('id')->map(fn ($id) => (int) $id)->all(),
            )));
        }

        // The tenant scope narrows users to this gym alone unless the network
        // shares its data; the gym list above is the limit that matters here.
        $belongsToGym = User::withoutGlobalScope('gym')
            ->where('id', $memberId)
            ->whereIn('gym_id', $gymIds)
            ->exists();

        if (!$belongsToGym) {
            throw ValidationException::withMessages([
                'member_id' => 'Selected member does not belong to this gym.',
            ]);
        }

        return $memberId;
    }
}
