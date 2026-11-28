package com.gymsoftware.kioskwebview;

import android.os.Build;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONException;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;

/**
 * Talks to the gym's own site about app updates: is there a newer build of
 * this app, and the APK itself.
 *
 * It asks the address the tablet was linked to, not the platform, so it works
 * whatever node or custom domain the gym is on. The licence secret the tablet
 * was given when it was linked is what proves it may have the build; it goes
 * in a header, never in the address.
 */
final class AppUpdateClient {

    private static final String SECRET_HEADER = "X-Kiosk-Secret";

    private static final int CONNECT_TIMEOUT_MS = 15_000;
    private static final int CHECK_READ_TIMEOUT_MS = 20_000;

    /**
     * A gym's node may have to fetch the whole build from the platform before
     * it can send the first byte on, so the wait for a download to start is
     * much longer than for anything else.
     */
    private static final int DOWNLOAD_READ_TIMEOUT_MS = 180_000;

    /** A newer build the gym's site has offered this app. */
    static final class Offer {
        final String uuid;
        final long versionCode;
        final String versionName;
        final long sizeBytes;
        final String sha256;

        Offer(String uuid, long versionCode, String versionName, long sizeBytes, String sha256) {
            this.uuid = uuid;
            this.versionCode = versionCode;
            this.versionName = versionName;
            this.sizeBytes = sizeBytes;
            this.sha256 = sha256;
        }
    }

    /** The newer build on offer, or null when this app is already up to date. */
    @Nullable
    Offer check(@NonNull String origin, @NonNull String secret, @NonNull String kioskType, long installedVersionCode)
            throws IOException, JSONException {
        HttpURLConnection connection = open(AppUpdatePolicy.checkUrl(origin, kioskType, installedVersionCode), secret);
        try {
            connection.setReadTimeout(CHECK_READ_TIMEOUT_MS);
            connection.setRequestProperty("Accept", "application/json");

            int status = connection.getResponseCode();
            if (status != HttpURLConnection.HTTP_OK) {
                throw new IOException("HTTP " + status);
            }

            JSONObject json = new JSONObject(readAll(connection.getInputStream()));
            JSONObject release = json.optJSONObject("release");
            if (!json.optBoolean("update_available", false) || release == null) {
                return null;
            }

            String uuid = release.optString("uuid", "").trim();
            long versionCode = release.optLong("version_code", 0L);
            if (uuid.isEmpty() || versionCode <= 0L) {
                return null;
            }

            return new Offer(
                    uuid,
                    versionCode,
                    release.optString("version_name", "").trim(),
                    release.optLong("size_bytes", 0L),
                    release.optString("sha256", "").trim()
            );
        } finally {
            connection.disconnect();
        }
    }

    /**
     * Download the offered build to {@code target} and return the SHA-256 of
     * what arrived. Written beside the target first and moved into place at
     * the end, so a half-finished file is never mistaken for a whole one.
     */
    @NonNull
    String download(@NonNull String origin, @NonNull String secret, @NonNull Offer offer, @NonNull File target)
            throws IOException {
        File partial = new File(target.getParentFile(), target.getName() + ".part");
        HttpURLConnection connection = open(AppUpdatePolicy.downloadUrl(origin, offer.uuid), secret);

        try {
            connection.setReadTimeout(DOWNLOAD_READ_TIMEOUT_MS);

            int status = connection.getResponseCode();
            if (status != HttpURLConnection.HTTP_OK) {
                throw new IOException("HTTP " + status);
            }

            MessageDigest digest = MessageDigest.getInstance("SHA-256");
            long written = 0L;

            try (InputStream in = connection.getInputStream();
                 OutputStream out = new FileOutputStream(partial)) {
                byte[] chunk = new byte[64 * 1024];
                int read;
                while ((read = in.read(chunk)) != -1) {
                    out.write(chunk, 0, read);
                    digest.update(chunk, 0, read);
                    written += read;
                }
            }

            if (offer.sizeBytes > 0L && written != offer.sizeBytes) {
                throw new IOException("Download stopped early (" + written + " of " + offer.sizeBytes + " bytes)");
            }

            if (target.exists() && !target.delete()) {
                throw new IOException("Could not replace an earlier download");
            }
            if (!partial.renameTo(target)) {
                throw new IOException("Could not keep the download");
            }

            return toHex(digest.digest());
        } catch (NoSuchAlgorithmException e) {
            throw new IOException("This tablet cannot check a download", e);
        } finally {
            connection.disconnect();
            if (partial.exists()) {
                //noinspection ResultOfMethodCallIgnored
                partial.delete();
            }
        }
    }

    private static HttpURLConnection open(String url, String secret) throws IOException {
        HttpURLConnection connection = (HttpURLConnection) new URL(url).openConnection();
        connection.setRequestMethod("GET");
        connection.setConnectTimeout(CONNECT_TIMEOUT_MS);
        connection.setRequestProperty(SECRET_HEADER, secret);
        connection.setRequestProperty("User-Agent", "GymSoftwareKiosk/1.0 (Android " + Build.VERSION.RELEASE + ")");

        // The secret is only for the address this tablet was linked to, so a
        // redirect is treated as a failed request rather than followed: the
        // header must never be replayed to wherever a redirect points.
        connection.setInstanceFollowRedirects(false);

        return connection;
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

    private static String toHex(byte[] bytes) {
        StringBuilder hex = new StringBuilder(bytes.length * 2);
        for (byte b : bytes) {
            hex.append(Character.forDigit((b >> 4) & 0xF, 16)).append(Character.forDigit(b & 0xF, 16));
        }
        return hex.toString();
    }
}
