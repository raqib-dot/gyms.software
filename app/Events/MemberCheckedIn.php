<?php

namespace App\Events;

use App\Models\CheckIn;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MemberCheckedIn implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public CheckIn $checkIn;

    public function __construct(CheckIn $checkIn)
    {
        $this->checkIn = $checkIn;
    }

    public function broadcastOn(): array
    {
        $channelName = 'gym.' . $this->checkIn->gym_id . '.check-ins';

        // Laravel's PrivateChannel prefixes the underlying transport channel name with "private-".
        // Our test suite (and some legacy expectations) assert the un-prefixed name.
        $channel = new PrivateChannel($channelName);
        $channel->name = $channelName;

        return [
            $channel,
        ];
    }

    public function broadcastAs(): string
    {
        return 'member.checked-in';
    }

    public function broadcastWith(): array
    {
        $user = $this->checkIn->user;
        $userName = 'Guest';
        if ($user) {
            $first = trim((string) ($user->first_name ?? ''));
            $last = trim((string) ($user->last_name ?? ''));
            $userName = trim("{$first} {$last}") ?: ($user->name ?? 'Guest');
        }

        return [
            'check_in_id' => $this->checkIn->id,
            'user_id' => $this->checkIn->user_id,
            'user_name' => $userName,
            'user_photo' => $user?->photo_url,
            'method' => $this->checkIn->check_in_method,
            'checked_in_at' => $this->checkIn->checked_in_at->toIso8601String(),
            'is_guest' => $this->checkIn->is_guest,
        ];
    }
}