<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The browser API sat behind "signed in" alone, so any member could list
 * every other member of their gym with email, phone, address, date of birth,
 * medical notes and last login IP, and read the gym's revenue.
 */
class BrowserApiStaffOnlyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_member_cannot_read_other_members_or_the_gyms_figures(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $other = User::factory()->member()->create(['gym_id' => $gym->id]);

        foreach ([
            '/api/members',
            '/api/members/'.$other->id,
            '/api/members/'.$other->id.'/check-ins',
            '/api/members/'.$other->id.'/passes',
            '/api/dashboard/stats',
            '/api/transactions',
            '/api/products',
            '/api/feedback',
            '/api/membership-plans',
            '/api/passes',
        ] as $uri) {
            $this->actingAs($member)->getJson($uri)->assertForbidden();
        }

        $this->actingAs($member)
            ->putJson('/api/members/'.$other->id, ['first_name' => 'Changed'])
            ->assertForbidden();
    }

    #[Test]
    public function a_member_keeps_their_own_endpoints(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $this->actingAs($member)->getJson('/api/user')->assertOk()->assertJsonPath('id', $member->id);
        $this->actingAs($member)->getJson('/api/classes/my-bookings')->assertOk();
    }

    #[Test]
    public function staff_still_reach_the_member_list(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        User::factory()->member()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)->getJson('/api/members')->assertOk();
    }

    #[Test]
    public function no_route_points_at_a_controller_method_that_does_not_exist(): void
    {
        $broken = [];

        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (! str_contains($action, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $action);
            if (! class_exists($class) || ! method_exists($class, $method)) {
                $broken[] = implode('|', $route->methods()).' '.$route->uri().' -> '.$action;
            }
        }

        $this->assertSame([], $broken, "These routes answer 500 every time:\n".implode("\n", $broken));
    }
}
