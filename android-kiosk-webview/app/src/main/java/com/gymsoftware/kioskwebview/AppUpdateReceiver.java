package com.gymsoftware.kioskwebview;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageInstaller;
import android.os.Handler;
import android.os.Looper;
import android.util.Log;

/**
 * Hears two things about an app update.
 *
 * While installing: Android reports each step here. Most tablets answer the
 * first step with "ask the person", and hand over the prompt to show them.
 *
 * After installing: the new build starts with nothing on screen, because
 * replacing an app ends it. MY_PACKAGE_REPLACED is the new build's first
 * chance to run, so that is where the kiosk is brought back.
 */
public class AppUpdateReceiver extends BroadcastReceiver {

    private static final String TAG = "GymKioskUpdate";

    @Override
    public void onReceive(Context context, Intent intent) {
        if (context == null || intent == null || intent.getAction() == null) {
            return;
        }

        if (Intent.ACTION_MY_PACKAGE_REPLACED.equals(intent.getAction())) {
            Log.i(TAG, "A new build of this app is in place. Reopening the kiosk.");
            AppUpdater.onPackageReplaced(context);
            reopenKiosk(context);
            return;
        }

        if (AppUpdater.ACTION_INSTALL_STATUS.equals(intent.getAction())) {
            onInstallStatus(context, intent);
        }
    }

    private void onInstallStatus(Context context, Intent intent) {
        int status = intent.getIntExtra(PackageInstaller.EXTRA_STATUS, PackageInstaller.STATUS_FAILURE);

        if (status == PackageInstaller.STATUS_PENDING_USER_ACTION) {
            Intent prompt = intent.getParcelableExtra(Intent.EXTRA_INTENT);
            if (prompt == null) {
                report(context, PackageInstaller.STATUS_FAILURE, "Android gave no prompt to show");
                return;
            }

            try {
                // The kiosk is on screen, so Android allows this even where it
                // stops apps opening things from the background.
                prompt.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                context.startActivity(prompt);
            } catch (Exception e) {
                Log.w(TAG, "Could not show Android's update prompt", e);
                report(context, PackageInstaller.STATUS_FAILURE, String.valueOf(e.getMessage()));
            }

            return;
        }

        report(context, status, intent.getStringExtra(PackageInstaller.EXTRA_STATUS_MESSAGE));
    }

    private static void report(Context context, int status, String message) {
        AppUpdater updater = AppUpdater.get(context);
        new Handler(Looper.getMainLooper()).post(() -> updater.onInstallResult(status, message));
    }

    /**
     * Bring the kiosk back after an update.
     *
     * From Android 10 an app with nothing on screen may not open a screen by
     * itself unless the tablet has "Display over other apps" switched on for
     * it, so this can be refused — quietly, with no exception. That is why an
     * update nobody is asked about is only attempted where that is granted.
     * After a prompted update the person presses Android's own "Open".
     */
    private static void reopenKiosk(Context context) {
        try {
            Intent launch = context.getPackageManager().getLaunchIntentForPackage(context.getPackageName());
            if (launch == null) {
                return;
            }

            launch.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            context.startActivity(launch);
        } catch (Exception e) {
            Log.w(TAG, "Could not reopen the kiosk after an update", e);
        }
    }
}
