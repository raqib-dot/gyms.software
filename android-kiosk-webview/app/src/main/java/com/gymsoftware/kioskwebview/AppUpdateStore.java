package com.gymsoftware.kioskwebview;

import android.content.Context;
import android.content.SharedPreferences;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

/**
 * What the self-updater remembers between runs.
 *
 * Kept apart from kiosk_prefs on purpose: those hold the tablet's link to its
 * gym, and nothing the updater does — a failed download, a cleared cache —
 * should be able to touch them.
 */
final class AppUpdateStore {

    private static final String PREFS = "kiosk_update";
    private static final String KEY_LAST_CHECK_AT = "last_check_at";
    private static final String KEY_READY_VERSION_CODE = "ready_version_code";
    private static final String KEY_READY_VERSION_NAME = "ready_version_name";
    private static final String KEY_READY_PATH = "ready_path";
    private static final String KEY_FAILED_VERSION_CODE = "failed_version_code";
    private static final String KEY_FAILURES = "failures";
    private static final String KEY_LAST_ERROR = "last_error";
    private static final String KEY_FAILED_DOWNLOADS = "failed_downloads";

    private final SharedPreferences prefs;

    AppUpdateStore(@NonNull Context context) {
        this.prefs = context.getApplicationContext().getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    long lastCheckAt() {
        return prefs.getLong(KEY_LAST_CHECK_AT, 0L);
    }

    void setLastCheckAt(long timeMs) {
        prefs.edit().putLong(KEY_LAST_CHECK_AT, timeMs).apply();
    }

    /** The build that has been downloaded and checked, and is waiting to be installed. 0 when none. */
    long readyVersionCode() {
        return prefs.getLong(KEY_READY_VERSION_CODE, 0L);
    }

    @NonNull
    String readyVersionName() {
        return prefs.getString(KEY_READY_VERSION_NAME, "");
    }

    @Nullable
    String readyPath() {
        return prefs.getString(KEY_READY_PATH, null);
    }

    void setReady(long versionCode, @NonNull String versionName, @NonNull String path) {
        prefs.edit()
                .putLong(KEY_READY_VERSION_CODE, versionCode)
                .putString(KEY_READY_VERSION_NAME, versionName)
                .putString(KEY_READY_PATH, path)
                .apply();
    }

    void clearReady() {
        prefs.edit()
                .remove(KEY_READY_VERSION_CODE)
                .remove(KEY_READY_VERSION_NAME)
                .remove(KEY_READY_PATH)
                .apply();
    }

    long failedVersionCode() {
        return prefs.getLong(KEY_FAILED_VERSION_CODE, 0L);
    }

    int failures() {
        return prefs.getInt(KEY_FAILURES, 0);
    }

    @NonNull
    String lastError() {
        return prefs.getString(KEY_LAST_ERROR, "");
    }

    /** Failures are counted per build, so a newly published one starts from nothing. */
    void recordFailure(long versionCode, @NonNull String message) {
        int failures = failedVersionCode() == versionCode ? failures() + 1 : 1;

        prefs.edit()
                .putLong(KEY_FAILED_VERSION_CODE, versionCode)
                .putInt(KEY_FAILURES, failures)
                .putString(KEY_LAST_ERROR, message)
                .apply();
    }

    void clearFailures() {
        prefs.edit()
                .remove(KEY_FAILED_VERSION_CODE)
                .remove(KEY_FAILURES)
                .remove(KEY_LAST_ERROR)
                .apply();
    }

    /** Downloads that did not finish, one after another. Returns the new count. */
    int recordFailedDownload() {
        int failed = prefs.getInt(KEY_FAILED_DOWNLOADS, 0) + 1;
        prefs.edit().putInt(KEY_FAILED_DOWNLOADS, failed).apply();
        return failed;
    }

    void clearFailedDownloads() {
        prefs.edit().remove(KEY_FAILED_DOWNLOADS).apply();
    }
}
