package com.gymsoftware.kioskwebview;

import android.content.Context;
import android.content.SharedPreferences;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONException;
import org.json.JSONObject;

/**
 * Which printer this till prints receipts to.
 *
 * The gym chooses it on the till, under Devices, and the choice is saved on
 * the gym's site. The page passes it on to the tablet, which keeps it here so
 * a till that starts up with no network still knows where its printer is.
 */
final class PrinterStore {

    private static final String PREFS_NAME = "kiosk_printer";
    private static final String KEY_RECEIPT = "receipt_printer_json";

    private final SharedPreferences prefs;

    PrinterStore(@NonNull Context context) {
        this.prefs = context.getApplicationContext().getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
    }

    /**
     * Remember the printer the page was told about, or forget the last one.
     *
     * @param printer {"name", "address", "connection_type"}, or null when the
     *                till is not set to print anywhere
     */
    void save(@Nullable JSONObject printer) {
        String address = printer == null ? "" : printer.optString("address", "").trim();

        if (printer == null || PrinterTarget.parse(printer.optString("name", ""), address) == null) {
            prefs.edit().remove(KEY_RECEIPT).apply();

            return;
        }

        try {
            JSONObject kept = new JSONObject();
            kept.put("name", printer.optString("name", "").trim());
            kept.put("address", address);
            kept.put("connection_type", printer.optString("connection_type", "network"));
            prefs.edit().putString(KEY_RECEIPT, kept.toString()).apply();
        } catch (JSONException e) {
            // Nothing changed, so the last printer stands.
        }
    }

    /** The receipt printer, or null when none has been chosen. */
    @Nullable
    PrinterTarget receiptPrinter() {
        String raw = prefs.getString(KEY_RECEIPT, null);
        if (raw == null || raw.trim().isEmpty()) {
            return null;
        }

        try {
            JSONObject kept = new JSONObject(raw);

            return PrinterTarget.parse(kept.optString("name", ""), kept.optString("address", ""));
        } catch (JSONException e) {
            return null;
        }
    }
}
