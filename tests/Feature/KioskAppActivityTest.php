<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskAppActivityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_kiosk_heartbeat_marks_the_terminal_app_as_active(): void
    {
        [$gym, $link] = $this->gymWithCheckInLink();

        $this->assertFalse($link->isAppActive());

        $this->postJson("/api/kiosk/{$link->token()}/heartbeat", [], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertTrue($link->fresh()->isAppActive());
    }

    #[Test]
    public function the_app_stops_counting_as_active_once_the_heartbeats_stop(): void
    {
        [, $link] = $this->gymWithCheckInLink();
        $link->forceFill(['app_active_at' => now()->subSeconds(KioskLink::APP_ACTIVE_WINDOW_SECONDS + 5)])->save();

        $this->assertFalse($link->fresh()->isAppActive());
    }

    #[Test]
    public function a_heartbeat_without_the_secret_is_turned_away(): void
    {
        [, $link] = $this->gymWithCheckInLink();

        $this->postJson("/api/kiosk/{$link->token()}/heartbeat")->assertStatus(401);

        $this->assertNull($link->fresh()->app_active_at);
    }

    #[Test]
    public function a_disabled_terminal_cannot_report_itself_active(): void
    {
        [, $link] = $this->gymWithCheckInLink(['enabled' => false]);

        $this->postJson("/api/kiosk/{$link->token()}/heartbeat", [], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertForbidden();

        $this->assertNull($link->fresh()->app_active_at);
    }

    #[Test]
    public function the_terminals_page_shows_yes_or_no_for_each_terminal(): void
    {
        [$gym, $active] = $this->gymWithCheckInLink();
        $active->forceFill(['app_active_at' => now()])->save();
        $idle = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'settings' => ['enabled' => true],
        ]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            ->assertSee('App is Open &amp; Active displaying options to users:', false)
            ->assertSee('data-kiosk-app-activity="'.$active->id.'"', false)
            ->assertSee('data-kiosk-app-activity="'.$idle->id.'"', false);

        $this->actingAs($owner)
            ->getJson(route('settings.kiosk.links.app-activity'))
            ->assertOk()
            ->assertJsonFragment(['id' => $active->id, 'active' => true])
            ->assertJsonFragment(['id' => $idle->id, 'active' => false]);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{0: Gym, 1: KioskLink}
     */
    private function gymWithCheckInLink(array $settings = []): array
    {
        $package = GymPackage::query()->create([
            'code' => 'app-activity-'.uniqid(),
            'name' => 'Kiosk package',
            'description' => 'Kiosk package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'kiosk_pin' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => array_merge(['enabled' => true, 'check_in_methods' => ['pin']], $settings),
        ]);

        return [$gym, $link];
    }
}
