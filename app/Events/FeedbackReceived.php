<?php

namespace App\Events;

use App\Models\Feedback;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class FeedbackReceived implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public Feedback $feedback;

    public function __construct(Feedback $feedback)
    {
        $this->feedback = $feedback;
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('gym.' . $this->feedback->gym_id . '.feedback'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'feedback.received';
    }

    public function broadcastWith(): array
    {
        return [
            'feedback_id' => $this->feedback->id,
            'type' => $this->feedback->feedback_type,
            'category' => $this->feedback->category,
            'rating' => $this->feedback->rating,
            'priority' => $this->feedback->priority,
            'is_anonymous' => $this->feedback->is_anonymous,
            'contact_requested' => $this->feedback->contact_requested,
            'created_at' => $this->feedback->created_at->toIso8601String(),
        ];
    }
}