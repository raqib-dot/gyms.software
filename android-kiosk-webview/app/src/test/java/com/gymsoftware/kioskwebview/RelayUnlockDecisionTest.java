package com.gymsoftware.kioskwebview;

import org.junit.Test;

import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;

public class RelayUnlockDecisionTest {

    @Test
    public void triggersForSuccessfulPinCheckIn() {
        assertTrue(RelayUnlockDecision.shouldTrigger(
                "https://flex-fitness.gyms.software/api/kiosk/K9XYITJRVW/check-in/pin",
                "POST",
                200,
                "{\"success\":true,\"member\":{\"name\":\"A\"}}"
        ));
    }

    @Test
    public void triggersForSuccessfulFingerprintCheckIn() {
        assertTrue(RelayUnlockDecision.shouldTrigger(
                "/api/kiosk/K9XYITJRVW/check-in/fingerprint",
                "POST",
                200,
                "{\"success\": true, \"turnstile_unlock\": {\"requested\": true}}"
        ));
    }

    @Test
    public void ignoresFailedPinCheckIn() {
        assertFalse(RelayUnlockDecision.shouldTrigger(
                "/api/kiosk/K9XYITJRVW/check-in/pin",
                "POST",
                422,
                "{\"success\":false,\"message\":\"Denied\"}"
        ));
    }

    @Test
    public void onlyUsesTopLevelSuccessFlag() {
        assertFalse(RelayUnlockDecision.shouldTrigger(
                "/api/kiosk/K9XYITJRVW/check-in/pin",
                "POST",
                200,
                "{\"success\":false,\"turnstile_unlock\":{\"success\":true}}"
        ));
    }

    @Test
    public void ignoresQrAndOtherKioskRequests() {
        assertFalse(RelayUnlockDecision.shouldTrigger(
                "/api/kiosk/K9XYITJRVW/check-in/qr",
                "POST",
                200,
                "{\"success\":true}"
        ));

        assertFalse(RelayUnlockDecision.shouldTrigger(
                "/api/kiosk/K9XYITJRVW/checkout/pin",
                "POST",
                200,
                "{\"success\":true}"
        ));
    }
}
