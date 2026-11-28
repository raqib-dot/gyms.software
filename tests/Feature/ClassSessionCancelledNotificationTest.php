<?php

namespace Tests\Feature;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\User;
use App\Notifications\ClassSessionCancelledNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ClassSessionCancelledNotificationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_bookings_button_points_at_the_gyms_own_host_not_the_node(): void
    {
        // The email is built on the queue, where url() is the node's own
        // address. Members can only sign in on their gym's host.
        config()->set('app.url', 'https://node-3.gyms.software');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
        ]);
        $gymClass = GymClass::factory()->create(['gym_id' => $gym->id]);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
        ]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $mail = (new ClassSessionCancelledNotification($schedule, 'Studio maintenance'))->toMail($member);

        $this->assertSame('https://flexfitness.gyms.software/member/bookings', $mail->actionUrl);
    }

    #[Test]
    public function a_gym_with_its_own_domain_gets_links_on_that_domain(): void
    {
        config()->set('app.url', 'https://node-3.gyms.software');

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => 'flexfitnessgym.uk',
            'custom_domain_live_host' => 'flexfitnessgym.uk',
        ]);
        $gymClass = GymClass::factory()->create(['gym_id' => $gym->id]);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
        ]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $mail = (new ClassSessionCancelledNotification($schedule, ''))->toMail($member);

        $this->assertSame('https://flexfitnessgym.uk/member/bookings', $mail->actionUrl);
    }

    #[Test]
    public function a_custom_domain_that_is_not_live_yet_is_not_used_for_links(): void
    {
        // Saved by an admin before the owner has added the DNS records. The
        // subdomain is the address that works until the domain goes live.
        config()->set('app.url', 'https://node-3.gyms.software');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => 'flexfitnessgym.uk',
        ]);
        $gymClass = GymClass::factory()->create(['gym_id' => $gym->id]);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
        ]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $mail = (new ClassSessionCancelledNotification($schedule, ''))->toMail($member);

        $this->assertSame('https://flexfitness.gyms.software/member/bookings', $mail->actionUrl);
    }
}
