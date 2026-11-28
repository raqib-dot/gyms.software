package com.gymsoftware.kioskwebview;

import android.Manifest;
import android.app.Activity;
import android.app.Application;
import android.os.Build;
import android.webkit.WebView;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import com.stripe.stripeterminal.TerminalApplicationDelegate;

/**
 * The card reader seam for the flavors that take money.
 *
 * Check-in renews a membership, registration sells a joining fee and the till
 * sells everything else, so those three builds carry the Stripe Terminal SDK.
 * The check-out and classes builds get the stub of the same name instead.
 */
public final class CardReaderSupport {

    private CardReaderSupport() {
    }

    /**
     * The SDK keeps long-running work alive across the app's lifecycle and
     * wants telling when the process starts. Skipping this leaks it.
     */
    public static void onApplicationCreate(@NonNull Application application) {
        try {
            TerminalApplicationDelegate.onCreate(application);
        } catch (Throwable t) {
            // A tablet that cannot start the SDK must still show the kiosk.
            // Payments on the reader then report themselves unavailable.
        }
    }

    /** A bridge for this page, already starting up in the background. */
    @Nullable
    public static CardReaderBridge create(@NonNull Activity activity, @NonNull WebView webView) {
        StripeTerminalBridge bridge = new StripeTerminalBridge(activity, webView);
        bridge.start();

        return bridge;
    }

    /**
     * What the SDK needs granted before it will work.
     *
     * The split is Android 12's, and it is not ours to choose. Up to API 30 a
     * Bluetooth scan counted as finding out where you are, so it needed
     * location; from API 31 it does not, and Stripe's own manifest caps
     * ACCESS_FINE_LOCATION at 30 to say so. Asking for it above 30 anyway
     * would be asking for a permission the manifest no longer declares, which
     * Android refuses without even showing a prompt.
     *
     * BLUETOOTH and BLUETOOTH_ADMIN, which cover the older devices, are
     * granted at install and cannot be asked for at runtime.
     */
    @NonNull
    public static String[] runtimePermissions() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            return new String[]{
                    Manifest.permission.BLUETOOTH_SCAN,
                    Manifest.permission.BLUETOOTH_CONNECT,
            };
        }

        return new String[]{Manifest.permission.ACCESS_FINE_LOCATION};
    }

    /**
     * The names the page looks for this under.
     *
     * The till's React app was written against AndroidPosBridgeNative, so that
     * name has to stay. GymCardReader is the same object under a name that
     * reads correctly on a check-in kiosk, which is not a till.
     */
    @NonNull
    public static String[] javascriptInterfaceNames() {
        return new String[]{"AndroidPosBridgeNative", "GymCardReader"};
    }
}
