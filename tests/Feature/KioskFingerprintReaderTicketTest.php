<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Support\Kiosk\FingerprintReaderUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The kiosk page gives the browser a reader address with a ticket for the
 * host it was served from, so the gym PC's reader lets it in wherever the
 * gym's site lives.
 */
class KioskFingerprintReaderTicketTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function the_kiosk_page_brings_a_reader_ticket_signed_with_the_gyms_engine_key(): void
    {
        Carbon::setTestNow('2026-09-27 12:00:00');
        config()->set('kiosk.fingerprint_ws_url', 'ws://127.0.0.1:8765');
        config()->set('services.biometric.api_key', 'platform-key');

        $package = GymPackage::query()->create([
            'code' => 'test-fingerprint-reader-ticket',
            'name' => 'Fingerprint package',
            'description' => 'Fingerprint package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'fingerprint' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'settings' => ['biometric' => ['api_key' => 'gym-pc-key']],
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => ['plus_enabled' => true],
        ]);

        $response = $this->withHeaders(['X-Kiosk-Secret' => (string) $link->secret()])
            ->get('/kiosk/'.$link->token().'/register');

        $response->assertOk();

        $url = (string) $response->viewData('kioskReactPayload')['fingerprintWsUrl'];
        $host = strtolower($response->baseRequest->getHost());
        $expiresAt = Carbon::now()->getTimestamp() + FingerprintReaderUrl::TICKET_LIFETIME_SECONDS;

        $this->assertSame(
            'ws://127.0.0.1:8765?ticket='.FingerprintReaderUrl::ticket('gym-pc-key', $host, $expiresAt),
            $url,
        );
    }
}
