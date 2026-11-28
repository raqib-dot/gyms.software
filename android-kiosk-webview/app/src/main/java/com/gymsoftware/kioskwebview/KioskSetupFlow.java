package com.gymsoftware.kioskwebview;

import java.util.Collections;
import java.util.Map;

public final class KioskSetupFlow {

    private KioskSetupFlow() {}

    public static UrlScanAction afterUrlQrScan(String secretFromUrl) {
        boolean hasEmbeddedSecret = secretFromUrl != null && !secretFromUrl.trim().isEmpty();
        return new UrlScanAction(
                false,
                !hasEmbeddedSecret,
                false
        );
    }

    /**
     * The address this app should open, given the one it has stored.
     *
     * A POS tablet linked before the till moved holds a kiosk page on a token
     * (/kiosk/&lt;token&gt;/pos). This build opens the till on the gym's own address
     * instead (kiosk_entry_path, /pos), and an app update does not re-issue
     * the stored address — so without this the tablet would keep the old page
     * until somebody linked it again with a new three-word key. Same gym, same
     * host: only the path changes.
     *
     * Every other flavor has no entry path and gets its address back untouched.
     */
    public static String entryUrlForStoredUrl(String storedUrl, String entryPath) {
        String path = entryPath == null ? "" : entryPath.trim();
        if (storedUrl == null || path.isEmpty()) {
            return storedUrl;
        }

        String origin = AppUpdatePolicy.originOf(storedUrl);
        if (origin == null || !AppUpdatePolicy.pathOf(storedUrl).contains("/kiosk/")) {
            return storedUrl;
        }

        return origin + (path.startsWith("/") ? path : "/" + path);
    }

    /**
     * What to send along when opening the till, so the tablet is signed in.
     *
     * The till at /pos is a staff page. A tablet has no staff password, but it
     * holds the secret of the POS licence it was linked with, and the site
     * signs a tablet in on that. It goes in a header, never in the address,
     * and only with the till: a kiosk page on a token already reads the secret
     * its own way, and every other flavor has no entry path at all.
     */
    public static Map<String, String> tillSignInHeaders(String url, String secret, String entryPath) {
        String path = entryPath == null ? "" : entryPath.trim();
        String value = secret == null ? "" : secret.trim();
        if (url == null || path.isEmpty() || value.isEmpty()) {
            return Collections.emptyMap();
        }

        if (AppUpdatePolicy.originOf(url) == null || AppUpdatePolicy.pathOf(url).contains("/kiosk/")) {
            return Collections.emptyMap();
        }

        return Collections.singletonMap("X-Kiosk-Secret", value);
    }

    public static final class UrlScanAction {
        private final boolean canAutoConnect;
        private final boolean clearExistingSecret;
        private final boolean startSecretScan;

        private UrlScanAction(boolean canAutoConnect, boolean clearExistingSecret, boolean startSecretScan) {
            this.canAutoConnect = canAutoConnect;
            this.clearExistingSecret = clearExistingSecret;
            this.startSecretScan = startSecretScan;
        }

        public boolean canAutoConnect() {
            return canAutoConnect;
        }

        public boolean shouldClearExistingSecret() {
            return clearExistingSecret;
        }

        public boolean shouldStartSecretScan() {
            return startSecretScan;
        }
    }
}
