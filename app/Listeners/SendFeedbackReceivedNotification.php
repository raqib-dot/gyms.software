<?php

namespace App\Listeners;

use App\Events\FeedbackReceived;
use App\Notifications\FeedbackReceivedNotification;
use App\Services\GymStaffNotifier;

class SendFeedbackReceivedNotification
{
    public function __construct(protected GymStaffNotifier $notifier)
    {
    }

    public function handle(FeedbackReceived $event): void
    {
        $feedback = $event->feedback;

        $this->notifier->send($feedback->gym_id, 'feedback_received', new FeedbackReceivedNotification($feedback));
    }
}
