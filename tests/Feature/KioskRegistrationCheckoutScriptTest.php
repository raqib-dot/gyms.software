<?php

namespace Tests\Feature;

use Tests\TestCase;

class KioskRegistrationCheckoutScriptTest extends TestCase
{
    public function test_registration_checkout_uses_safe_json_helper_for_payment_session_request(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);

        // requestJson() is the kiosk's one JSON entry point: it raises the
        // server's message instead of throwing on a non-JSON body, so a payment
        // session failure reaches the member as text rather than a dead screen.
        $this->assertStringContainsString("requestJson(payload, '/register/member/payment-session'", $source);
        $this->assertStringNotContainsString(
            'fetch(`${kioskApiBase}/register/member/payment-session`',
            $source
        );
    }
}
