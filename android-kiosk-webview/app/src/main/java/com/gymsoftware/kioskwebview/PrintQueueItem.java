package com.gymsoftware.kioskwebview;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONException;
import org.json.JSONObject;

import java.util.UUID;

/**
 * One job waiting in the tablet's print queue.
 *
 * It carries everything needed to print with no network at all: the receipt
 * as a finished page (styles and logo included), and the sale's figures for
 * the text version if the picture cannot be made.
 */
final class PrintQueueItem {

    static final String TYPE_RECEIPT = "receipt";
    static final String TYPE_TEST = "test";

    @NonNull
    final String id;
    @NonNull
    final String jobType;
    /** Two jobs with the same key are the same piece of paper. Empty means never a duplicate. */
    @NonNull
    final String dedupKey;
    /** The name the till gave the job, so the site's record of it can be matched up. */
    @NonNull
    final String clientRef;
    @Nullable
    final String html;
    @Nullable
    final JSONObject payload;
    /** Set when the job names its own printer. Otherwise the till's receipt printer is used. */
    @Nullable
    final String printerAddress;
    @Nullable
    final String printerName;
    /** Roll width in millimetres: 58 or 80. */
    final int paper;
    final int attempts;
    final long nextAttemptAtMs;
    final long createdAtMs;
    @Nullable
    final String lastError;

    private PrintQueueItem(@NonNull String id, @NonNull String jobType, @NonNull String dedupKey,
                           @NonNull String clientRef, @Nullable String html, @Nullable JSONObject payload,
                           @Nullable String printerAddress, @Nullable String printerName, int paper,
                           int attempts, long nextAttemptAtMs, long createdAtMs, @Nullable String lastError) {
        this.id = id;
        this.jobType = jobType;
        this.dedupKey = dedupKey;
        this.clientRef = clientRef;
        this.html = html;
        this.payload = payload;
        this.printerAddress = printerAddress;
        this.printerName = printerName;
        this.paper = paper;
        this.attempts = attempts;
        this.nextAttemptAtMs = nextAttemptAtMs;
        this.createdAtMs = createdAtMs;
        this.lastError = lastError;
    }

    /** How wide the picture is, in printer dots. */
    int widthPx() {
        return paper == 58 ? 384 : 576;
    }

    /** The same job after another try, due again at the given time. */
    @NonNull
    PrintQueueItem retried(int attempts, long nextAttemptAtMs, @Nullable String error) {
        return new PrintQueueItem(id, jobType, dedupKey, clientRef, html, payload, printerAddress,
                printerName, paper, attempts, nextAttemptAtMs, createdAtMs, error);
    }

    @NonNull
    JSONObject toJson() throws JSONException {
        JSONObject json = new JSONObject();
        json.put("id", id);
        json.put("job_type", jobType);
        json.put("dedup_key", dedupKey);
        json.put("client_ref", clientRef);
        json.put("html", html);
        json.put("payload", payload);
        json.put("printer_address", printerAddress);
        json.put("printer_name", printerName);
        json.put("paper", paper);
        json.put("attempts", attempts);
        json.put("next_attempt_at_ms", nextAttemptAtMs);
        json.put("created_at_ms", createdAtMs);
        json.put("last_error", lastError);

        return json;
    }

    /** A job read back from the queue's own files. Null when the file is no use. */
    @Nullable
    static PrintQueueItem fromJson(@NonNull JSONObject json) {
        String id = json.optString("id", "").trim();
        if (id.isEmpty()) {
            return null;
        }

        return new PrintQueueItem(
                id,
                json.optString("job_type", TYPE_RECEIPT),
                json.optString("dedup_key", "").trim(),
                json.optString("client_ref", "").trim(),
                blankToNull(json, "html"),
                json.optJSONObject("payload"),
                blankToNull(json, "printer_address"),
                blankToNull(json, "printer_name"),
                json.optInt("paper", 80) == 58 ? 58 : 80,
                json.optInt("attempts", 0),
                json.optLong("next_attempt_at_ms", 0L),
                json.optLong("created_at_ms", System.currentTimeMillis()),
                blankToNull(json, "last_error")
        );
    }

    /**
     * A new job, as the till page hands it over.
     *
     * Null when it has neither a page nor figures. Nothing could ever be
     * printed from that, and refusing it here lets the page do something else
     * about it instead of the job failing quietly later.
     */
    @Nullable
    static PrintQueueItem fromBridgeJson(@NonNull JSONObject json) {
        String html = blankToNull(json, "html");
        JSONObject payload = json.optJSONObject("payload");
        if (html == null && payload == null) {
            return null;
        }

        return new PrintQueueItem(
                "loc_" + UUID.randomUUID(),
                json.optString("job_type", TYPE_RECEIPT),
                json.optString("dedup_key", "").trim(),
                json.optString("client_ref", "").trim(),
                html,
                payload,
                blankToNull(json, "printer_address"),
                blankToNull(json, "printer_name"),
                json.optInt("paper", 80) == 58 ? 58 : 80,
                0,
                0L,
                System.currentTimeMillis(),
                null
        );
    }

    @Nullable
    private static String blankToNull(@NonNull JSONObject json, @NonNull String key) {
        if (json.isNull(key)) {
            return null;
        }

        String value = json.optString(key, "");

        return value.trim().isEmpty() ? null : value;
    }
}
