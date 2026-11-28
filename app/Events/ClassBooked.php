<?php

namespace App\Events;

use App\Models\ClassBooking;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ClassBooked implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public ClassBooking $booking;

    public function __construct(ClassBooking $booking)
    {
        $this->booking = $booking;
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('gym.' . $this->booking->gym_id . '.classes'),
            new PrivateChannel('user.' . $this->booking->user_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'class.booked';
    }

    public function broadcastWith(): array
    {
        $schedule = $this->booking->classSchedule;
        
        return [
            'booking_id' => $this->booking->id,
            'user_id' => $this->booking->user_id,
            'user_name' => $this->booking->user?->name,
            'class_name' => $schedule->gymClass?->name,
            'schedule_id' => $schedule->id,
            'start_time' => $schedule->start_time->toIso8601String(),
            'status' => $this->booking->status,
            'is_waitlist' => $this->booking->status === 'waitlist',
            'waitlist_position' => $this->booking->waitlist_position,
            'spots_remaining' => $schedule->available_spots,
        ];
    }
}