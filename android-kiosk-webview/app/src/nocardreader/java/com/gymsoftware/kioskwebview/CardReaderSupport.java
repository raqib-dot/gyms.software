package com.gymsoftware.kioskwebview;

import android.app.Activity;
import android.app.Application;
import android.webkit.WebView;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

/**
 * The card reader seam for the flavors that take no money.
 *
 * A check-out screen and a classes kiosk never charge anybody, so they are
 * built without the Stripe Terminal SDK — which keeps them off the SDK's
 * API 26 floor and lets an older tablet go on running them. This class has
 * the same name as the real one in src/cardreader, so MainActivity calls the
 * same code either way and only one of the two is ever compiled in.
 */
public final class CardReaderSupport {

    private CardReaderSupport() {
    }

    /** Nothing to start: this build has no Terminal SDK in it. */
    public static void onApplicationCreate(@NonNull Application application) {
    }

    /** No reader on this kind of kiosk, so nothing to hand the page. */
    @Nullable
    public static CardReaderBridge create(@NonNull Activity activity, @NonNull WebView webView) {
        return null;
    }

    /** These builds ask for no Bluetooth or location permission. */
    @NonNull
    public static String[] runtimePermissions() {
        return new String[0];
    }

    /**
     * Never used, because create() hands back nothing to register. It exists
     * so MainActivity has one code path for all five flavors.
     */
    @NonNull
    public static String[] javascriptInterfaceNames() {
        return new String[0];
    }
}
