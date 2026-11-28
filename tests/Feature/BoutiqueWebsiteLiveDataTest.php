<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The boutique template's public pages must only show what the gym's own
 * data says: real coaches, real spaces, real session times and the gym's
 * own name, never demo copy.
 */
class BoutiqueWebsiteLiveDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);
    }

    public function test_classes_schedule_shows_the_real_coach_spaces_and_session_length(): void
    {
        $gym = $this->createBoutiqueGym('liveboutique', 'Live Boutique Fitness');

        $maya = User::factory()->create(['gym_id' => $gym->id, 'first_name' => 'Maya', 'last_name' => 'Shah']);
        $owen = User::factory()->create(['gym_id' => $gym->id, 'first_name' => 'Owen', 'last_name' => 'Price']);
        $priya = User::factory()->create(['gym_id' => $gym->id, 'first_name' => 'Priya', 'last_name' => 'Nair']);

        $hiit = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'HIIT Surge',
            'duration_minutes' => 40,
            'is_visible' => true,
            'is_active' => true,
            'is_featured' => true,
            'display_order' => 1,
        ]);
        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $hiit->id,
            'trainer_id' => $maya->id,
            'starts_at' => now()->addDay()->setTime(18, 0),
            'ends_at' => now()->addDay()->setTime(19, 0),
            'duration_minutes' => 60,
            'max_capacity' => 2,
            'booked_count' => 2,
            'status' => 'scheduled',
        ]);

        $power = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Afterwork Power',
            'duration_minutes' => 50,
            'is_visible' => true,
            'is_active' => true,
            'is_featured' => true,
            'display_order' => 2,
        ]);
        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $power->id,
            'trainer_id' => $owen->id,
            'substitute_trainer_id' => $priya->id,
            'is_substitute' => true,
            'starts_at' => now()->addDays(2)->setTime(17, 30),
            'ends_at' => now()->addDays(2)->setTime(18, 15),
            'duration_minutes' => 45,
            'max_capacity' => 10,
            'booked_count' => 3,
            'status' => 'scheduled',
        ]);

        // A class with nothing on the timetable must not get a made-up time.
        GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Boxing Conditioning',
            'is_visible' => true,
            'is_active' => true,
            'is_featured' => true,
            'display_order' => 3,
        ]);

        $html = (string) $this->get('http://liveboutique.gyms.software/en/classes')
            ->assertOk()
            ->assertSeeText('HIIT Surge')
            ->assertSeeText('Afterwork Power')
            ->assertSeeText('Boxing Conditioning')
            ->getContent();

        $hiitRow = $this->scheduleRow($html, 'HIIT Surge');
        $this->assertStringContainsString('Maya S.', $hiitRow);
        $this->assertStringContainsString('Full', $hiitRow);
        $this->assertStringContainsString('1h', $hiitRow);
        $this->assertStringNotContainsString('40m', $hiitRow);

        $powerRow = $this->scheduleRow($html, 'Afterwork Power');
        $this->assertStringContainsString('Priya N.', $powerRow);
        $this->assertStringNotContainsString('Owen', $powerRow);
        $this->assertStringContainsString('7 left', $powerRow);
        $this->assertStringContainsString('45m', $powerRow);

        $boxingRow = $this->scheduleRow($html, 'Boxing Conditioning');
        $this->assertStringContainsString(__('website.ui.schedule_pending'), $boxingRow);

        foreach (['Jake M.', 'Sarah K.', 'Tom R.', 'Wed, 28 May', '06:30', '08:00', '3 left', '5 left', '4 left'] as $demo) {
            $this->assertStringNotContainsString($demo, $html, "Demo value [{$demo}] leaked onto the public schedule.");
        }
    }

    public function test_next_session_is_picked_on_the_gyms_clock_for_a_visitor_who_is_not_signed_in(): void
    {
        // 19:00 UTC is 15:00 in New York and 20:00 in London (summer time).
        $this->travelTo(Carbon::parse('2026-07-15 19:00:00', 'UTC'));

        // West of UTC: tonight's 18:00 class is still three hours away.
        $newYork = $this->createBoutiqueGym('nycboutique', 'NYC Boutique Fitness');
        $newYork->forceFill(['timezone' => 'America/New_York'])->save();
        $this->createClassWithSessions($newYork, 'Evening Burn', ['2026-07-15 18:00:00', '2026-07-16 18:00:00']);

        // East of UTC: the 19:30 class started half an hour ago.
        $london = $this->createBoutiqueGym('ldnboutique', 'London Boutique Fitness');
        $london->forceFill(['timezone' => 'Europe/London'])->save();
        $this->createClassWithSessions($london, 'Late Lift', ['2026-07-15 19:30:00', '2026-07-16 19:30:00']);

        $newYorkHtml = (string) $this->get('http://nycboutique.gyms.software/en/classes')->assertOk()->getContent();
        $newYorkRow = $this->scheduleRow($newYorkHtml, 'Evening Burn');
        $this->assertStringContainsString('Wed 15 Jul, 6:00pm', $newYorkRow);

        $londonHtml = (string) $this->get('http://ldnboutique.gyms.software/en/classes')->assertOk()->getContent();
        $londonRow = $this->scheduleRow($londonHtml, 'Late Lift');
        $this->assertStringContainsString('Thu 16 Jul, 7:30pm', $londonRow);
        $this->assertStringNotContainsString('Wed 15 Jul', $londonRow);
    }

    public function test_membership_checkout_names_the_gym_it_belongs_to(): void
    {
        $gym = $this->createBoutiqueGym('ironboutique', 'Iron Boutique Fitness');

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly Access',
            'price' => 30,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $this->get('http://ironboutique.gyms.software/en/memberships/checkout')
            ->assertOk()
            ->assertSeeText('Secure your place at Iron Boutique Fitness')
            ->assertDontSeeText('Flex Fitness');
    }

    public function test_no_public_template_carries_another_gyms_name(): void
    {
        // Flex Fitness is a real customer. Its name sat in the boutique
        // checkout copy and as the facilities fallback, so other gyms on the
        // template could show it. Templates must use the tenant's own name.
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            resource_path('views/tenant/templates'),
            \FilesystemIterator::SKIP_DOTS,
        ));

        foreach ($files as $file) {
            $this->assertStringNotContainsString(
                'Flex Fitness',
                (string) file_get_contents($file->getPathname()),
                $file->getPathname(),
            );
        }
    }

    /**
     * @param  list<string>  $startsAt  Session start times on the gym's own clock.
     */
    private function createClassWithSessions(Gym $gym, string $name, array $startsAt): void
    {
        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => $name,
            'is_visible' => true,
            'is_active' => true,
            'is_featured' => true,
            'display_order' => 1,
        ]);

        foreach ($startsAt as $start) {
            ClassSchedule::factory()->create([
                'gym_id' => $gym->id,
                'gym_class_id' => $gymClass->id,
                'starts_at' => $start,
                'ends_at' => Carbon::parse($start)->addHour()->format('Y-m-d H:i:s'),
                'duration_minutes' => 60,
                'max_capacity' => 10,
                'booked_count' => 0,
                'status' => 'scheduled',
            ]);
        }
    }

    private function scheduleRow(string $html, string $className): string
    {
        $namePosition = strpos($html, '>'.$className.'</p>');
        $this->assertNotFalse($namePosition, "No schedule row for {$className}.");

        $rowStart = strrpos(substr($html, 0, $namePosition), '<div class="grid');
        $rowEnd = strpos($html, '</div>', $namePosition);

        return substr($html, $rowStart, $rowEnd - $rowStart);
    }

    private function createBoutiqueGym(string $subdomain, string $name): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'boutique-live-'.str()->lower((string) str()->uuid()),
            'name' => 'Website Gallery',
            'description' => 'Website-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => true, 'classes_enabled' => true],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'subdomain' => $subdomain,
            'custom_domain' => null,
            'is_active' => true,
            'name' => $name,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'boutique',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'classes' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                        'contact' => ['enabled' => true],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);
    }
}
