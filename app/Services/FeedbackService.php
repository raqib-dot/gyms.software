<?php

namespace App\Services;

use App\Events\FeedbackReceived;
use App\Models\Feedback;
use Illuminate\Support\Facades\Log;

class FeedbackService
{
    /**
     * Persist a feedback record coming from either the app or the kiosk.
     *
     * The signature is designed to match the named-argument calls from
     * FeedbackApiController::store() and ::submitKioskFeedback().
     */
    public function submit(
        int $gymId,
        ?int $userId,
        string $category,
        int $rating,
        ?string $comment = null,
        string $source = 'app',
        ?int $checkInId = null
    ): Feedback {
        $feedback = new Feedback();

        $feedback->gym_id = $gymId;
        $feedback->user_id = $userId;
        $feedback->category = $category;
        $feedback->rating = $rating;
        $feedback->message = $comment ?? '';
        // The legacy feedback schema requires a non-null subject column; use a
        // short, human-readable summary derived from the comment or category.
        $feedback->subject = $comment
            ? mb_substr($comment, 0, 120)
            : ucfirst($category) . ' feedback';
        $feedback->type = 'general'; // generic sentiment type
        $feedback->is_anonymous = $userId === null;
        $feedback->wants_response = false;
        $feedback->status = $feedback->status ?? 'new';

        // We don’t currently persist source/check-in linkage in the schema,
        // but the parameter is kept for future extension and parity with the
        // controllers.

        $feedback->save();

        Log::info('Feedback submitted', [
            'feedback_id' => $feedback->id,
            'gym_id' => $gymId,
            'user_id' => $userId,
            'category' => $category,
            'rating' => $rating,
            'source' => $source,
        ]);

        $fresh = $feedback->fresh() ?? $feedback;

        // The staff "Feedback Received" alert (Settings > Notifications)
        // listens for this event, and nothing fired it. A failed alert must
        // not lose the member's feedback, which is already saved.
        try {
            event(new FeedbackReceived($fresh));
        } catch (\Throwable $e) {
            Log::warning('Feedback received staff alert failed', [
                'feedback_id' => $feedback->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $fresh;
    }

    /**
     * Record a staff response to a feedback item.
     */
    public function respond(Feedback $feedback, int $responderId, string $response): Feedback
    {
        $feedback->response = $response;
        $feedback->responded_by = $responderId;
        $feedback->responded_at = now();

        if ($feedback->status === 'new') {
            $feedback->status = 'in_progress';
        }

        $feedback->save();

        Log::info('Feedback response submitted', [
            'feedback_id' => $feedback->id,
            'responder_id' => $responderId,
        ]);

        return $feedback->fresh();
    }
}
