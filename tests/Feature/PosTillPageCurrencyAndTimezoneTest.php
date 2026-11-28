<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\PosRegister;
use App\Models\User;
use App\Services\Pos\PosRegisterPagePayload;
use App\Services\Pos\PosSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The till has to know the gym's currency and time zone from the moment it
 * boots.
 *
 * Without the currency it showed every price, total and change figure in
 * pounds while the card reader charged the gym's real currency. Without the
 * zone it opened the Z-report on the UTC date, which is tomorrow for a US gym
 * every evening at closing time.
 */
class PosTillPageCurrencyAndTimezoneTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_till_page_names_the_gyms_currency_and_time_zone(): void
    {
        [$gym, $staff, $till] = $this->gymWithTill(['currency' => 'eur', 'timezone' => 'America/New_York']);

        $attributes = app(PosRegisterPagePayload::class)->mountAttributes($gym, $till, $staff);

        $this->assertSame('EUR', $attributes['data-pos-currency']);
        $this->assertSame('America/New_York', $attributes['data-pos-timezone']);
    }

    #[Test]
    public function a_gym_with_no_time_zone_is_sent_utc_like_the_server_reads_it(): void
    {
        [$gym, $staff, $till] = $this->gymWithTill(['currency' => 'GBP', 'timezone' => '']);

        $attributes = app(PosRegisterPagePayload::class)->mountAttributes($gym, $till, $staff);

        $this->assertSame('GBP', $attributes['data-pos-currency']);
        $this->assertSame('UTC', $attributes['data-pos-timezone']);
    }

    #[Test]
    public function the_snapshot_names_the_same_time_zone_as_the_till_page(): void
    {
        // A till that boots from its saved snapshot reads the zone from
        // there. The snapshot fell back to the app's zone while the page and
        // the server fell back to UTC, so the two could open the Z-report on
        // different days for a gym with no zone set.
        config(['app.timezone' => 'Europe/London']);
        [$gym, $staff, $till] = $this->gymWithTill(['currency' => 'GBP', 'timezone' => '']);

        $snapshot = app(PosSnapshotService::class)->snapshot($gym, $till);
        $attributes = app(PosRegisterPagePayload::class)->mountAttributes($gym, $till, $staff);

        $this->assertSame('UTC', $snapshot['gym']['timezone']);
        $this->assertSame($attributes['data-pos-timezone'], $snapshot['gym']['timezone']);
    }

    /**
     * @param  array<string, mixed>  $gymAttributes
     * @return array{0: Gym, 1: User, 2: PosRegister}
     */
    private function gymWithTill(array $gymAttributes): array
    {
        $gym = Gym::factory()->create($gymAttributes);

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
        ]);

        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD'.strtoupper(Str::random(3)),
            'is_active' => true,
        ]);

        return [$gym->refresh(), $staff, $till];
    }
}
