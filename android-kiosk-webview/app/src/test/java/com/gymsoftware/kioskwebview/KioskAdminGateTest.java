package com.gymsoftware.kioskwebview;

import org.junit.Test;

import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;

public class KioskAdminGateTest {

    private static final int W = 1280;
    private static final int H = 800;
    private static final float CORNER = 150f;

    @Test
    public void eightQuickTapsInTheCornerOpenTheMenu() {
        KioskAdminGate gate = new KioskAdminGate();
        long now = 10_000L;

        for (int i = 1; i < KioskAdminGate.TAPS_NEEDED; i++) {
            assertFalse(gate.onTap(1250, 780, W, H, CORNER, now));
            now += 300;
        }

        assertTrue(gate.onTap(1250, 780, W, H, CORNER, now));
    }

    @Test
    public void theCountStartsAgainAfterItOpens() {
        KioskAdminGate gate = new KioskAdminGate();
        long now = 0L;
        for (int i = 0; i < KioskAdminGate.TAPS_NEEDED; i++) {
            gate.onTap(1250, 780, W, H, CORNER, now += 200);
        }

        assertFalse(gate.onTap(1250, 780, W, H, CORNER, now + 200));
    }

    @Test
    public void aTapElsewhereStartsTheCountAgain() {
        KioskAdminGate gate = new KioskAdminGate();
        long now = 0L;
        for (int i = 0; i < 7; i++) {
            gate.onTap(1250, 780, W, H, CORNER, now += 200);
        }

        assertFalse(gate.onTap(640, 400, W, H, CORNER, now += 200));
        assertFalse(gate.onTap(1250, 780, W, H, CORNER, now + 200));
    }

    @Test
    public void aLongPauseStartsTheCountAgain() {
        KioskAdminGate gate = new KioskAdminGate();
        long now = 0L;
        for (int i = 0; i < 7; i++) {
            gate.onTap(1250, 780, W, H, CORNER, now += 200);
        }

        assertFalse(gate.onTap(1250, 780, W, H, CORNER, now + KioskAdminGate.MAX_GAP_MS + 1));
    }

    @Test
    public void otherCornersDoNotCount() {
        KioskAdminGate gate = new KioskAdminGate();
        long now = 0L;
        boolean opened = false;
        for (int i = 0; i < 8; i++) {
            opened |= gate.onTap(20, 780, W, H, CORNER, now += 200);
            opened |= gate.onTap(1250, 20, W, H, CORNER, now += 200);
        }

        assertFalse(opened);
    }

    @Test
    public void aPostToLogoutOnTheLinkedSiteIsASignOut() {
        String linked = "https://ironparadise.gyms.software/pos";

        assertTrue(KioskAdminGate.isSignOut("POST", "https://ironparadise.gyms.software/logout", linked));
        assertTrue(KioskAdminGate.isSignOut("post", "https://ironparadise.gyms.software/logout/", linked));
    }

    @Test
    public void anythingElseIsNotASignOut() {
        String linked = "https://ironparadise.gyms.software/pos";

        assertFalse(KioskAdminGate.isSignOut("GET", "https://ironparadise.gyms.software/logout", linked));
        assertFalse(KioskAdminGate.isSignOut("POST", "https://ironparadise.gyms.software/pos/sales", linked));
        assertFalse(KioskAdminGate.isSignOut("POST", "https://elsewhere.example/logout", linked));
        assertFalse(KioskAdminGate.isSignOut("POST", "https://ironparadise.gyms.software/logout", null));
        assertFalse(KioskAdminGate.isSignOut(null, "https://ironparadise.gyms.software/logout", linked));
    }

    @Test
    public void onlyTheGymsOwnPageMayAskForASignOut() {
        String linked = "https://ironparadise.gyms.software/pos";

        assertTrue(KioskAdminGate.isOwnSite("https://ironparadise.gyms.software/pos", linked));
        assertTrue(KioskAdminGate.isOwnSite("HTTPS://IronParadise.gyms.software/pos?open=products", linked));
        assertFalse(KioskAdminGate.isOwnSite("https://checkout.stripe.com/pay", linked));
        assertFalse(KioskAdminGate.isOwnSite("http://ironparadise.gyms.software/pos", linked));
        assertFalse(KioskAdminGate.isOwnSite("about:blank", linked));
        assertFalse(KioskAdminGate.isOwnSite(null, linked));
        assertFalse(KioskAdminGate.isOwnSite("https://ironparadise.gyms.software/pos", null));
    }
}
