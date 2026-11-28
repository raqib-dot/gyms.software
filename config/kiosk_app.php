<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Android kiosk app builds
    |--------------------------------------------------------------------------
    |
    | Settings for `php artisan kiosk:publish-app`, which takes the APKs Gradle
    | just built and puts them on the gym-facing downloads page.
    |
    */

    // Where Gradle writes its APKs. Relative paths resolve from the repo root.
    'build_output_path' => env('KIOSK_APP_BUILD_PATH', 'android-kiosk-webview/app/build/outputs/apk'),

    // Which build type to publish when the command is run without --build-type.
    'default_build_type' => env('KIOSK_APP_BUILD_TYPE', 'release'),

    /*
    | The remote site a local build is pushed to, e.g. the live admin node.
    | Both are blank by default: with no URL the command only publishes
    | locally, and with no token the upload endpoint refuses every request.
    | Set these on the machine that compiles, never in the repo.
    */
    'publish_url' => env('KIOSK_APP_PUBLISH_URL'),
    'publish_token' => env('KIOSK_APP_PUBLISH_TOKEN'),

    // Upload timeout in seconds. A release APK over a slow line needs room.
    'publish_timeout' => (int) env('KIOSK_APP_PUBLISH_TIMEOUT', 300),

];
