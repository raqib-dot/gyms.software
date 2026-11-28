package com.gymsoftware.kioskwebview;

import android.content.Context;
import android.content.SharedPreferences;
import android.text.TextUtils;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

/**
 * Which reader this tablet is paired with.
 *
 * Stripe does not reconnect a Bluetooth reader for you when an app starts, and
 * the only handle a discovery gives you is a serial number — the label a gym
 * typed lives on our server, not on the device. So the serial is remembered
 * here, and on every start the app looks for that one reader and reconnects
 * it. Without this, somebody would re-pair the handheld every morning.
 */
final class CardReaderStore {

    private static final String PREFS = "gym_card_reader";
    private static final String KEY_SERIAL = "serial_number";
    private static final String KEY_LABEL = "label";
    private static final String KEY_DEVICE_TYPE = "device_type";

    private final SharedPreferences prefs;

    CardReaderStore(@NonNull Context context) {
        this.prefs = context.getApplicationContext().getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    @NonNull
    String serialNumber() {
        return trim(prefs.getString(KEY_SERIAL, ""));
    }

    @NonNull
    String label() {
        return trim(prefs.getString(KEY_LABEL, ""));
    }

    @NonNull
    String deviceType() {
        return trim(prefs.getString(KEY_DEVICE_TYPE, ""));
    }

    boolean hasReader() {
        return !serialNumber().isEmpty();
    }

    void remember(@Nullable String serialNumber, @Nullable String label, @Nullable String deviceType) {
        String serial = trim(serialNumber);
        if (serial.isEmpty()) {
            return;
        }

        SharedPreferences.Editor editor = prefs.edit().putString(KEY_SERIAL, serial);

        // A reconnect that knows nothing new must not erase what we had. Only
        // the serial is always available; the label often is not.
        if (!trim(label).isEmpty()) {
            editor.putString(KEY_LABEL, trim(label));
        }
        if (!trim(deviceType).isEmpty()) {
            editor.putString(KEY_DEVICE_TYPE, trim(deviceType));
        }

        editor.apply();
    }

    void forget() {
        prefs.edit().remove(KEY_SERIAL).remove(KEY_LABEL).remove(KEY_DEVICE_TYPE).apply();
    }

    @NonNull
    private static String trim(@Nullable String value) {
        return TextUtils.isEmpty(value) ? "" : value.trim();
    }
}
