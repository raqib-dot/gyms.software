<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Feedback;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Cache\FileStore;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Production-like nodes run the file or database cache store, which cannot
 * tag. Model hooks and admin saves used to call Cache::flush() there, which
 * also emptied the PIN lockout counters, login throttles and signup codes
 * that live in the same store. These tests run on a real file store.
 */
class UntaggableCacheFlushScopeTest extends TestCase
{
    use RefreshDatabase;

    private static ?string $cacheDirectory = null;

    public function createApplication(): Application
    {
        self::$cacheDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gs-cache-flush-'.Str::random(10);

        /** @var Application $app */
        $app = require __DIR__.'/../../bootstrap/app.php';

        // Set before the providers boot, so the RateLimiter the app resolves
        // at boot is built on the file store too.
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $app['config']->set('cache.stores.untaggable_test', [
                'driver' => 'file',
                'path' => self::$cacheDirectory,
                'lock_path' => self::$cacheDirectory,
            ]);
            $app['config']->set('cache.default', 'untaggable_test');
            $app['config']->set('cache.limiter', 'untaggable_test');
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function tearDown(): void
    {
        if (self::$cacheDirectory !== null && is_dir(self::$cacheDirectory)) {
            File::deleteDirectory(self::$cacheDirectory);
        }

        parent::tearDown();
    }

    #[Test]
    public function the_test_runs_on_an_untaggable_store(): void
    {
        $this->assertInstanceOf(FileStore::class, Cache::getStore());
    }

    #[Test]
    public function a_wrong_pin_at_the_kiosk_leaves_the_rest_of_the_cache_alone(): void
    {
        [$token, $secret] = $this->checkInKiosk();

        Cache::put('unrelated-sentinel', 'alive', 600);

        $this->postJson("/api/kiosk/{$token}/check-in/pin", ['pin' => '99887'], [
            'X-Terminal-Id' => 'kiosk-1',
            'X-Kiosk-Secret' => $secret,
        ])->assertStatus(400);

        $this->assertSame('alive', Cache::get('unrelated-sentinel'));
    }

    #[Test]
    public function wrong_pins_lock_the_terminal_out_on_a_file_cache(): void
    {
        [$token, $secret] = $this->checkInKiosk();
        $headers = ['X-Terminal-Id' => 'kiosk-1', 'X-Kiosk-Secret' => $secret];

        // The default allowance is five wrong PINs.
        foreach ([4, 3, 2, 1, 0] as $remaining) {
            $this->postJson("/api/kiosk/{$token}/check-in/pin", ['pin' => '99887'], $headers)
                ->assertStatus(400)
                ->assertJsonPath('attempts_remaining', $remaining);
        }

        $this->postJson("/api/kiosk/{$token}/check-in/pin", ['pin' => '99887'], $headers)
            ->assertStatus(429);
    }

    #[Test]
    public function booking_a_class_by_pin_locks_out_after_the_gyms_wrong_pin_limit(): void
    {
        [$token, $secret, $schedule, $member] = $this->classesKiosk();
        $headers = ['X-Terminal-Id' => 'classes-1', 'X-Kiosk-Secret' => $secret];

        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/api/kiosk/{$token}/classes/book/pin", [
                'class_schedule_id' => $schedule->id,
                'pin' => '99887',
            ], $headers)->assertStatus(400);
        }

        // Even the right PIN is refused until the lockout passes.
        $this->postJson("/api/kiosk/{$token}/classes/book/pin", [
            'class_schedule_id' => $schedule->id,
            'pin' => '12345',
        ], $headers)->assertStatus(429);

        $this->assertDatabaseMissing('class_bookings', ['user_id' => $member->id]);
    }

    #[Test]
    public function model_writes_forget_the_gyms_figures_and_nothing_else(): void
    {
        $models = [
            new CheckIn(['gym_id' => 41]),
            new ClassBooking(['gym_id' => 41]),
            new ClassSchedule(['gym_id' => 41]),
            new Membership(['gym_id' => 41]),
            new Payment(['gym_id' => 41]),
            new Feedback(['gym_id' => 41]),
        ];

        foreach ($models as $model) {
            Cache::put('unrelated-sentinel', 'alive', 600);
            Cache::put('tags:reporting|dashboard:dashboard_stats_41', ['stale'], 600);
            Cache::put('tags:reporting:checkin_stats_41', ['stale'], 600);
            Cache::put('tags:reporting|dashboard:dashboard_stats_42', ['other gym'], 600);

            $method = new \ReflectionMethod($model, 'flushRelevantCache');
            $method->invoke(null, $model);

            $name = class_basename($model);
            $this->assertSame('alive', Cache::get('unrelated-sentinel'), "{$name} emptied the whole cache");
            $this->assertNull(Cache::get('tags:reporting|dashboard:dashboard_stats_41'), "{$name} left the dashboard stale");
            $this->assertNull(Cache::get('tags:reporting:checkin_stats_41'), "{$name} left the report stale");
            $this->assertSame(['other gym'], Cache::get('tags:reporting|dashboard:dashboard_stats_42'));
        }
    }

    #[Test]
    public function an_admin_settings_save_keeps_signup_codes_and_throttles_but_refreshes_settings(): void
    {
        $this->useMasterHost();
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        Setting::set('app_name', 'Old name');
        $this->assertSame('Old name', Setting::get('app_name'));
        // Changed behind the model's back, so only a cache clear shows it.
        DB::table('settings')->where('key', 'app_name')->update(['value' => 'New name']);

        Cache::put('registration:gym_owner:otp:abc', ['code' => 'hash'], 600);
        RateLimiter::hit('login-throttle-sentinel', 600);

        $this->actingAs($admin)
            ->put(route('admin.settings.integrations.google-analytics.update'), [
                'google_analytics_enabled' => '0',
                'google_analytics_measurement_id' => '',
            ])
            ->assertRedirect(route('admin.settings.integrations'));

        $this->assertSame(['code' => 'hash'], Cache::get('registration:gym_owner:otp:abc'));
        $this->assertSame(1, RateLimiter::attempts('login-throttle-sentinel'));
        $this->assertSame('New name', Setting::get('app_name'));
    }

    #[Test]
    public function clearing_the_settings_cache_only_forgets_settings(): void
    {
        Setting::set('app_name', 'Old name');
        Setting::get('app_name');
        DB::table('settings')->where('key', 'app_name')->update(['value' => 'New name']);
        Cache::put('unrelated-sentinel', 'alive', 600);

        Setting::clearCache();

        $this->assertSame('alive', Cache::get('unrelated-sentinel'));
        $this->assertSame('New name', Setting::get('app_name'));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function checkInKiosk(): array
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->package()->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        return [$link->token(), (string) $link->secret()];
    }

    /**
     * @return array{0: string, 1: string, 2: ClassSchedule, 3: User}
     */
    private function classesKiosk(): array
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->package()->id,
            'settings' => ['kiosk_enabled' => true],
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CLASSES,
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'is_active' => true,
            'pin_code' => '12345',
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 10.00,
            'booking_opens_hours' => 48,
            'booking_closes_hours' => 0,
        ]);

        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(3),
            'status' => 'scheduled',
            'booked_count' => 0,
            'waitlist_count' => 0,
        ]);

        return [$link->token(), (string) $link->secret(), $schedule, $member];
    }

    private function package(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Kiosk package',
            'description' => 'Kiosk package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'classes_enabled' => true,
            ],
            'limits' => [
                'non_pos_kiosk_licenses' => 2,
            ],
        ]);
    }

    private function useMasterHost(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8000',
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'cache-flush-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'cache-flush-test-admin',
            'name' => 'Cache Flush Test Admin',
            'url' => 'http://127.0.0.1',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 100,
        ]);
    }
}
