<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Support\Kiosk\FingerprintReaderUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The fingerprint reader on the gym PC only answers pages it trusts. It used
 * to trust whichever site connected first, so when Flex Fitness moved to its
 * own domain on 2026-09-21 the reader turned the gym's own pages away. Pages
 * now bring a ticket for the host they were served from, signed with the
 * engine API key the PC shares, so a new address works straight away.
 */
class FingerprintReaderUrlTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_ticket_is_the_one_the_gym_pc_checks(): void
    {
        // The same values as the kiosk-service test "the reader accepts the ticket
        // Laravel makes for the same key, host and expiry".
        $this->assertSame(
            'v1.1790000000.l5xkQcZPIkFA_MZa6gZHoEpTK0pQN1bSlgwAjcer5n8',
            FingerprintReaderUrl::ticket('pc-engine-key-7f3a9c', 'flexfitnessgym.example', 1790000000),
        );
    }

    public function test_the_reader_address_carries_a_ticket_for_the_host_the_page_came_from(): void
    {
        Carbon::setTestNow('2026-09-27 12:00:00');
        config()->set('kiosk.fingerprint_ws_url', 'ws://127.0.0.1:8765');
        config()->set('services.biometric.api_key', 'pc-engine-key-7f3a9c');

        $url = FingerprintReaderUrl::for(Request::create('https://FlexFitnessGym.example/kiosk/abc'), null);

        $expiresAt = Carbon::now()->getTimestamp() + FingerprintReaderUrl::TICKET_LIFETIME_SECONDS;
        $this->assertSame(
            'ws://127.0.0.1:8765?ticket='.FingerprintReaderUrl::ticket('pc-engine-key-7f3a9c', 'flexfitnessgym.example', $expiresAt),
            $url,
        );

        // After a domain change the same page asks from the new host and gets a ticket for it.
        $moved = FingerprintReaderUrl::for(Request::create('https://flexfitness.gym.example/kiosk/abc'), null);
        $this->assertStringContainsString(
            FingerprintReaderUrl::ticket('pc-engine-key-7f3a9c', 'flexfitness.gym.example', $expiresAt),
            $moved,
        );
    }

    public function test_the_gyms_own_engine_key_signs_the_ticket(): void
    {
        Carbon::setTestNow('2026-09-27 12:00:00');
        config()->set('kiosk.fingerprint_ws_url', 'ws://127.0.0.1:8765/?v=2');
        config()->set('services.biometric.api_key', 'platform-key');

        $gym = new Gym;
        $gym->settings = ['biometric' => ['api_key' => ' gym-pc-key ']];

        $expiresAt = Carbon::now()->getTimestamp() + FingerprintReaderUrl::TICKET_LIFETIME_SECONDS;
        $this->assertSame(
            'ws://127.0.0.1:8765/?v=2&ticket='.FingerprintReaderUrl::ticket('gym-pc-key', 'ironparadise.gym.example', $expiresAt),
            FingerprintReaderUrl::for(Request::create('https://ironparadise.gym.example/members/5/edit'), $gym),
        );
    }

    public function test_no_ticket_without_a_real_engine_key(): void
    {
        config()->set('kiosk.fingerprint_ws_url', 'ws://127.0.0.1:8765');
        $request = Request::create('https://flexfitnessgym.example/kiosk/abc');

        foreach ([null, '', 'change-me', 'CHANGEME'] as $key) {
            config()->set('services.biometric.api_key', $key);
            $this->assertSame('ws://127.0.0.1:8765', FingerprintReaderUrl::for($request, null), var_export($key, true));
        }

        config()->set('services.biometric.api_key', 'pc-engine-key-7f3a9c');
        config()->set('kiosk.fingerprint_ws_url', '');
        $this->assertSame('', FingerprintReaderUrl::for($request, null));
    }
}
