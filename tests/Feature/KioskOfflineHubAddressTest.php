<?php

namespace Tests\Feature;

use App\Http\Controllers\KioskController;
use App\Models\Gym;
use App\Models\OfflineHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Where a tablet is told the gym's PC is.
 *
 * The kiosk page comes from the gym's server, which does not carry the PC's
 * address in its own settings. It has the address each PC gave when it was
 * activated, and that is what the tablet needs to fall back to the PC when the
 * server stops answering.
 */
class KioskOfflineHubAddressTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_server_hands_tablets_the_address_its_active_pc_registered(): void
    {
        config(['offline.hub.lan_url' => null]);
        $gym = Gym::factory()->create();
        $this->hub($gym, ['lan_url' => 'http://192.168.1.50:8080/']);

        $offline = $this->offlinePayload($gym, 'tok123');

        $this->assertSame('http://192.168.1.50:8080/api/kiosk/tok123', $offline['hubUrl']);
        $this->assertSame(5000, $offline['cloudProbeIntervalMs']);
    }

    #[Test]
    public function a_gym_without_a_usable_pc_gets_no_hub(): void
    {
        config(['offline.hub.lan_url' => null]);
        $gym = Gym::factory()->create();
        $other = Gym::factory()->create();

        $this->hub($other, ['lan_url' => 'http://192.168.9.9']);
        $this->hub($gym, ['lan_url' => 'http://192.168.1.60', 'status' => OfflineHub::STATUS_REVOKED]);
        $this->hub($gym, ['lan_url' => 'http://127.0.0.1:8080']);

        $this->assertNull($this->offlinePayload($gym, 'tok123')['hubUrl']);
    }

    #[Test]
    public function on_the_pc_itself_its_own_address_answers(): void
    {
        config(['offline.hub.lan_url' => 'http://192.168.1.70:8080']);
        $gym = Gym::factory()->create();
        $this->hub($gym, ['lan_url' => 'http://192.168.1.50:8080']);

        $this->assertSame('http://192.168.1.70:8080/api/kiosk/tok123', $this->offlinePayload($gym, 'tok123')['hubUrl']);
    }

    /**
     * @return array<string, mixed>
     */
    private function offlinePayload(Gym $gym, string $token): array
    {
        $method = new ReflectionMethod(KioskController::class, 'kioskOfflinePayload');

        return $method->invoke(app(KioskController::class), $token, $gym);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function hub(Gym $gym, array $attributes): OfflineHub
    {
        return OfflineHub::query()->withoutGlobalScopes()->create(array_merge([
            'gym_id' => $gym->id,
            'uuid' => (string) Str::uuid(),
            'token_hash' => bcrypt(Str::random(40)),
            'status' => OfflineHub::STATUS_ACTIVE,
            'activated_at' => now(),
        ], $attributes));
    }
}
