package com.gymsoftware.kioskwebview;

import android.text.TextUtils;
import android.util.Log;

import java.io.BufferedReader;
import java.io.OutputStream;
import java.io.InputStreamReader;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

public final class RelayGatewayClient {

    private static final String TAG = "RelayGatewayClient";
    private static final int TIMEOUT_MS = 5000;

    private final ExecutorService executor = Executors.newSingleThreadExecutor();

    public void unlockAsync(RelaySettings settings) {
        if (settings == null || !settings.isEnabled()) {
            Log.i(TAG, "Relay gateway not configured; skipping unlock pulse.");
            return;
        }

        executor.execute(() -> unlock(settings));
    }

    private void unlock(RelaySettings settings) {
        HttpURLConnection connection = null;
        try {
            URL url = new URL(settings.unlockEndpoint());
            connection = (HttpURLConnection) url.openConnection();
            connection.setConnectTimeout(TIMEOUT_MS);
            connection.setReadTimeout(TIMEOUT_MS);
            connection.setRequestMethod("POST");
            connection.setRequestProperty("Content-Type", "application/json");
            connection.setRequestProperty("Accept", "application/json");

            if (!TextUtils.isEmpty(settings.getGatewayToken())) {
                connection.setRequestProperty("Authorization", "Bearer " + settings.getGatewayToken());
            }

            connection.setDoOutput(true);
            byte[] body = settings.toUnlockJson().getBytes(StandardCharsets.UTF_8);
            connection.setFixedLengthStreamingMode(body.length);

            try (OutputStream stream = connection.getOutputStream()) {
                stream.write(body);
            }

            int status = connection.getResponseCode();
            String response = readResponse(connection, status);
            if (status >= 200 && status < 300) {
                Log.i(TAG, "Relay unlock pulse succeeded: " + response);
                return;
            }

            Log.e(TAG, "Relay unlock pulse failed with HTTP " + status + ": " + response);
        } catch (Exception e) {
            Log.e(TAG, "Relay unlock pulse failed", e);
        } finally {
            if (connection != null) {
                connection.disconnect();
            }
        }
    }

    public void shutdown() {
        executor.shutdownNow();
    }

    private static String readResponse(HttpURLConnection connection, int status) {
        try (BufferedReader reader = new BufferedReader(new InputStreamReader(
                status >= 200 && status < 400
                        ? connection.getInputStream()
                        : connection.getErrorStream(),
                StandardCharsets.UTF_8
        ))) {
            StringBuilder builder = new StringBuilder();
            String line;
            while ((line = reader.readLine()) != null) {
                builder.append(line);
            }
            return builder.toString();
        } catch (Exception e) {
            return "";
        }
    }
}
