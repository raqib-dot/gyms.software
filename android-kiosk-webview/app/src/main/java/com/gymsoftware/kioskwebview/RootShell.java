package com.gymsoftware.kioskwebview;

import android.util.Log;

import androidx.annotation.NonNull;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.TimeUnit;

/**
 * Runs a command as root on a tablet that allows it.
 *
 * The kiosk tablets Gyms Software supplies are rooted, and a few things need
 * it: giving the tablet a second address so it can reach a printer still on
 * the network it left the factory on, say. A tablet without root simply
 * cannot do those things, and every caller treats that as the ordinary case.
 *
 * Both su flavours are covered by the same call: toybox's `su UID COMMAND...`
 * and Magisk's `su [user] [argument...]` each run `sh -c COMMAND` as root.
 */
final class RootShell {

    private static final String TAG = "GymRootShell";

    private static final long PROBE_TIMEOUT_MS = 4_000L;

    /** What a command printed, and whether it finished well. */
    static final class Result {
        final int exitCode;
        @NonNull
        final String output;

        Result(int exitCode, @NonNull String output) {
            this.exitCode = exitCode;
            this.output = output;
        }

        boolean ok() {
            return exitCode == 0;
        }
    }

    private RootShell() {
    }

    /** Whether this tablet lets the app run commands as root. */
    static boolean available() {
        Result result = run("id -u", PROBE_TIMEOUT_MS);

        return result.ok() && "0".equals(result.output.trim());
    }

    /**
     * Run a shell command as root and wait for it. A command that outlives
     * the timeout is killed and reported as failed.
     */
    @NonNull
    static Result run(@NonNull String command, long timeoutMs) {
        Process process = null;
        try {
            process = new ProcessBuilder("su", "0", "sh", "-c", command)
                    .redirectErrorStream(true)
                    .start();
            process.getOutputStream().close();

            byte[] output = readAll(process.getInputStream(), timeoutMs);
            if (!process.waitFor(timeoutMs, TimeUnit.MILLISECONDS)) {
                process.destroy();

                return new Result(-1, new String(output, StandardCharsets.UTF_8));
            }

            return new Result(process.exitValue(), new String(output, StandardCharsets.UTF_8));
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();

            return new Result(-1, "");
        } catch (Exception e) {
            Log.d(TAG, "No root shell: " + e.getMessage());

            return new Result(-1, "");
        } finally {
            if (process != null) {
                process.destroy();
            }
        }
    }

    @NonNull
    private static byte[] readAll(@NonNull InputStream in, long timeoutMs) throws Exception {
        ByteArrayOutputStream out = new ByteArrayOutputStream();
        byte[] buffer = new byte[1024];
        long deadline = System.currentTimeMillis() + timeoutMs;
        while (System.currentTimeMillis() < deadline) {
            int read = in.read(buffer);
            if (read < 0) {
                break;
            }
            out.write(buffer, 0, read);
        }

        return out.toByteArray();
    }
}
