<?php

namespace App\Events;

use App\Models\Membership;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MembershipCreated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public Membership $membership;

    /**
     * True when the membership came from the member CSV import. Those are
     * existing members moved over from another system, hundreds at a time,
     * so the listeners that email about a new sign-up skip them.
     */
    public bool $fromImport = false;

    public function __construct(Membership $membership, bool $fromImport = false)
    {
        $this->membership = $membership;
        $this->fromImport = $fromImport;
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('gym.' . $this->membership->gym_id . '.memberships'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'membership.created';
    }

    public function broadcastWith(): array
    {
        return [
            'membership_id' => $this->membership->id,
            'user_id' => $this->membership->user_id,
            'user_name' => $this->membership->user?->name,
            'plan_name' => $this->membership->membershipPlan?->name,
            'price' => $this->membership->price_paid,
            'start_date' => $this->membership->start_date->toDateString(),
            'created_at' => $this->membership->created_at->toIso8601String(),
        ];
    }
}