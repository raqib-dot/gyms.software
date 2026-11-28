package com.gymsoftware.kioskwebview;

import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothManager;
import android.content.Context;
import android.content.pm.PackageManager;
import android.location.LocationManager;
import android.os.Build;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.core.content.ContextCompat;
import androidx.core.location.LocationManagerCompat;

/**
 * What is stopping this tablet finding a Bluetooth card reader, and what the
 * gym has to do about it.
 *
 * The Stripe SDK cannot answer this. Its Bluetooth discovery folds "the radio
 * is switched off" and "this tablet has no radio at all" into one
 * BLUETOOTH_ERROR reading "Bluetooth is disabled on your device, please turn
 * it on" — advice that is simply wrong on a tablet with nothing to turn on,
 * and the reason a reader that cannot pair looks broken rather than unplugged.
 * So everything the device itself controls is checked here first, and the
 * answer names the one thing to fix.
 *
 * Order matters and is the whole point:
 *
 *  1. No radio, which no one can fix, comes before anything they could.
 *  2. Permissions come before the adapter, because turning the adapter on
 *     needs BLUETOOTH_CONNECT on Android 12 and later. Reading its state does
 *     not.
 *  3. The adapter comes before location services: no amount of location makes
 *     a switched-off radio scan.
 *  4. Location services last, and only where Android still gates scanning on
 *     them.
 *
 * Every check fails open. When something cannot be read, this says READY and
 * lets the SDK try: telling a gym to switch on Bluetooth that is already on
 * sends them hunting for a fault that is not there.
 */
final class CardReaderReadiness {

    /** Nothing is in the way. */
    static final String READY = "ready";
    /** This tablet has no Bluetooth radio, so it can never pair a reader. */
    static final String NO_BLUETOOTH_HARDWARE = "no_bluetooth_hardware";
    /** The app has not been granted Bluetooth (or location) yet. */
    static final String NEEDS_PERMISSIONS = "needs_permissions";
    /** The Bluetooth radio is switched off. */
    static final String BLUETOOTH_OFF = "bluetooth_off";
    /** Location services are off, which older Android needs to scan. */
    static final String LOCATION_OFF = "location_off";

    private CardReaderReadiness() {
    }

    /** Which of the states above this tablet is in, right now. */
    @NonNull
    static String evaluate(@NonNull Context context) {
        if (!hasBluetoothHardware(context)) {
            return NO_BLUETOOTH_HARDWARE;
        }

        if (!hasPermissions(context)) {
            return NEEDS_PERMISSIONS;
        }

        if (!bluetoothEnabled(context)) {
            return BLUETOOTH_OFF;
        }

        if (!locationServicesUsable(context)) {
            return LOCATION_OFF;
        }

        return READY;
    }

    /** What to put in front of whoever is standing at the tablet. */
    @NonNull
    static String message(@NonNull String state) {
        switch (state) {
            case NO_BLUETOOTH_HARDWARE:
                return "This tablet has no Bluetooth, so it cannot use a handheld reader. "
                        + "Use a countertop reader here instead.";
            case NEEDS_PERMISSIONS:
                return "This tablet has not been allowed to use Bluetooth. Open the app's "
                        + "permissions in Android Settings and allow Nearby devices, then try again.";
            case BLUETOOTH_OFF:
                return "Bluetooth is switched off on this tablet. Turn it on, then try again.";
            case LOCATION_OFF:
                return "Location is switched off on this tablet. Android needs it to find a "
                        + "Bluetooth reader. Turn it on, then try again.";
            default:
                return "";
        }
    }

    /**
     * Whether a scan is worth starting at all.
     *
     * Only a missing radio is permanent. The rest are things somebody can go
     * and change on the tablet, so the app keeps offering to look.
     */
    static boolean isPermanent(@NonNull String state) {
        return NO_BLUETOOTH_HARDWARE.equals(state);
    }

    /**
     * A null adapter is the answer, not PackageManager.
     *
     * hasSystemFeature reports what the board's feature file claims, and the
     * cheap kiosk panels these gyms buy get that wrong in both directions. An
     * adapter that is genuinely null is the one state where nothing can work,
     * and it is what Stripe's own SDK goes by.
     */
    private static boolean hasBluetoothHardware(@NonNull Context context) {
        if (adapter(context) != null) {
            return true;
        }

        // Never a gate, only a breadcrumb for a tablet that reports no reader
        // support wrongly: it says which of the two signals lied.
        boolean declared = false;
        try {
            declared = context.getPackageManager().hasSystemFeature(PackageManager.FEATURE_BLUETOOTH);
        } catch (Throwable ignored) {
            // Nothing to do — the adapter already answered.
        }

        android.util.Log.i("GymCardReader", "No Bluetooth adapter (feature declared=" + declared + ")");

        return false;
    }

    @Nullable
    private static BluetoothAdapter adapter(@NonNull Context context) {
        try {
            BluetoothManager manager =
                    (BluetoothManager) context.getSystemService(Context.BLUETOOTH_SERVICE);

            return manager == null ? null : manager.getAdapter();
        } catch (Throwable t) {
            return null;
        }
    }

    private static boolean hasPermissions(@NonNull Context context) {
        for (String permission : CardReaderSupport.runtimePermissions()) {
            try {
                if (ContextCompat.checkSelfPermission(context, permission)
                        != PackageManager.PERMISSION_GRANTED) {
                    return false;
                }
            } catch (Throwable t) {
                // Unreadable means unknown, and unknown fails open.
                return true;
            }
        }

        return true;
    }

    /**
     * Reading the adapter's state needs no permission of its own —
     * BLUETOOTH_CONNECT gates naming, bonding and connecting, not this.
     */
    private static boolean bluetoothEnabled(@NonNull Context context) {
        BluetoothAdapter adapter = adapter(context);
        if (adapter == null) {
            return false;
        }

        try {
            return adapter.isEnabled();
        } catch (Throwable t) {
            return true;
        }
    }

    /**
     * From Android 12 a Bluetooth scan no longer counts as working out where
     * you are, so location services stop mattering. Below that they do, and a
     * tablet with location off scans for ever and finds nothing.
     *
     * Both halves are checked, because a tablet can report location on while
     * every provider behind it is off.
     */
    private static boolean locationServicesUsable(@NonNull Context context) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            return true;
        }

        try {
            LocationManager manager =
                    (LocationManager) context.getSystemService(Context.LOCATION_SERVICE);

            if (manager == null) {
                return true;
            }

            if (!LocationManagerCompat.isLocationEnabled(manager)) {
                return false;
            }

            return manager.isProviderEnabled(LocationManager.GPS_PROVIDER)
                    || manager.isProviderEnabled(LocationManager.NETWORK_PROVIDER);
        } catch (Throwable t) {
            return true;
        }
    }
}
