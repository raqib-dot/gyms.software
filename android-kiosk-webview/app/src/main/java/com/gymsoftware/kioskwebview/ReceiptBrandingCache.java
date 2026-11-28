package com.gymsoftware.kioskwebview;

import android.content.Context;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONException;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.nio.charset.StandardCharsets;

/**
 * The gym's receipt header and footer, kept on the tablet.
 *
 * The till page sends them whenever it loads its catalogue. Keeping a copy
 * here means a text receipt still carries the gym's name and footer when the
 * tablet started up with no network. The picture receipt does not need it: the
 * page puts the branding into the picture itself.
 */
final class ReceiptBrandingCache {

    private final File file;

    @Nullable
    private volatile JSONObject cached;

    ReceiptBrandingCache(@NonNull Context context) {
        this.file = new File(context.getFilesDir(), "receipt_branding.json");
    }

    void store(@Nullable String json) {
        JSONObject parsed;
        try {
            parsed = new JSONObject(json == null ? "" : json);
        } catch (JSONException e) {
            return;
        }

        cached = parsed;
        try {
            writeAtomic(file, parsed.toString());
        } catch (IOException e) {
            // Still held in memory for as long as the app is open.
        }
    }

    @Nullable
    JSONObject load() {
        JSONObject held = cached;
        if (held != null) {
            return held;
        }

        try {
            held = new JSONObject(read(file));
            cached = held;

            return held;
        } catch (IOException | JSONException e) {
            return null;
        }
    }

    /** Written beside the real file and renamed over it, so a crash never leaves half a file. */
    static void writeAtomic(@NonNull File target, @NonNull String contents) throws IOException {
        File parent = target.getParentFile();
        if (parent != null && !parent.exists() && !parent.mkdirs() && !parent.exists()) {
            throw new IOException("Could not create " + parent.getName());
        }

        File temporary = new File(parent, target.getName() + ".tmp");
        try (OutputStream out = new FileOutputStream(temporary)) {
            out.write(contents.getBytes(StandardCharsets.UTF_8));
        }

        if (!temporary.renameTo(target)) {
            // Some filesystems will not rename over a file that is there.
            if (!target.delete() || !temporary.renameTo(target)) {
                throw new IOException("Could not save " + target.getName());
            }
        }
    }

    @NonNull
    static String read(@NonNull File source) throws IOException {
        try (InputStream in = new FileInputStream(source)) {
            ByteArrayOutputStream out = new ByteArrayOutputStream();
            byte[] buffer = new byte[8192];
            int read;
            while ((read = in.read(buffer)) != -1) {
                out.write(buffer, 0, read);
            }

            return new String(out.toByteArray(), StandardCharsets.UTF_8);
        }
    }
}
