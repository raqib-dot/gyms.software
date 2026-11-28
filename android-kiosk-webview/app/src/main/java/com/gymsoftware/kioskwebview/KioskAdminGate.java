package com.gymsoftware.kioskwebview;

/**
 * The hidden way into a tablet's admin menu, and the rule for when a signed-out
 * till sends the tablet back to pairing. No Android types, so both are tested
 * on the JVM.
 *
 * The admin menu opens after eight quick taps in the bottom-right corner. Taps
 * still reach the page underneath, so the corner has to be somewhere a member
 * is not tapping eight times in a row; a tap anywhere else, or a pause longer
 * than {@link #MAX_GAP_MS}, starts the count again.
 */
public final class KioskAdminGate {

    public static final int TAPS_NEEDED = 8;

    public static final long MAX_GAP_MS = 1_500L;

    private int count = 0;
    private long lastTapAt = 0L;

    /**
     * Count one tap. True on the tap that completes the sequence, after which
     * the count starts again from nothing.
     */
    public boolean onTap(float x, float y, int width, int height, float cornerSize, long now) {
        boolean inCorner = width > 0 && height > 0
                && x >= width - cornerSize
                && y >= height - cornerSize;

        if (!inCorner) {
            count = 0;
            return false;
        }

        if (count > 0 && now - lastTapAt > MAX_GAP_MS) {
            count = 0;
        }

        count++;
        lastTapAt = now;

        if (count >= TAPS_NEEDED) {
            count = 0;
            return true;
        }

        return false;
    }

    /**
     * Whether a request is somebody signing out of the gym's site on this
     * tablet: a POST to /logout on the address the tablet is linked to.
     *
     * On the till that is the cashier pressing Sign out. The site would then
     * show its staff sign-in page, which a tablet on the counter has no use
     * for, so the app takes that as the tablet being signed out and goes back
     * to the three-word pairing screen instead.
     */
    public static boolean isSignOut(String method, String url, String linkedUrl) {
        if (method == null || !"POST".equalsIgnoreCase(method.trim())) {
            return false;
        }

        if (!isOwnSite(url, linkedUrl)) {
            return false;
        }

        String path = AppUpdatePolicy.pathOf(url);
        while (path.length() > 1 && path.endsWith("/")) {
            path = path.substring(0, path.length() - 1);
        }

        return "/logout".equals(path);
    }

    /**
     * Whether an address is on the gym's own site: the same origin as the
     * address the tablet is linked to.
     *
     * The page may ask the app to sign the tablet out (window.GymKioskApp),
     * and only the gym's own page gets a say. Anything the site embeds from
     * elsewhere, a payment form say, shares the bridge but not the origin.
     */
    public static boolean isOwnSite(String url, String linkedUrl) {
        String origin = AppUpdatePolicy.originOf(url);
        String linkedOrigin = AppUpdatePolicy.originOf(linkedUrl);

        return origin != null && origin.equalsIgnoreCase(linkedOrigin);
    }
}
