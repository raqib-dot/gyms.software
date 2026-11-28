package com.gymsoftware.kioskwebview;

import android.app.Application;

/**
 * Process-level setup for the kiosk app.
 *
 * Only the flavors that take card payments declare this in their manifest —
 * see src/cardreader/AndroidManifest.xml. It exists because the Stripe
 * Terminal SDK is lifecycle aware and has to be told when the process starts,
 * or its long-running work leaks. Everything it does is behind
 * CardReaderSupport, which is a no-op in the builds without the SDK, so this
 * class compiles for all five flavors either way.
 */
public class KioskApplication extends Application {

    @Override
    public void onCreate() {
        super.onCreate();
        CardReaderSupport.onApplicationCreate(this);
    }
}
