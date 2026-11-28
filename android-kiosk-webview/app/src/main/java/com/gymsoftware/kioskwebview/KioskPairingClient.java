package com.gymsoftware.kioskwebview;

import android.content.Context;
import android.content.pm.PackageInfo;
import android.os.Build;
import android.text.TextUtils;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONException;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;

/**
 * Talks to the platform (gyms.software) while this kiosk is being set up:
 * asks for a three-word pairing key, then polls until a gym has linked it
 * from its Terminals page and hands back the kiosk URL, secret and relay.
 */
public final class KioskPairingClient {

    public static final String DEFAULT_SERVER_URL = "https://gyms.software";

    private static final int CONNECT_TIMEOUT_MS = 10_000;
    private static final int READ_TIMEOUT_MS = 15_000;

    private final String serverUrl;

    public KioskPairingClient(@NonNull String serverUrl) {
        this.serverUrl = normalizeServerUrl(serverUrl);
    }

    public static String normalizeServerUrl(@Nullable String value) {
        String url = value == null ? "" : value.trim();
        if (url.isEmpty()) {
            url = DEFAULT_SERVER_URL;
        }
        if (!url.startsWith("http://") && !url.startsWith("https://")) {
            url = "https://" + url;
        }
        while (url.endsWith("/")) {
            url = url.substring(0, url.length() - 1);
        }
        return url;
    }

    public String getServerUrl() {
        return serverUrl;
    }

    /** The key the platform allocated to this kiosk, plus what it needs to poll. */
    public static final class StartedPairing {
        public final String code;
        public final String display;
        public final String pollToken;
        public final int pollIntervalSeconds;
        public final String expiresAt;

        StartedPairing(String code, String display, String pollToken, int pollIntervalSeconds, String expiresAt) {
            this.code = code;
            this.display = display;
            this.pollToken = pollToken;
            this.pollIntervalSeconds = pollIntervalSeconds;
            this.expiresAt = expiresAt;
        }
    }

    /** One poll answer: pending, claimed (with credentials), expired or not found. */
    public static final class PollResult {
        public final String status;
        @Nullable public final String url;
        @Nullable public final String secret;
        @Nullable public final String gymName;
        @Nullable public final JSONObject relay;

        PollResult(String status, @Nullable String url, @Nullable String secret, @Nullable String gymName, @Nullable JSONObject relay) {
            this.status = status;
            this.url = url;
            this.secret = secret;
            this.gymName = gymName;
            this.relay = relay;
        }

        public boolean isClaimed() {
            return "claimed".equals(status) && !TextUtils.isEmpty(url) && !TextUtils.isEmpty(secret);
        }

        public boolean isExpired() {
            return "expired".equals(status) || "not_found".equals(status);
        }
    }

    public StartedPairing start(@NonNull Context context, @NonNull String kioskType) throws IOException, JSONException {
        JSONObject body = new JSONObject();
        body.put("kiosk_type", kioskType);
        body.put("device", deviceInfo(context));

        JSONObject json = request("POST", serverUrl + "/api/kiosk/pairing", body.toString());
        String code = json.optString("code", "");
        String pollToken = json.optString("poll_token", "");
        if (code.isEmpty() || pollToken.isEmpty()) {
            throw new IOException("Pairing server did not return a key");
        }

        return new StartedPairing(
                code,
                json.optString("display", code.replace('-', ' ')),
                pollToken,
                Math.max(2, json.optInt("poll_interval_seconds", 3)),
                json.optString("expires_at", "")
        );
    }

    public PollResult poll(@NonNull String code, @NonNull String pollToken) throws IOException, JSONException {
        JSONObject json;
        try {
            json = request("GET", serverUrl + "/api/kiosk/pairing/" + code + "?poll_token=" + pollToken, null);
        } catch (HttpStatusException e) {
            if (e.status == 404) {
                return new PollResult("not_found", null, null, null, null);
            }
            throw e;
        }

        String status = json.optString("status", "pending");
        JSONObject kiosk = json.optJSONObject("kiosk");
        if (kiosk == null) {
            return new PollResult(status, null, null, null, null);
        }

        return new PollResult(
                status,
                kiosk.optString("url", null),
                kiosk.optString("secret", null),
                kiosk.optString("gym_name", null),
                kiosk.optJSONObject("relay")
        );
    }

    private static JSONObject deviceInfo(Context context) throws JSONException {
        JSONObject device = new JSONObject();
        device.put("model", Build.MODEL);
        device.put("manufacturer", Build.MANUFACTURER);
        device.put("android_version", Build.VERSION.RELEASE);
        device.put("app_id", context.getPackageName());
        try {
            PackageInfo info = context.getPackageManager().getPackageInfo(context.getPackageName(), 0);
            device.put("app_version", info.versionName);
        } catch (Exception ignored) {
            // Version is informational only.
        }
        return device;
    }

    private static JSONObject request(String method, String url, @Nullable String jsonBody) throws IOException, JSONException {
        HttpURLConnection connection = (HttpURLConnection) new URL(url).openConnection();
        try {
            connection.setRequestMethod(method);
            connection.setConnectTimeout(CONNECT_TIMEOUT_MS);
            connection.setReadTimeout(READ_TIMEOUT_MS);
            connection.setRequestProperty("Accept", "application/json");
            connection.setRequestProperty("User-Agent", "GymSoftwareKiosk/1.0 (Android " + Build.VERSION.RELEASE + ")");
            if (jsonBody != null) {
                connection.setDoOutput(true);
                connection.setRequestProperty("Content-Type", "application/json");
                byte[] bytes = jsonBody.getBytes(StandardCharsets.UTF_8);
                connection.setFixedLengthStreamingMode(bytes.length);
                try (OutputStream out = connection.getOutputStream()) {
                    out.write(bytes);
                }
            }

            int status = connection.getResponseCode();
            InputStream stream = status >= 400 ? connection.getErrorStream() : connection.getInputStream();
            String text = stream == null ? "" : readAll(stream);
            if (status >= 400) {
                throw new HttpStatusException(status, text);
            }
            return text.isEmpty() ? new JSONObject() : new JSONObject(text);
        } finally {
            connection.disconnect();
        }
    }

    private static String readAll(InputStream stream) throws IOException {
        ByteArrayOutputStream buffer = new ByteArrayOutputStream();
        byte[] chunk = new byte[4096];
        int read;
        while ((read = stream.read(chunk)) != -1) {
            buffer.write(chunk, 0, read);
        }
        return buffer.toString("UTF-8");
    }

    static final class HttpStatusException extends IOException {
        final int status;

        HttpStatusException(int status, String body) {
            super("HTTP " + status + (body == null || body.isEmpty() ? "" : ": " + body));
            this.status = status;
        }
    }
}
