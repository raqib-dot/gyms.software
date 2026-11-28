package com.gymsoftware.kioskwebview;

import android.util.Log;
import android.webkit.JavascriptInterface;

public final class KioskRelayBridge {

    private static final String TAG = "KioskRelayBridge";
    private static final long DUPLICATE_WINDOW_MS = 1500L;

    private final RelaySettings settings;
    private final RelayGatewayClient client;

    private String lastSignature = "";
    private long lastUnlockAtMs = 0L;

    public KioskRelayBridge(RelaySettings settings, RelayGatewayClient client) {
        this.settings = settings;
        this.client = client;
    }

    @JavascriptInterface
    public void onKioskResponse(String requestUrl, String method, int statusCode, String responseBody) {
        if (!RelayUnlockDecision.shouldTrigger(requestUrl, method, statusCode, responseBody)) {
            return;
        }

        if (isDuplicate(requestUrl, responseBody)) {
            Log.i(TAG, "Duplicate kiosk unlock response ignored.");
            return;
        }

        Log.i(TAG, "Successful kiosk check-in detected; pulsing relay gateway.");
        client.unlockAsync(settings);
    }

    private synchronized boolean isDuplicate(String requestUrl, String responseBody) {
        long now = System.currentTimeMillis();
        String signature = String.valueOf(requestUrl) + "|" + String.valueOf(responseBody).hashCode();

        if (signature.equals(lastSignature) && now - lastUnlockAtMs < DUPLICATE_WINDOW_MS) {
            return true;
        }

        lastSignature = signature;
        lastUnlockAtMs = now;
        return false;
    }
}
