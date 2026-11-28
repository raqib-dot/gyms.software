<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every role gets the same staff dashboard, but not every role can open the
 * pages it links to. A coach cannot use the till (/pos needs process-epos) or
 * open the payments list (/payments needs view-finance), and front desk staff
 * cannot open the class schedule (it needs manage-classes). Their dashboard
 * must not hand them links that only answer 403, and a coach gets none of the
 * gym's money figures.
 */
class DashboardLinksFollowStaffAbilitiesTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-09-26 09:00:00'));

        // A gym on a live package, so the dashboard renders rather than the
        // "no active paid plan" notice.
        $package = GymPackage::query()->create([
            'code' => 'dashboard-links-'.strtolower(Str::random(8)),
            'name' => 'Dashboard Links Package',
            'description' => 'Dashboard Links Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            // Classes on, so the header's classes search target is decided
            // by the viewer's role and not by the package.
            'features' => ['classes' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->subscribed()->create([
            'timezone' => 'UTC',
            'gym_package_id' => $package->id,
        ]);

        // Something for the "running low" tile and attention row.
        Product::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Lifting Straps',
            'track_inventory' => true,
            'stock_quantity' => 1,
            'low_stock_threshold' => 5,
        ]);

        // A class later today that is 80% booked, for the "almost full" row.
        $class = GymClass::factory()->create(['gym_id' => $this->gym->id, 'name' => 'Spin']);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->setTime(18, 0),
            'ends_at' => now()->setTime(19, 0),
            'max_capacity' => 5,
        ]);

        foreach (range(1, 4) as $ignored) {
            ClassBooking::factory()->create([
                'gym_id' => $this->gym->id,
                'class_schedule_id' => $schedule->id,
                'user_id' => User::factory()->member()->create(['gym_id' => $this->gym->id])->id,
                'status' => 'confirmed',
            ]);
        }

        // A payment waiting to be confirmed, for the pending payments tile
        // and attention row, and one taken today for the revenue figures.
        foreach (['pending' => 25, 'succeeded' => 40] as $status => $amount) {
            Payment::factory()->create([
                'gym_id' => $this->gym->id,
                'user_id' => User::factory()->member()->create(['gym_id' => $this->gym->id])->id,
                'amount' => $amount,
                'status' => $status,
                'payment_method' => 'cash',
                'payment_type' => 'one_time',
                'processed_at' => now(),
                'refund_amount' => 0,
            ]);
        }
    }

    #[Test]
    public function a_coach_gets_no_payments_links_and_no_money_figures(): void
    {
        $coach = $this->staff(User::ROLE_GYM_COACH);
        $this->assertTrue($coach->cannot('view-finance'));

        $response = $this->actingAs($coach)->get('/dashboard');
        $payload = $this->dashboardPayload($response);

        // /payments needs view-finance, so every link to it would be a 403.
        $this->assertFalse($payload['canViewFinance']);
        $this->assertNull($payload['routes']['revenue']);
        $this->assertNull($payload['routes']['pendingPayments']);
        $this->assertNull($this->item($payload['pulse'], 'pending_payments')['url']);
        $pending = $this->item($payload['attention'], 'pending_payments');
        $this->assertNull($pending['url']);
        $this->assertSame(1, $pending['count']);

        // No money figures either: not today's takings, not the chart, not
        // the sum of the pending payments.
        $this->assertNull($pending['amount']);
        $this->assertNull($payload['stats']['revenue_today']);
        $this->assertNull($payload['stats']['revenue_this_month']);
        $this->assertNull($payload['revenueMomentum']);
        $this->actingAs($coach)->getJson(route('dashboard.chart-data', ['type' => 'revenue-momentum']))->assertForbidden();
        $this->actingAs($coach)->getJson(route('dashboard.chart-data', ['type' => 'revenue']))->assertForbidden();
        $this->actingAs($coach)->getJson(route('dashboard.chart-data', ['type' => 'check-ins']))->assertOk();

        // The older browser API hands out the same figures, so it must hide
        // the money too while keeping the counts.
        $apiStats = $this->actingAs($coach)->getJson('/api/dashboard/stats')->assertOk()->json();
        foreach (['revenue_today', 'revenue_yesterday', 'revenue_this_month', 'revenue_change'] as $key) {
            $this->assertArrayHasKey($key, $apiStats);
            $this->assertNull($apiStats[$key], "{$key} reached a coach.");
        }
        $this->assertArrayHasKey('check_ins_today', $apiStats);
        $this->assertNotNull($apiStats['active_members']);

        $attention = $this->actingAs($coach)->getJson(route('dashboard.pulse'))->assertOk()->json('data.attention');
        $this->assertNull($this->item($attention, 'pending_payments')['url']);
        $this->assertNull($this->item($attention, 'pending_payments')['amount']);

        // The header's notification settings link needs the Settings hub.
        $header = $this->headerProps($response);
        $this->assertNotContains(
            route('settings.notifications'),
            array_column($header['notifications']['links'], 'href')
        );
        $this->assertSame(route('classes.index'), $header['search']['classesUrl']);
    }

    #[Test]
    public function front_desk_staff_keep_the_payments_links_but_get_no_classes_search(): void
    {
        $desk = $this->staff(User::ROLE_GYM_FRONT_DESK);
        $this->assertTrue($desk->can('view-finance'));

        $response = $this->actingAs($desk)->get('/dashboard');
        $payload = $this->dashboardPayload($response);

        $this->assertTrue($payload['canViewFinance']);
        $this->assertSame(route('payments.index', [], false), $payload['routes']['revenue']);
        $this->assertSame(route('payments.index', ['status' => 'pending'], false), $this->item($payload['attention'], 'pending_payments')['url']);
        $this->assertEquals(25, $this->item($payload['attention'], 'pending_payments')['amount']);
        $this->assertEquals(40, $payload['stats']['revenue_today']);

        // The classes page answers 403 for front desk staff.
        $this->assertSame('', $this->headerProps($response)['search']['classesUrl']);
    }

    #[Test]
    public function a_coach_gets_no_till_links_but_keeps_the_class_schedule(): void
    {
        $coach = $this->staff(User::ROLE_GYM_COACH);
        $this->assertTrue($coach->cannot('process-epos'));

        $payload = $this->dashboardPayload($this->actingAs($coach)->get('/dashboard'));

        $this->assertNull($this->item($payload['pulse'], 'low_stock')['url']);
        $this->assertNull($this->item($payload['attention'], 'low_stock')['url']);
        $this->assertSame(route('classes.schedule', [], false), $payload['routes']['classesSchedule']);

        $attention = $this->actingAs($coach)->getJson(route('dashboard.pulse'))->assertOk()->json('data.attention');
        $this->assertNull($this->item($attention, 'low_stock')['url']);
        $this->assertSame(route('classes.schedule', [], false), $this->item($attention, 'class_almost_full')['url']);
    }

    #[Test]
    public function front_desk_staff_get_no_class_schedule_links_but_keep_the_till(): void
    {
        $desk = $this->staff(User::ROLE_GYM_FRONT_DESK);
        $this->assertTrue($desk->cannot('manage-classes'));

        $payload = $this->dashboardPayload($this->actingAs($desk)->get('/dashboard'));

        $this->assertNull($payload['routes']['classesSchedule']);
        $this->assertNull($this->item($payload['attention'], 'class_almost_full')['url']);
        $this->assertSame(
            route('pos.products.index', [], false),
            $this->item($payload['pulse'], 'low_stock')['url']
        );

        $attention = $this->actingAs($desk)->getJson(route('dashboard.pulse'))->assertOk()->json('data.attention');
        $this->assertNull($this->item($attention, 'class_almost_full')['url']);
        $this->assertSame(route('pos.products.index', [], false), $this->item($attention, 'low_stock')['url']);
    }

    #[Test]
    public function the_owner_keeps_every_link(): void
    {
        $owner = $this->staff(User::ROLE_GYM_OWNER);

        $payload = $this->dashboardPayload($this->actingAs($owner)->get('/dashboard'));

        $this->assertSame(route('classes.schedule', [], false), $payload['routes']['classesSchedule']);
        $this->assertSame(route('pos.products.index', [], false), $this->item($payload['pulse'], 'low_stock')['url']);
        $this->assertSame(route('pos.products.index', [], false), $this->item($payload['attention'], 'low_stock')['url']);
        $this->assertSame(route('classes.schedule', [], false), $this->item($payload['attention'], 'class_almost_full')['url']);

        $this->assertTrue($payload['canViewFinance']);
        $this->assertSame(route('payments.index', [], false), $payload['routes']['revenue']);
        $this->assertSame(route('payments.index', ['status' => 'pending'], false), $payload['routes']['pendingPayments']);
        $this->assertSame(route('payments.index', ['status' => 'pending'], false), $this->item($payload['pulse'], 'pending_payments')['url']);
        $this->assertEquals(40, $payload['stats']['revenue_today']);
        $this->assertIsArray($payload['revenueMomentum']);
        $this->assertEquals(40, $this->actingAs($owner)->getJson('/api/dashboard/stats')->assertOk()->json('revenue_today'));

        $header = $this->headerProps($this->actingAs($owner)->get('/dashboard'));
        $this->assertSame(route('classes.index'), $header['search']['classesUrl']);
        $this->assertContains(route('settings.notifications'), array_column($header['notifications']['links'], 'href'));
    }

    #[Test]
    public function the_live_activity_page_counts_who_is_inside_like_the_dashboard(): void
    {
        $owner = $this->staff(User::ROLE_GYM_OWNER);
        $member = User::factory()->member()->create(['gym_id' => $this->gym->id]);

        // One member who scanned twice, and two contractors with no account.
        CheckIn::factory()->count(2)->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'status' => 'success',
            'checked_in_at' => now()->subMinutes(20),
            'checked_out_at' => null,
        ]);
        foreach (['Pat Plumber', 'Eli Electrician'] as $name) {
            CheckIn::createGuestCheckIn($this->gym->id, $name, null, null, null, null, 'Acme Ltd', 'Work', 'contractor');
        }

        $live = $this->actingAs($owner)->getJson(route('dashboard.activity.live'))->assertOk()->json('data.stats');
        $this->assertSame(3, $live['current_occupancy']);

        $payload = $this->dashboardPayload($this->actingAs($owner)->get('/dashboard'));
        $this->assertSame($payload['live']['current_occupancy'], $live['current_occupancy']);
    }

    /**
     * @return array<string, mixed>
     */
    private function headerProps(TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="app-header-props"[^>]*>(.*?)<\/script>/s',
            (string) $response->getContent(),
            $matches
        );
        $this->assertSame(1, $matched, 'The page did not render the header props.');

        $props = json_decode(trim($matches[1]), true);
        $this->assertIsArray($props);

        return $props;
    }

    private function staff(string $role): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => $role,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardPayload(TestResponse $response): array
    {
        $response->assertOk();

        $matched = preg_match(
            '/<script[^>]*id="modern-dashboard-data"[^>]*>(.*?)<\/script>/s',
            (string) $response->getContent(),
            $matches
        );
        $this->assertSame(1, $matched, 'The dashboard did not render its payload.');

        $payload = json_decode(trim($matches[1]), true);
        $this->assertIsArray($payload);

        return $payload;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function item(array $items, string $key): array
    {
        foreach ($items as $item) {
            if (($item['key'] ?? null) === $key) {
                return $item;
            }
        }

        $this->fail("No dashboard item with key {$key}.");
    }
}
