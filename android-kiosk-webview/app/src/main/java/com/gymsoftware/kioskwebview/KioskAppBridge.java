package com.gymsoftware.kioskwebview;

import android.os.Handler;
import android.os.Looper;
import android.util.Log;
import android.webkit.JavascriptInterface;

import androidx.annotation.NonNull;

/**
 * What the gym's site may ask of the tablet itself: window.GymKioskApp.
 *
 * The till's Sign out button is the one thing here so far. A cashier pressing
 * it means "this tablet is done", and a tablet is done when it is back on the
 * three-word pairing screen, not on the staff sign-in page the site would
 * otherwise show. The page signs out of the site for itself first; it only
 * tells this app once that is on its way, and this app then forgets the gym.
 *
 * Nothing here is trusted on its own. The activity checks the page asking is
 * the gym's own site before it acts, and the page cannot read anything back:
 * every method answers with a JSON string or nothing, because that is all a
 * WebView JavaScript bridge can carry.
 */
final class KioskAppBridge {

    /** The name the page finds this under. */
    static final String JS_NAME = "GymKioskApp";

    private static final String TAG = "GymKioskApp";

    interface Listener {
        /** The page asked for the tablet to be signed out. Called on the main thread. */
        void onPageSignOut();
    }

    private final Listener listener;
    private final Handler main = new Handler(Looper.getMainLooper());

    KioskAppBridge(@NonNull Listener listener) {
        this.listener = listener;
    }

    /**
     * Forget the gym and go back to pairing. Answers at once; the tablet
     * leaves the page a moment later.
     */
    @JavascriptInterface
    public String signOut() {
        Log.i(TAG, "The page asked for this tablet to be signed out.");
        main.post(listener::onPageSignOut);
        return "{\"ok\":true}";
    }
}
