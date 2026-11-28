<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Events\MemberCheckedIn;
use App\Models\CheckIn;
use App\Models\User;
use App\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class DashboardWebSocketTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function member_check_in_broadcasts_event()
    {
        Event::fake();

        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $checkIn = CheckIn::factory()->create([
            'user_id' => $user->id,
            'gym_id' => $gym->id,
        ]);

        // Trigger the event
        event(new MemberCheckedIn($checkIn));

        Event::assertDispatched(MemberCheckedIn::class, function ($event) use ($checkIn) {
            return $event->checkIn->id === $checkIn->id;
        });
    }

    #[Test]
    public function member_check_in_event_broadcasts_on_correct_channel()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $checkIn = CheckIn::factory()->create([
            'user_id' => $user->id,
            'gym_id' => $gym->id,
        ]);

        $event = new MemberCheckedIn($checkIn);

        $channels = $event->broadcastOn();

        $this->assertCount(1, $channels);
        $this->assertInstanceOf(\Illuminate\Broadcasting\PrivateChannel::class, $channels[0]);
        $this->assertEquals('gym.' . $gym->id . '.check-ins', $channels[0]->name);
    }

    #[Test]
    public function member_check_in_event_broadcasts_correct_data()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'John',
            'last_name' => 'Doe',
        ]);

        $checkIn = CheckIn::factory()->create([
            'user_id' => $user->id,
            'gym_id' => $gym->id,
            'check_in_method' => 'qr_code',
        ]);

        $event = new MemberCheckedIn($checkIn);

        $data = $event->broadcastWith();

        $this->assertEquals($checkIn->id, $data['check_in_id']);
        $this->assertEquals($user->id, $data['user_id']);
        $this->assertEquals('John Doe', $data['user_name']);
        $this->assertEquals('qr_code', $data['method']);
        $this->assertFalse($data['is_guest']);
    }
}