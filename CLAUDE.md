# gym-software: project rules for Claude

## Kiosk app changes must update the Downloads page

Gyms install the Android kiosk apps from **Downloads → Kiosk App** (`/kiosk-app`). Those builds
are served from the Download Center, not from the repo, so a source change nobody rebuilds never
reaches a tablet.

Whenever a change touches the Android wrapper in `android-kiosk-webview/` (manifest, Kotlin/Java,
resources, Gradle files, icons, flavors), the same piece of work must also update the downloads:

1. Set `versionName` in `android-kiosk-webview/version.properties` if gyms should see a new
   version. `versionCode` bumps itself on a successful publish. Never lower it.
2. Build every flavor with signing in place (`keystore.properties` or the `KIOSK_KEYSTORE_*`
   variables). An unsigned APK will not install.
   `cd android-kiosk-webview && ./gradlew assembleRelease`
   On this Windows machine set `JAVA_HOME="C:/Program Files/Android/Android Studio/jbr"` first.
3. That build runs `php artisan kiosk:publish-app` itself. It publishes to the local site, and to
   production only when `KIOSK_APP_PUBLISH_URL` and `KIOSK_APP_PUBLISH_TOKEN` are set on the
   building machine. Check they are set before building. If they are not, upload the five APKs
   at **Shop → Kiosk App** on the admin node instead.
4. Confirm the new version shows on `/kiosk-app` for a gym, then commit the bumped
   `version.properties` together with the change.

What does not need a rebuild: changes under `resources/js/kiosk` or the kiosk Blade views. The
APK is a WebView wrapper and loads those from the site.

The Windows kiosk service installer (`KS-Auto/`) is not distributed through `/kiosk-app`. This rule
does not cover it.

Full build and signing details: `android-kiosk-webview/README.md`, section 3b.
