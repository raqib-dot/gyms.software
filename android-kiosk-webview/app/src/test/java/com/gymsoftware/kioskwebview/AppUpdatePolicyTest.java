package com.gymsoftware.kioskwebview;

import org.junit.Test;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertNull;
import static org.junit.Assert.assertTrue;

public class AppUpdatePolicyTest {

    private static final long HOUR = 60L * 60L * 1000L;
    private static final long NOW = 1_800_000_000_000L;

    @Test
    public void aTabletThatHasNeverCheckedChecksStraightAway() {
        assertTrue(AppUpdatePolicy.isCheckDue(NOW, 0L));
    }

    @Test
    public void aCheckIsDueSixHoursAfterTheLastOne() {
        assertFalse(AppUpdatePolicy.isCheckDue(NOW, NOW - 5 * HOUR));
        assertTrue(AppUpdatePolicy.isCheckDue(NOW, NOW - 6 * HOUR));
    }

    @Test
    public void aClockCorrectedBackwardsDoesNotStallChecking() {
        assertTrue(AppUpdatePolicy.isCheckDue(NOW, NOW + 48 * HOUR));
    }

    @Test
    public void aFailedCheckComesRoundAgainInHalfAnHour() {
        long recorded = AppUpdatePolicy.lastCheckAfterFailure(NOW);

        assertFalse(AppUpdatePolicy.isCheckDue(NOW + 29 * 60_000L, recorded));
        assertTrue(AppUpdatePolicy.isCheckDue(NOW + 30 * 60_000L, recorded));
    }

    @Test
    public void anUnfinishedDownloadIsRetriedSoonOnlyAFewTimes() {
        for (int failed = 1; failed <= 3; failed++) {
            long recorded = AppUpdatePolicy.lastCheckAfterFailedDownload(NOW, failed);
            assertTrue("attempt " + failed, AppUpdatePolicy.isCheckDue(NOW + 30 * 60_000L, recorded));
        }

        // After that the tablet is on a line that will not carry the build,
        // and goes back to asking every six hours.
        long recorded = AppUpdatePolicy.lastCheckAfterFailedDownload(NOW, 4);
        assertFalse(AppUpdatePolicy.isCheckDue(NOW + 30 * 60_000L, recorded));
        assertTrue(AppUpdatePolicy.isCheckDue(NOW + 6 * HOUR, recorded));
    }

    @Test
    public void onlyAHigherVersionCodeIsNewer() {
        assertTrue(AppUpdatePolicy.isNewer(5, 4));
        assertFalse(AppUpdatePolicy.isNewer(4, 4));
        assertFalse(AppUpdatePolicy.isNewer(3, 4));
    }

    @Test
    public void anUnattendedInstallWaitsForTwoQuietMinutes() {
        assertFalse(AppUpdatePolicy.isIdleEnough(NOW, NOW - 119_000L));
        assertTrue(AppUpdatePolicy.isIdleEnough(NOW, NOW - 120_000L));
    }

    @Test
    public void aBuildIsLeftAloneAfterThreeFailuresButANewerOneIsNot() {
        assertFalse(AppUpdatePolicy.shouldSkipVersion(5, 5, 2));
        assertTrue(AppUpdatePolicy.shouldSkipVersion(5, 5, 3));
        assertFalse(AppUpdatePolicy.shouldSkipVersion(6, 5, 3));
    }

    @Test
    public void theOriginIsTakenFromAStoredKioskAddress() {
        assertEquals(
                "https://ironparadise.gyms.software",
                AppUpdatePolicy.originOf("https://ironparadise.gyms.software/kiosk/AB12CD/pos?secret=s3cr3t")
        );
        assertEquals("http://192.168.1.183:8010", AppUpdatePolicy.originOf("http://192.168.1.183:8010/pos"));
        assertEquals("https://gym.example", AppUpdatePolicy.originOf("https://gym.example"));
        assertEquals("https://gym.example", AppUpdatePolicy.originOf("https://gym.example?secret=x"));
    }

    @Test
    public void somethingThatIsNotAnAddressHasNoOrigin() {
        assertNull(AppUpdatePolicy.originOf(null));
        assertNull(AppUpdatePolicy.originOf(""));
        assertNull(AppUpdatePolicy.originOf("AB12CD"));
        assertNull(AppUpdatePolicy.originOf("https://"));
    }

    @Test
    public void thePathLeavesOutTheSecret() {
        assertEquals(
                "/kiosk/AB12CD/pos",
                AppUpdatePolicy.pathOf("https://ironparadise.gyms.software/kiosk/AB12CD/pos?secret=s3cr3t#top")
        );
        assertEquals("", AppUpdatePolicy.pathOf("https://gym.example"));
    }

    @Test
    public void theSecretNeverGoesInTheAddress() {
        String check = AppUpdatePolicy.checkUrl("https://gym.example", "check_in", 4);
        String download = AppUpdatePolicy.downloadUrl("https://gym.example", "0b8f2c1e-7a55-4d0e-9a41-6f0c1f2e3d4c");

        assertEquals("https://gym.example/api/kiosk-app/update?type=check_in&version_code=4", check);
        assertEquals(
                "https://gym.example/api/kiosk-app/update/0b8f2c1e-7a55-4d0e-9a41-6f0c1f2e3d4c/download",
                download
        );
        assertFalse(check.contains("secret"));
        assertFalse(download.contains("secret"));
    }

    @Test
    public void aReleaseIdCannotSteerTheDownloadSomewhereElse() {
        String download = AppUpdatePolicy.downloadUrl("https://gym.example", "../../evil?x=");

        assertTrue(download.startsWith("https://gym.example/api/kiosk-app/update/"));
        assertFalse(download.contains("../"));
        assertFalse(download.contains("?"));
    }

    @Test
    public void aDownloadMustMatchThePublishedHash() {
        assertTrue(AppUpdatePolicy.hashMatches("ABCDEF01", "abcdef01"));
        assertFalse(AppUpdatePolicy.hashMatches("abcdef01", "abcdef02"));
        assertFalse(AppUpdatePolicy.hashMatches("abcdef01", null));
    }

    @Test
    public void withNoPublishedHashTheCheckIsLeftToAndroid() {
        assertTrue(AppUpdatePolicy.hashMatches("", "abcdef01"));
        assertTrue(AppUpdatePolicy.hashMatches(null, "abcdef01"));
    }
}
