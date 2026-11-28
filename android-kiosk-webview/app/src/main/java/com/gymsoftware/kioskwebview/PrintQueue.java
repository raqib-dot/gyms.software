package com.gymsoftware.kioskwebview;

import android.content.Context;
import android.util.Log;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.io.File;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;

/**
 * The tablet's own print queue: one file per job, in the app's private storage.
 *
 * Once the till page has handed a job over, this tablet owns it until it is
 * printed or given up on. It survives the page reloading, the app being closed
 * and the tablet being switched off, and it needs nothing from the gym's site.
 *
 * It also remembers the last hundred things it printed, so the same receipt
 * handed over twice comes out once.
 *
 * Called from the page's thread and from the print thread, so every method
 * takes the same lock.
 */
final class PrintQueue {

    static final String QUEUED = "queued";
    static final String DEDUPED = "deduped";
    static final String ERROR = "error";

    private static final String TAG = "GymPrintQueue";

    private static final int RING_LIMIT = 100;
    private static final int MAX_ATTEMPTS = 12;
    private static final long MAX_AGE_MS = 24L * 60 * 60 * 1000;
    private static final int MAX_DEAD_FILES = 20;
    private static final long DEDUP_WINDOW_MS = 10L * 60 * 1000;

    /** How long to wait before each try. The last one repeats. */
    private static final long[] BACKOFF_MS = {2_000, 5_000, 15_000, 60_000, 300_000};

    private final File dir;
    private final File ringFile;

    @Nullable
    private volatile String lastErrorMessage;

    PrintQueue(@NonNull Context context) {
        this.dir = new File(context.getFilesDir(), "print_queue");
        this.ringFile = new File(context.getFilesDir(), "print_queue_printed_ring.json");
    }

    /** Save a new job. Answers QUEUED, DEDUPED when that paper is already out or on its way, or ERROR. */
    @NonNull
    synchronized String enqueue(@NonNull PrintQueueItem item) {
        try {
            if (!item.dedupKey.isEmpty()) {
                if (wasRecentlyPrinted(item.dedupKey)) {
                    return DEDUPED;
                }
                for (PrintQueueItem waiting : all()) {
                    if (item.dedupKey.equals(waiting.dedupKey)) {
                        return DEDUPED;
                    }
                }
            }

            ReceiptBrandingCache.writeAtomic(fileFor(item), item.toJson().toString());

            return QUEUED;
        } catch (Exception e) {
            Log.w(TAG, "Could not save a print job", e);

            return ERROR;
        }
    }

    /** The oldest job that is due a try, or null when there is nothing to do yet. */
    @Nullable
    synchronized PrintQueueItem nextDue() {
        long now = System.currentTimeMillis();
        for (PrintQueueItem item : all()) {
            if (item.nextAttemptAtMs <= now) {
                return item;
            }
        }

        return null;
    }

    /** How long until the next job is due, or -1 when the queue is empty. */
    synchronized long msUntilNextDue() {
        long now = System.currentTimeMillis();
        long soonest = -1;
        for (PrintQueueItem item : all()) {
            long wait = Math.max(0L, item.nextAttemptAtMs - now);
            if (soonest < 0 || wait < soonest) {
                soonest = wait;
            }
        }

        return soonest;
    }

    /**
     * Note a failed try and set the next one.
     *
     * Null when the job has been given up on: twelve tries, or a day old. A
     * receipt that prints tomorrow is no use to the customer who left today.
     * The job is kept beside the queue as a .dead file for anyone looking into
     * what happened.
     */
    @Nullable
    synchronized PrintQueueItem markAttempt(@NonNull PrintQueueItem item, @Nullable String error) {
        if (error != null) {
            lastErrorMessage = error;
        }

        int attempts = item.attempts + 1;
        boolean tooOld = System.currentTimeMillis() - item.createdAtMs > MAX_AGE_MS;
        if (attempts >= MAX_ATTEMPTS || tooOld) {
            giveUpOn(item, attempts, error);

            return null;
        }

        long backoff = BACKOFF_MS[Math.min(attempts - 1, BACKOFF_MS.length - 1)];
        PrintQueueItem updated = item.retried(attempts, System.currentTimeMillis() + backoff, shortened(error));
        try {
            ReceiptBrandingCache.writeAtomic(fileFor(item), updated.toJson().toString());
        } catch (Exception e) {
            Log.w(TAG, "Could not save a print job's next try", e);
        }

        return updated;
    }

    synchronized void remove(@NonNull PrintQueueItem item) {
        if (!fileFor(item).delete()) {
            Log.w(TAG, "A printed job could not be removed from the queue");
        }
    }

    synchronized int pendingCount() {
        return files().size();
    }

    @Nullable
    String lastError() {
        return lastErrorMessage;
    }

    /** A job printed, so whatever went wrong before is over. */
    void clearLastError() {
        lastErrorMessage = null;
    }

    /** Remember that this piece of paper came out. */
    synchronized void recordPrinted(@NonNull String dedupKey) {
        if (dedupKey.isEmpty()) {
            return;
        }

        try {
            JSONArray ring = readRing();
            ring.put(new JSONObject().put("key", dedupKey).put("at", System.currentTimeMillis()));

            JSONArray kept = new JSONArray();
            for (int i = Math.max(0, ring.length() - RING_LIMIT); i < ring.length(); i++) {
                kept.put(ring.get(i));
            }

            ReceiptBrandingCache.writeAtomic(ringFile, kept.toString());
        } catch (Exception e) {
            Log.w(TAG, "Could not note a printed job", e);
        }
    }

    synchronized boolean wasRecentlyPrinted(@NonNull String dedupKey) {
        if (dedupKey.isEmpty()) {
            return false;
        }

        long cutoff = System.currentTimeMillis() - DEDUP_WINDOW_MS;
        JSONArray ring = readRing();
        for (int i = 0; i < ring.length(); i++) {
            JSONObject row = ring.optJSONObject(i);
            if (row != null && dedupKey.equals(row.optString("key")) && row.optLong("at") >= cutoff) {
                return true;
            }
        }

        return false;
    }

    private void giveUpOn(@NonNull PrintQueueItem item, int attempts, @Nullable String error) {
        Log.w(TAG, "Gave up on job " + item.id + " after " + attempts + " tries: " + error);

        File live = fileFor(item);
        try {
            File dead = new File(dir, live.getName() + ".dead");
            ReceiptBrandingCache.writeAtomic(dead, item.retried(attempts, 0L, shortened(error)).toJson().toString());

            // Only the most recent few are worth keeping.
            File[] graveyard = dir.listFiles((d, name) -> name.endsWith(".dead"));
            if (graveyard != null && graveyard.length > MAX_DEAD_FILES) {
                Arrays.sort(graveyard);
                for (int i = 0; i < graveyard.length - MAX_DEAD_FILES; i++) {
                    //noinspection ResultOfMethodCallIgnored
                    graveyard[i].delete();
                }
            }
        } catch (Exception e) {
            Log.w(TAG, "Could not keep a copy of a job that was given up on", e);
        }

        //noinspection ResultOfMethodCallIgnored
        live.delete();
    }

    /** Every waiting job, oldest first. */
    @NonNull
    private List<PrintQueueItem> all() {
        List<PrintQueueItem> items = new ArrayList<>();
        for (File file : files()) {
            PrintQueueItem item = null;
            try {
                item = PrintQueueItem.fromJson(new JSONObject(ReceiptBrandingCache.read(file)));
            } catch (Exception e) {
                // Falls through to the delete below.
            }

            if (item == null) {
                // A file that cannot be read would otherwise sit at the front
                // of the queue and hold up every job behind it.
                //noinspection ResultOfMethodCallIgnored
                file.delete();
            } else {
                items.add(item);
            }
        }

        return items;
    }

    /** The name starts with the time the job was made, so name order is the order they arrived in. */
    @NonNull
    private List<File> files() {
        File[] found = dir.listFiles((d, name) -> name.endsWith(".json"));
        if (found == null) {
            return new ArrayList<>();
        }

        Arrays.sort(found);

        return new ArrayList<>(Arrays.asList(found));
    }

    @NonNull
    private File fileFor(@NonNull PrintQueueItem item) {
        return new File(dir, item.createdAtMs + "_" + item.id + ".json");
    }

    @NonNull
    private JSONArray readRing() {
        try {
            return new JSONArray(ReceiptBrandingCache.read(ringFile));
        } catch (Exception e) {
            return new JSONArray();
        }
    }

    @Nullable
    private static String shortened(@Nullable String error) {
        return error == null || error.length() <= 255 ? error : error.substring(0, 255);
    }
}
