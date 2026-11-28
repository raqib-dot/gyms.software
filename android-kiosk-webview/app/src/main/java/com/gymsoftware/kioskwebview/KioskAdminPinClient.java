package com.gymsoftware.kioskwebview;

import android.os.Build;

import androidx.annotation.NonNull;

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
 * Asks the gym's own site whether a PIN typed into the hidden admin menu is
 * the gym's kiosk admin PIN.
 *
 * Like the update check it calls the address the tablet was linked to and
 * proves which gym it belongs to with the licence secret, in a header. Call
 * it off the main thread.
 */
final class KioskAdminPinClient {

    private static final String SECRET_HEADER = "X-Kiosk-Secret";
    private static final int TIMEOUT_MS = 15_000;

    /** What the site said: yes, or no with a sentence to show. */
    static final class Result {
        final boolean accepted;
        final String message;

        private Result(boolean accepted, String message) {
            this.accepted = accepted;
            this.message = message;
        }
    }

    @NonNull
    Result verify(@NonNull String origin, @NonNull String secret, @NonNull String pin) {
        HttpURLConnection connection = null;
        try {
            connection = (HttpURLConnection) new URL(origin + "/api/kiosk-app/admin-pin").openConnection();
            connection.setRequestMethod("POST");
            connection.setConnectTimeout(TIMEOUT_MS);
            connection.setReadTimeout(TIMEOUT_MS);
            connection.setDoOutput(true);
            connection.setRequestProperty(SECRET_HEADER, secret);
            connection.setRequestProperty("Accept", "application/json");
            connection.setRequestProperty("Content-Type", "application/json");
            connection.setRequestProperty("User-Agent", "GymSoftwareKiosk/1.0 (Android " + Build.VERSION.RELEASE + ")");
            // The secret must never be replayed to wherever a redirect points.
            connection.setInstanceFollowRedirects(false);

            byte[] body = new JSONObject().put("pin", pin).toString().getBytes(StandardCharsets.UTF_8);
            try (OutputStream out = connection.getOutputStream()) {
                out.write(body);
            }

            int status = connection.getResponseCode();
            InputStream stream = status >= 400 ? connection.getErrorStream() : connection.getInputStream();
            JSONObject json = stream == null ? new JSONObject() : new JSONObject(readAll(stream));

            if (status == HttpURLConnection.HTTP_OK && json.optBoolean("success", false)) {
                return new Result(true, "");
            }

            String message = json.optString("message", "").trim();
            if (message.isEmpty()) {
                message = status == 404
                        ? "This gym's site does not support the kiosk admin PIN yet."
                        : "The PIN could not be checked (HTTP " + status + ").";
            }
            return new Result(false, message);
        } catch (IOException | JSONException e) {
            return new Result(false, "The PIN could not be checked. Is the tablet online?");
        } finally {
            if (connection != null) {
                connection.disconnect();
            }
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
}
