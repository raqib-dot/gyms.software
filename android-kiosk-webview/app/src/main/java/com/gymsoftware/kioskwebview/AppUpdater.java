package com.gymsoftware.kioskwebview;

import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageInfo;
import android.content.pm.PackageInstaller;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;
import android.os.Handler;
import android.os.Looper;
import android.provider.Settings;
import android.text.TextUtils;
import android.util.Log;

import androidx.annotation.MainThread;
import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.core.content.FileProvider;
import androidx.core.content.pm.PackageInfoCompat;

import java.io.File;
import java.io.FileInputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Keeps this app up to date without anyone reinstalling it.
 *
 * A few times a day it asks the gym's own site whether there is a newer build
 * of this flavor, downloads it, checks it, and installs it over the top. An
 * update installed that way keeps the app's data, which is where the link to
 * the gym lives — so the tablet comes back on the same page, and nobody types
 * three words again.
 *
 * How much of that happens by itself is Android's decision, not ours. Two
 * things decide it: whether Android will install without asking (Android 12
 * and later, for an app updating itself), and whether the new build may put
 * the kiosk back on screen afterwards — replacing an app closes it, and from
 * Android 10 only "Display over other apps" lets it reopen itself.
 *
 *  - Both: the update installs itself in a quiet moment and the kiosk comes
 *    back. Nobody does anything.
 *  - Can reopen, but Android asks first: a bar is shown above the page.
 *    "Update now", then "Update" on Android's prompt, and the kiosk comes back.
 *  - Cannot reopen: the same bar, but "Update now" opens Android's installer
 *    screen instead, because that one ends on an "Open" button. A kiosk that
 *    closes and stays closed is worse than one that is a version behind, so
 *    nothing is ever installed unasked on these tablets.
 *
 * One updater per process: plugging in a USB reader can start a second
 * MainActivity, and two of these would download the same build twice.
 */
final class AppUpdater {

    /** The screen the updater talks to. Always called on the main thread. */
    interface Listener {
        /** A newer build is downloaded and checked, and needs someone to agree to it. */
        void onUpdateReady(@NonNull String versionName);

        /** Somebody agreed; the build has been handed to Android. */
        void onUpdateInstalling();

        /** The install did not go through and will be offered again. */
        void onUpdateFailed();

        /** Nothing to offer any more. */
        void onUpdateHidden();
    }

    static final String ACTION_INSTALL_STATUS = "com.gymsoftware.kioskwebview.APP_UPDATE_STATUS";

    private static final String TAG = "GymKioskUpdate";
    private static final String DOWNLOAD_DIR = "app-update";

    /** Matches the FileProvider in the manifest, which shares DOWNLOAD_DIR with Android's installer. */
    private static final String FILE_PROVIDER_SUFFIX = ".appupdate";
    private static final long IDLE_WATCH_MS = 30_000L;

    /** If Android never reports how an install went, stop waiting for it after this long. */
    private static final long INSTALL_REPORT_TIMEOUT_MS = 15L * 60L * 1000L;

    private static AppUpdater instance;

    private final Context app;
    private final AppUpdateStore store;
    private final AppUpdateClient client = new AppUpdateClient();
    private final ExecutorService worker = Executors.newSingleThreadExecutor();
    private final Handler main = new Handler(Looper.getMainLooper());
    private final AtomicBoolean checking = new AtomicBoolean(false);
    private final AtomicBoolean installing = new AtomicBoolean(false);

    @Nullable
    private Listener listener;
    private volatile long lastTouchAt = System.currentTimeMillis();
    private long snoozedUntil = 0L;
    private boolean lastInstallAttended = false;
    private boolean awaitingAndroidInstaller = false;

    private final Runnable tick = new Runnable() {
        @Override
        public void run() {
            checkIfDue();
            main.postDelayed(this, AppUpdatePolicy.TICK_MS);
        }
    };

    private final Runnable idleWatch = new Runnable() {
        @Override
        public void run() {
            if (installing.get() || !hasReadyBuild()) {
                return;
            }

            if (AppUpdatePolicy.isIdleEnough(System.currentTimeMillis(), lastTouchAt)) {
                install(false);
                return;
            }

            main.postDelayed(this, IDLE_WATCH_MS);
        }
    };

    private final Runnable installReportTimeout = () -> installing.set(false);

    private AppUpdater(@NonNull Context context) {
        this.app = context.getApplicationContext();
        this.store = new AppUpdateStore(app);
    }

    @NonNull
    static synchronized AppUpdater get(@NonNull Context context) {
        if (instance == null) {
            instance = new AppUpdater(context);
        }
        return instance;
    }

    // ── What the screen calls ────────────────────────────────────────────

    @MainThread
    void attach(@NonNull Listener screen) {
        listener = screen;

        main.removeCallbacks(tick);
        main.postDelayed(tick, AppUpdatePolicy.FIRST_CHECK_DELAY_MS);
    }

    @MainThread
    void detach(@NonNull Listener screen) {
        if (listener != screen) {
            return;
        }

        listener = null;
        main.removeCallbacks(tick);
        main.removeCallbacks(idleWatch);
    }

    /** Any touch on the kiosk. An unattended install waits until these stop. */
    void noteUserActivity() {
        lastTouchAt = System.currentTimeMillis();
    }

    /** Ask the gym's site for a newer build if it has been long enough since the last time. */
    @MainThread
    void checkIfDue() {
        if (installing.get()) {
            return;
        }

        if (!AppUpdatePolicy.isCheckDue(System.currentTimeMillis(), store.lastCheckAt())) {
            // Nothing to ask yet, but a build downloaded before a restart is
            // still waiting and the screen should say so.
            surfaceReadyBuild();
            return;
        }

        if (!checking.compareAndSet(false, true)) {
            return;
        }

        worker.execute(() -> {
            try {
                runCheck();
            } catch (Throwable t) {
                Log.w(TAG, "Update check failed", t);
            } finally {
                checking.set(false);
            }
        });
    }

    /** "Update now" on the bar. */
    @MainThread
    void installNow() {
        install(true);
    }

    /** "Later" on the bar: leave the screen alone until the next check comes round. */
    @MainThread
    void snooze() {
        snoozedUntil = System.currentTimeMillis() + AppUpdatePolicy.CHECK_INTERVAL_MS;
        if (listener != null) {
            listener.onUpdateHidden();
        }
    }

    // ── Checking and downloading (worker thread) ─────────────────────────

    private void runCheck() {
        String origin = linkedOrigin();
        String secret = UrlStore.getKioskSecret(app);

        // Not linked to a gym yet, or set up by hand without a secret: there
        // is nobody to ask. Nothing is recorded, so the first tick after the
        // tablet is linked asks straight away.
        if (origin == null || TextUtils.isEmpty(secret)) {
            return;
        }

        long now = System.currentTimeMillis();
        long installed = installedVersionCode();

        AppUpdateClient.Offer offer;
        try {
            offer = client.check(origin, secret.trim(), app.getString(R.string.kiosk_pairing_type), installed);
        } catch (Exception e) {
            Log.w(TAG, "Could not ask " + origin + " for updates: " + e.getMessage());
            store.setLastCheckAt(AppUpdatePolicy.lastCheckAfterFailure(now));
            return;
        }

        store.setLastCheckAt(now);

        if (offer == null || !AppUpdatePolicy.isNewer(offer.versionCode, installed)) {
            discardDownloads();
            store.clearReady();
            main.post(this::hideBar);
            return;
        }

        if (AppUpdatePolicy.shouldSkipVersion(offer.versionCode, store.failedVersionCode(), store.failures())) {
            Log.w(TAG, "Leaving build " + offer.versionCode + " alone after repeated failures: " + store.lastError());
            return;
        }

        File target = new File(downloadDir(), "kiosk-" + offer.versionCode + ".apk");
        boolean alreadyDownloaded = store.readyVersionCode() == offer.versionCode
                && target.isFile()
                && target.getAbsolutePath().equals(store.readyPath());

        if (!alreadyDownloaded) {
            discardDownloads();
            store.clearReady();
            Log.i(TAG, "Build " + offer.versionCode + " (" + offer.versionName + ") is on offer; this is build "
                    + installed + ". Downloading " + offer.sizeBytes + " bytes.");

            try {
                String sha256 = client.download(origin, secret.trim(), offer, target);
                verifyDownload(target, offer, sha256, installed);
            } catch (UnusableBuildException e) {
                // The file arrived but is not something this tablet can
                // install. Trying again would fetch the same bytes, so count it.
                deleteQuietly(target);
                store.recordFailure(offer.versionCode, String.valueOf(e.getMessage()));
                Log.w(TAG, "Downloaded build " + offer.versionCode + " cannot be used: " + e.getMessage());
                return;
            } catch (Exception e) {
                // A dropped connection is not the build's fault. Try again
                // soon — a few times, then at the ordinary pace.
                deleteQuietly(target);
                store.setLastCheckAt(AppUpdatePolicy.lastCheckAfterFailedDownload(now, store.recordFailedDownload()));
                Log.w(TAG, "Could not download build " + offer.versionCode + ": " + e.getMessage());
                return;
            }

            store.clearFailedDownloads();
            store.setReady(offer.versionCode, offer.versionName, target.getAbsolutePath());
            Log.i(TAG, "Build " + offer.versionCode + " is downloaded and checked.");
        }

        main.post(this::surfaceReadyBuild);
    }

    private void verifyDownload(File apk, AppUpdateClient.Offer offer, String sha256, long installed)
            throws UnusableBuildException {
        if (!AppUpdatePolicy.hashMatches(offer.sha256, sha256)) {
            throw new UnusableBuildException("the download does not match the published build");
        }

        PackageInfo info = app.getPackageManager().getPackageArchiveInfo(apk.getAbsolutePath(), 0);
        if (info == null) {
            throw new UnusableBuildException("the download is not an Android app");
        }

        // Installing another flavor's APK would not update this app — it would
        // put a second, unlinked one beside it.
        if (!app.getPackageName().equals(info.packageName)) {
            throw new UnusableBuildException("the download is for a different app (" + info.packageName + ")");
        }

        if (!AppUpdatePolicy.isNewer(PackageInfoCompat.getLongVersionCode(info), installed)) {
            throw new UnusableBuildException("the download is not newer than what is installed");
        }

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.N
                && info.applicationInfo != null
                && info.applicationInfo.minSdkVersion > Build.VERSION.SDK_INT) {
            throw new UnusableBuildException("the new build needs a newer Android than this tablet has");
        }
    }

    // ── Offering and installing ──────────────────────────────────────────

    @MainThread
    private void surfaceReadyBuild() {
        if (installing.get() || !hasReadyBuild()) {
            return;
        }

        if (!AppUpdatePolicy.isNewer(store.readyVersionCode(), installedVersionCode())) {
            // Already installed — by this updater, or by hand from Downloads.
            discardDownloads();
            store.clearReady();
            hideBar();
            return;
        }

        if (System.currentTimeMillis() < snoozedUntil) {
            return;
        }

        if (canInstallUnattended()) {
            main.removeCallbacks(idleWatch);
            main.post(idleWatch);
            return;
        }

        if (listener != null) {
            listener.onUpdateReady(store.readyVersionName());
        }
    }

    private void install(boolean attended) {
        File apk = readyFile();
        if (apk == null || !installing.compareAndSet(false, true)) {
            return;
        }

        if (attended && !canReopenItself()) {
            openAndroidInstaller(apk);
            return;
        }

        boolean unattended = !attended && canInstallUnattended();
        lastInstallAttended = attended;
        Log.i(TAG, "Handing build " + store.readyVersionCode() + " to Android"
                + (unattended ? " with nobody asked." : "; Android will ask whoever is at the tablet."));

        main.removeCallbacks(idleWatch);
        main.removeCallbacks(installReportTimeout);
        main.postDelayed(installReportTimeout, INSTALL_REPORT_TIMEOUT_MS);

        if (attended && listener != null) {
            listener.onUpdateInstalling();
        }

        worker.execute(() -> {
            try {
                commitInstallSession(apk, unattended);
            } catch (Exception e) {
                Log.w(TAG, "Could not hand the update to Android", e);
                main.post(() -> onInstallResult(PackageInstaller.STATUS_FAILURE, String.valueOf(e.getMessage())));
            }
        });
    }

    /**
     * Hand the build to Android's own installer screen.
     *
     * Replacing an app ends it, and from Android 10 an app with nothing on
     * screen may not open itself again. An install session leaves no screen
     * behind either — confirm it and the tablet is sitting on its home screen
     * with the kiosk closed. The installer screen is a separate app, so it
     * outlives this one and finishes on "Open", which is how whoever tapped
     * "Update now" gets the kiosk back.
     *
     * It reports nothing back. If the person backs out instead, this screen
     * comes to the front again and onScreenResumed() puts the bar back.
     */
    private void openAndroidInstaller(File apk) {
        Log.i(TAG, "Opening Android's installer for build " + store.readyVersionCode() + ".");
        awaitingAndroidInstaller = true;

        if (listener != null) {
            listener.onUpdateInstalling();
        }

        try {
            Uri uri = FileProvider.getUriForFile(app, app.getPackageName() + FILE_PROVIDER_SUFFIX, apk);
            Intent view = new Intent(Intent.ACTION_VIEW)
                    .setDataAndType(uri, "application/vnd.android.package-archive")
                    .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION | Intent.FLAG_ACTIVITY_NEW_TASK);
            app.startActivity(view);
        } catch (Exception e) {
            Log.w(TAG, "Could not open Android's installer", e);
            awaitingAndroidInstaller = false;
            onInstallResult(PackageInstaller.STATUS_FAILURE, String.valueOf(e.getMessage()));
        }
    }

    /**
     * The kiosk screen is in front again. If Android's installer was open,
     * the person left it without updating — had they updated, this process
     * would be gone — so offer the build again.
     */
    @MainThread
    void onScreenResumed(boolean mayCheck) {
        if (awaitingAndroidInstaller) {
            awaitingAndroidInstaller = false;
            installing.set(false);
            snoozedUntil = 0L;
            mayCheck = true;
        }

        if (mayCheck) {
            checkIfDue();
        }
    }

    private void commitInstallSession(File apk, boolean unattended) throws IOException {
        PackageInstaller installer = app.getPackageManager().getPackageInstaller();

        PackageInstaller.SessionParams params =
                new PackageInstaller.SessionParams(PackageInstaller.SessionParams.MODE_FULL_INSTALL);
        params.setAppPackageName(app.getPackageName());
        params.setSize(apk.length());
        if (unattended && Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            params.setRequireUserAction(PackageInstaller.SessionParams.USER_ACTION_NOT_REQUIRED);
        }

        int sessionId = installer.createSession(params);
        PackageInstaller.Session session = installer.openSession(sessionId);
        boolean committed = false;

        try {
            try (InputStream in = new FileInputStream(apk);
                 OutputStream out = session.openWrite("kiosk-update", 0, apk.length())) {
                byte[] chunk = new byte[64 * 1024];
                int read;
                while ((read = in.read(chunk)) != -1) {
                    out.write(chunk, 0, read);
                }
                session.fsync(out);
            }

            // Android fills this intent in with how the install went, so from
            // Android 12 it has to be mutable. It names our own receiver, which
            // is what Android 14 asks of a mutable one.
            Intent status = new Intent(app, AppUpdateReceiver.class).setAction(ACTION_INSTALL_STATUS);
            int flags = PendingIntent.FLAG_UPDATE_CURRENT;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                flags |= PendingIntent.FLAG_MUTABLE;
            }

            session.commit(PendingIntent.getBroadcast(app, sessionId, status, flags).getIntentSender());
            committed = true;
        } finally {
            if (!committed) {
                session.abandon();
            }
            session.close();
        }
    }

    /** How Android says the install went. Called by AppUpdateReceiver. */
    @MainThread
    void onInstallResult(int status, @Nullable String message) {
        installing.set(false);
        main.removeCallbacks(installReportTimeout);

        if (status == PackageInstaller.STATUS_SUCCESS) {
            // Rarely seen: updating this app ends this process first.
            discardDownloads();
            store.clearReady();
            store.clearFailures();
            hideBar();
            return;
        }

        if (status == PackageInstaller.STATUS_FAILURE_ABORTED) {
            // Android's prompt was closed without an answer. After "Update
            // now" that is usually a stray Back press — the first update also
            // detours through Settings, which is easy to back out of too far —
            // so the bar comes straight back and "Later" stays the only way to
            // put it off. With nobody asked, a closed prompt means Android
            // wanted a person after all; leave it until the next check rather
            // than raising the prompt again every quiet two minutes.
            if (lastInstallAttended) {
                snoozedUntil = 0L;
                surfaceReadyBuild();
            } else {
                snooze();
            }
            return;
        }

        long versionCode = store.readyVersionCode();
        store.recordFailure(versionCode, "status " + status + (TextUtils.isEmpty(message) ? "" : ": " + message));
        Log.w(TAG, "Update to build " + versionCode + " did not install: " + store.lastError());

        if (AppUpdatePolicy.shouldSkipVersion(versionCode, store.failedVersionCode(), store.failures())) {
            discardDownloads();
            store.clearReady();
            hideBar();
            return;
        }

        if (listener != null) {
            listener.onUpdateFailed();
        }
    }

    /**
     * The new build is running. Called by AppUpdateReceiver, in a fresh
     * process, so it works from the store alone.
     */
    static void onPackageReplaced(@NonNull Context context) {
        AppUpdateStore store = new AppUpdateStore(context);
        store.clearReady();
        store.clearFailures();

        File[] leftovers = new File(context.getCacheDir(), DOWNLOAD_DIR).listFiles();
        if (leftovers != null) {
            for (File file : leftovers) {
                deleteQuietly(file);
            }
        }
    }

    // ── Odds and ends ────────────────────────────────────────────────────

    /**
     * True when Android will let this app update itself with nobody tapping
     * anything, and let it reopen itself afterwards.
     */
    private boolean canInstallUnattended() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.S) {
            return false;
        }

        try {
            return app.getPackageManager().canRequestPackageInstalls() && canReopenItself();
        } catch (Exception e) {
            return false;
        }
    }

    /**
     * True when the new build will be allowed to put the kiosk back on screen
     * once the update has closed it: before Android 10 nothing stops it, and
     * from Android 10 "Display over other apps" is what lifts the restriction.
     */
    private boolean canReopenItself() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q) {
            return true;
        }

        try {
            return Settings.canDrawOverlays(app);
        } catch (Exception e) {
            return false;
        }
    }

    private boolean hasReadyBuild() {
        return readyFile() != null;
    }

    @Nullable
    private File readyFile() {
        String path = store.readyPath();
        if (store.readyVersionCode() <= 0L || TextUtils.isEmpty(path)) {
            return null;
        }

        File file = new File(path);
        return file.isFile() ? file : null;
    }

    /** The address this tablet was linked to: the stored page's, or failing that the base address. */
    @Nullable
    private String linkedOrigin() {
        String origin = AppUpdatePolicy.originOf(UrlStore.getAssociatedUrl(app));
        return origin != null ? origin : AppUpdatePolicy.originOf(UrlStore.getBaseUrl(app));
    }

    private long installedVersionCode() {
        try {
            PackageManager pm = app.getPackageManager();
            return PackageInfoCompat.getLongVersionCode(pm.getPackageInfo(app.getPackageName(), 0));
        } catch (Exception e) {
            // Unknown: claim the highest, so nothing is ever installed on a guess.
            return Long.MAX_VALUE;
        }
    }

    @NonNull
    private File downloadDir() {
        File dir = new File(app.getCacheDir(), DOWNLOAD_DIR);
        if (!dir.isDirectory() && !dir.mkdirs()) {
            Log.w(TAG, "Could not create " + dir);
        }
        return dir;
    }

    private void discardDownloads() {
        File[] files = downloadDir().listFiles();
        if (files == null) {
            return;
        }
        for (File file : files) {
            deleteQuietly(file);
        }
    }

    @MainThread
    private void hideBar() {
        if (listener != null) {
            listener.onUpdateHidden();
        }
    }

    private static void deleteQuietly(@Nullable File file) {
        if (file != null && file.exists() && !file.delete()) {
            Log.w(TAG, "Could not delete " + file);
        }
    }

    /** A download that arrived whole but must not be installed. */
    private static final class UnusableBuildException extends Exception {
        UnusableBuildException(String message) {
            super(message);
        }
    }
}
