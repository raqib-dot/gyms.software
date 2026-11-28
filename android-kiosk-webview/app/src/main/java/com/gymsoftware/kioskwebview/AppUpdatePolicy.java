package com.gymsoftware.kioskwebview;

import java.io.UnsupportedEncodingException;
import java.net.URLEncoder;
import java.util.Locale;

/**
 * The decisions the self-updater makes, kept free of Android so they can be
 * tested on a desk: when to ask, what counts as newer, which address to ask,
 * and when to stop retrying a build that will not install.
 */
public final class AppUpdatePolicy {

    /** How often a running kiosk asks whether there is a newer build. */
    public static final long CHECK_INTERVAL_MS = 6L * 60L * 60L * 1000L;

    /** A check that could not reach the gym's site is tried again this soon. */
    public static final long RETRY_AFTER_FAILED_CHECK_MS = 30L * 60L * 1000L;

    /** Let the kiosk page load before the first check competes with it. */
    public static final long FIRST_CHECK_DELAY_MS = 30_000L;

    /** How often the running app looks at the clock to see if a check is due. */
    public static final long TICK_MS = 15L * 60L * 1000L;

    /**
     * An install nobody is asked about only starts once the screen has gone
     * untouched this long, so it never lands in the middle of a sign-in or a sale.
     */
    public static final long IDLE_BEFORE_UNATTENDED_INSTALL_MS = 2L * 60L * 1000L;

    /** How many unfinished downloads in a row are retried soon rather than at the next ordinary check. */
    public static final int QUICK_DOWNLOAD_RETRIES = 3;

    /** A build that fails this many times is left alone until a newer one is published. */
    public static final int MAX_FAILURES_PER_VERSION = 3;

    private AppUpdatePolicy() {}

    public static boolean isCheckDue(long nowMs, long lastCheckMs) {
        if (lastCheckMs <= 0L) {
            return true;
        }

        // A tablet whose clock was corrected backwards would otherwise wait
        // out the whole difference before checking again.
        if (nowMs < lastCheckMs) {
            return true;
        }

        return nowMs - lastCheckMs >= CHECK_INTERVAL_MS;
    }

    /**
     * The "last checked" time to record after a check that failed, so the next
     * one comes round in half an hour rather than six.
     */
    public static long lastCheckAfterFailure(long nowMs) {
        return nowMs - CHECK_INTERVAL_MS + RETRY_AFTER_FAILED_CHECK_MS;
    }

    /**
     * When to look again after a download that did not finish.
     *
     * The first few are retried in half an hour: a dropped connection usually
     * mends itself. A tablet that still cannot finish after that is on a line
     * that will not carry the build, and asking its gym's site for the whole
     * file forty-eight times a day would only make that line worse — so it
     * falls back to the ordinary interval.
     */
    public static long lastCheckAfterFailedDownload(long nowMs, int failedDownloadsInARow) {
        return failedDownloadsInARow <= QUICK_DOWNLOAD_RETRIES ? lastCheckAfterFailure(nowMs) : nowMs;
    }

    public static boolean isNewer(long offeredVersionCode, long installedVersionCode) {
        return offeredVersionCode > installedVersionCode;
    }

    public static boolean isIdleEnough(long nowMs, long lastTouchMs) {
        return nowMs - lastTouchMs >= IDLE_BEFORE_UNATTENDED_INSTALL_MS;
    }

    public static boolean shouldSkipVersion(long offeredVersionCode, long failedVersionCode, int failures) {
        return offeredVersionCode == failedVersionCode && failures >= MAX_FAILURES_PER_VERSION;
    }

    /**
     * scheme://host[:port] of a stored kiosk address, or null when it is not
     * one. Parsed by hand: a stored address carries ?secret=, and java.net.URI
     * refuses characters a secret pasted in by hand could contain.
     */
    public static String originOf(String url) {
        if (url == null) {
            return null;
        }

        String value = url.trim();
        String lower = value.toLowerCase(Locale.US);
        if (!lower.startsWith("http://") && !lower.startsWith("https://")) {
            return null;
        }

        int authorityStart = value.indexOf("://") + 3;
        int end = value.length();
        for (char stop : new char[]{'/', '?', '#'}) {
            int at = value.indexOf(stop, authorityStart);
            if (at >= 0 && at < end) {
                end = at;
            }
        }

        return end > authorityStart ? value.substring(0, end) : null;
    }

    /** The path of a stored address, without its query or fragment. Empty when there is none. */
    public static String pathOf(String url) {
        String origin = originOf(url);
        if (origin == null) {
            return "";
        }

        String rest = url.trim().substring(origin.length());
        for (char stop : new char[]{'?', '#'}) {
            int at = rest.indexOf(stop);
            if (at >= 0) {
                rest = rest.substring(0, at);
            }
        }

        return rest;
    }

    public static String checkUrl(String origin, String kioskType, long installedVersionCode) {
        return origin + "/api/kiosk-app/update?type=" + encode(kioskType)
                + "&version_code=" + installedVersionCode;
    }

    /**
     * Built here from the release id rather than taken from the server's
     * answer, so the secret is only ever sent to the address this tablet was
     * linked to — whatever a proxy in between makes the server think its own
     * address is.
     */
    public static String downloadUrl(String origin, String releaseUuid) {
        return origin + "/api/kiosk-app/update/" + encode(releaseUuid) + "/download";
    }

    /** True when there is no hash to compare, which leaves the check to Android's signature test. */
    public static boolean hashMatches(String expectedSha256, String actualSha256) {
        String expected = expectedSha256 == null ? "" : expectedSha256.trim();
        if (expected.isEmpty()) {
            return true;
        }

        return actualSha256 != null && expected.equalsIgnoreCase(actualSha256.trim());
    }

    private static String encode(String value) {
        try {
            return URLEncoder.encode(value == null ? "" : value.trim(), "UTF-8");
        } catch (UnsupportedEncodingException e) {
            return "";
        }
    }
}
