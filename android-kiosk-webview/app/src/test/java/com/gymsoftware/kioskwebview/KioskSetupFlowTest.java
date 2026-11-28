package com.gymsoftware.kioskwebview;

import org.junit.Test;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertNull;
import static org.junit.Assert.assertTrue;

public class KioskSetupFlowTest {

    @Test
    public void linkQrWithoutEmbeddedSecretOnlyFillsUrl() {
        KioskSetupFlow.UrlScanAction action = KioskSetupFlow.afterUrlQrScan("");

        assertFalse(action.canAutoConnect());
        assertTrue(action.shouldClearExistingSecret());
        assertFalse(action.shouldStartSecretScan());
    }

    @Test
    public void linkQrWithEmbeddedSecretStillWaitsForConnectButton() {
        KioskSetupFlow.UrlScanAction action = KioskSetupFlow.afterUrlQrScan("secret-token");

        assertFalse(action.canAutoConnect());
        assertFalse(action.shouldClearExistingSecret());
        assertFalse(action.shouldStartSecretScan());
    }

    @Test
    public void aTillLinkedBeforeTheMoveOpensTheNewTillWithoutBeingLinkedAgain() {
        assertEquals(
                "https://ironparadise.gyms.software/pos",
                KioskSetupFlow.entryUrlForStoredUrl(
                        "https://ironparadise.gyms.software/kiosk/AB12CD/pos?secret=s3cr3t",
                        "/pos"
                )
        );
        assertEquals(
                "http://192.168.1.183:8010/pos",
                KioskSetupFlow.entryUrlForStoredUrl("http://192.168.1.183:8010/kiosk/AB12CD/pos", "pos")
        );
    }

    @Test
    public void aTillAlreadyOnTheNewAddressIsLeftAlone() {
        assertEquals(
                "https://ironparadise.gyms.software/pos",
                KioskSetupFlow.entryUrlForStoredUrl("https://ironparadise.gyms.software/pos", "/pos")
        );
    }

    @Test
    public void aKioskFlavorKeepsItsTokenAddress() {
        String stored = "https://ironparadise.gyms.software/kiosk/AB12CD?secret=s3cr3t";

        assertEquals(stored, KioskSetupFlow.entryUrlForStoredUrl(stored, ""));
        assertEquals(stored, KioskSetupFlow.entryUrlForStoredUrl(stored, null));
    }

    @Test
    public void theTillIsOpenedWithTheLicenceSecretInAHeader() {
        assertEquals(
                java.util.Collections.singletonMap("X-Kiosk-Secret", "s3cr3t"),
                KioskSetupFlow.tillSignInHeaders("https://ironparadise.gyms.software/pos", " s3cr3t ", "/pos")
        );
    }

    @Test
    public void nothingElseIsSentTheSecretInAHeader() {
        // A kiosk page on a token reads the secret its own way.
        assertTrue(KioskSetupFlow.tillSignInHeaders(
                "https://ironparadise.gyms.software/kiosk/AB12CD/pos", "s3cr3t", "/pos").isEmpty());
        // Every other flavor has no entry path.
        assertTrue(KioskSetupFlow.tillSignInHeaders(
                "https://ironparadise.gyms.software/kiosk/AB12CD", "s3cr3t", "").isEmpty());
        // A till linked by hand without a secret has nothing to send.
        assertTrue(KioskSetupFlow.tillSignInHeaders("https://ironparadise.gyms.software/pos", "", "/pos").isEmpty());
        assertTrue(KioskSetupFlow.tillSignInHeaders(null, "s3cr3t", "/pos").isEmpty());
    }

    @Test
    public void anUnlinkedTabletHasNothingToMove() {
        assertNull(KioskSetupFlow.entryUrlForStoredUrl(null, "/pos"));
        assertEquals("", KioskSetupFlow.entryUrlForStoredUrl("", "/pos"));
    }
}
