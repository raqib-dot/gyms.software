package com.gymsoftware.kioskwebview;

import org.junit.Test;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertTrue;

public class RelaySettingsTest {

    @Test
    public void buildsUnlockPayloadFromTurnstileDetails() {
        RelaySettings settings = new RelaySettings(
                "http://192.168.1.183:8787/",
                "token",
                "front-kiosk-1",
                "/custom/relay",
                2,
                1500,
                "normally_closed"
        );

        assertEquals("http://192.168.1.183:8787/unlock", settings.unlockEndpoint());
        assertTrue(settings.toUnlockJson().contains("\"topic_prefix\":\"/custom/relay\""));
        assertTrue(settings.toUnlockJson().contains("\"channel\":2"));
        assertTrue(settings.toUnlockJson().contains("\"pulse_ms\":1500"));
        assertTrue(settings.toUnlockJson().contains("\"contact_mode\":\"normally_closed\""));
        assertTrue(settings.toUnlockJson().contains("\"retain\":false"));
    }
}
