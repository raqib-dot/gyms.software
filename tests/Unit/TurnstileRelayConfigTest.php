<?php

namespace Tests\Unit;

use App\Support\Settings\TurnstileRelayConfig;
use Tests\TestCase;

/**
 * The relay gateway token has no made-up default.
 *
 * "change-me" used to be filled in for a gym that had not set a token. It
 * matched the kiosk-service example .env, so unlocks worked and nobody
 * changed it, and anyone on the gym's network could open the turnstile with
 * it. The gateway now refuses that value.
 */
class TurnstileRelayConfigTest extends TestCase
{
    public function test_a_gym_without_a_token_gets_an_empty_one_not_the_example_value(): void
    {
        config()->set('turnstile.relay.gateway_token', null);
        $relay = new TurnstileRelayConfig;

        $this->assertSame('', $relay->defaults()['relay_gateway_token']);
        $this->assertSame('', $relay->normalize([])['relay_gateway_token']);
        $this->assertSame('', $relay->settingsFor(null)['relay_gateway_token']);
    }

    public function test_a_token_set_on_the_server_or_saved_by_the_gym_is_kept(): void
    {
        config()->set('turnstile.relay.gateway_token', 'server-wide-token-0123456789');
        $relay = new TurnstileRelayConfig;

        $this->assertSame('server-wide-token-0123456789', $relay->defaults()['relay_gateway_token']);
        $this->assertSame('saved-by-gym-0123456789', $relay->normalize(['relay_gateway_token' => 'saved-by-gym-0123456789'])['relay_gateway_token']);
    }
}
