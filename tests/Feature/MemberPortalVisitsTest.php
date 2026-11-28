<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Models\WebcamCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MemberPortalVisitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_visits_payload_reports_stats_chart_calendar_and_recent_rows(): void
    {
        $gym = $this->createGym();
        $member = $this->createMember($gym);

        // Two-day streak with measurable sessions, plus an older visit.
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'biometric',
            'checked_in_at' => now()->setTime(9, 0),
            'checked_out_at' => now()->setTime(10, 30),
            'location' => 'Main Gym',
        ]);
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'qr_code',
            'checked_in_at' => now()->subDay()->setTime(12, 0),
            'checked_out_at' => now()->subDay()->setTime(13, 0),
        ]);
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subDays(5)->setTime(15, 0),
        ]);

        // Failed attempts must not count towards stats.
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'failed',
            'is_valid' => false,
            'failure_reason' => 'invalid_pin',
            'checked_in_at' => now()->setTime(8, 0),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/visits');

        $response->assertOk();
        $response->assertSee('data-member-portal-shell="visits"', false);

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-visits-props');

        $this->assertSame('visits', $payload['nav']['active']);

        $stats = collect($payload['stats'])->keyBy('key');
        $this->assertSame('3', $stats['total']['value']);
        $this->assertSame('2', $stats['streak']['value']);
        $this->assertSame('1h 15m', $stats['avg']['value']);

        $weeks = collect($payload['activity']['views'])->firstWhere('key', 'weeks');
        $this->assertCount(12, $weeks['bars']);
        $this->assertSame(3, array_sum(array_column($weeks['bars'], 'count')));

        $this->assertCount(3, (array) $payload['calendar']['days']);
        $this->assertSame(today()->toDateString(), $payload['calendar']['today']);

        // All four check-ins (including the failed attempt) appear in the table.
        $this->assertCount(4, $payload['recent']['rows']);
        $failedRow = collect($payload['recent']['rows'])->firstWhere('ok', false);
        $this->assertNotNull($failedRow);
        $this->assertSame('Invalid PIN Code', $failedRow['note']);

        $visitStats = collect($payload['visit_stats']['rows'])->keyBy('key');
        $this->assertSame('1h 30m', $visitStats['longest']['value']);
        $this->assertSame(now()->subDays(5)->translatedFormat('j M Y'), $visitStats['first']['value']);

        $this->assertTrue($payload['streak']['active']);
    }

    public function test_visits_data_endpoint_paginates_rows(): void
    {
        $gym = $this->createGym();
        $member = $this->createMember($gym);

        for ($i = 0; $i < 10; $i++) {
            CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'checked_in_at' => now()->subDays($i)->setTime(11, 0),
            ]);
        }

        $firstPage = $this->actingAs($member)
            ->getJson('https://flexfitness.gyms.software/member/visits/data')
            ->assertOk()
            ->json();

        $this->assertCount(8, $firstPage['rows']);
        $this->assertSame(1, $firstPage['page']);
        $this->assertSame(2, $firstPage['last_page']);
        $this->assertSame(10, $firstPage['total']);

        $secondPage = $this->actingAs($member)
            ->getJson('https://flexfitness.gyms.software/member/visits/data?page=2')
            ->assertOk()
            ->json();

        $this->assertCount(2, $secondPage['rows']);
        $this->assertSame(2, $secondPage['page']);
    }

    public function test_member_can_view_own_check_in_photo_but_not_another_members(): void
    {
        Storage::fake('local');

        $gym = $this->createGym();
        $member = $this->createMember($gym);
        $otherMember = $this->createMember($gym);

        $ownCheckIn = $this->createCheckInWithPhoto($gym, $member, 'captures/own.jpg');
        $othersCheckIn = $this->createCheckInWithPhoto($gym, $otherMember, 'captures/other.jpg');

        $response = $this->actingAs($member)
            ->get("https://flexfitness.gyms.software/member/visits/{$ownCheckIn->id}/photo");

        $response->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));

        $this->actingAs($member)
            ->get("https://flexfitness.gyms.software/member/visits/{$othersCheckIn->id}/photo")
            ->assertNotFound();

        $payload = $this->decodeJsonIslandProps(
            $this->actingAs($member)->get('https://flexfitness.gyms.software/member/visits')->getContent(),
            'member-visits-props'
        );

        $this->assertSame(
            "/member/visits/{$ownCheckIn->id}/photo",
            $payload['recent']['rows'][0]['photo_url']
        );
    }

    private function createCheckInWithPhoto(Gym $gym, User $member, string $path): CheckIn
    {
        Storage::disk('local')->put($path, 'jpeg-bytes');

        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->setTime(9, 30),
        ]);

        $capture = WebcamCapture::create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_id' => $checkIn->id,
            's3_key' => '',
            'local_path' => $path,
            'reason' => 'manual_capture',
            'captured_at' => now(),
            'reviewed' => false,
        ]);

        $checkIn->update(['webcam_capture_id' => $capture->id]);

        return $checkIn;
    }

    private function createGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Member Portal Package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['classes_enabled' => false],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);
    }

    private function createMember(Gym $gym): User
    {
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        return $member;
    }

    private function decodeJsonIslandProps(string $html, string $scriptId): array
    {
        $pattern = '/<script[^>]*\bid="' . preg_quote($scriptId, '/') . '"[^>]*>(.*?)<\/script>/s';

        $this->assertMatchesRegularExpression(
            $pattern,
            $html,
            "JSON island script tag #{$scriptId} not found in response."
        );

        preg_match($pattern, $html, $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
