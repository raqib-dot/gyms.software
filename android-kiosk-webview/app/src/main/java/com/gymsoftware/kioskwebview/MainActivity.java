package com.gymsoftware.kioskwebview;

import android.Manifest;
import android.annotation.SuppressLint;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.graphics.Bitmap;
import android.hardware.usb.UsbDevice;
import android.hardware.usb.UsbManager;
import android.os.Bundle;
import android.text.InputType;
import android.text.TextUtils;
import android.util.Log;
import android.view.MotionEvent;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.PermissionRequest;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.EditText;
import android.widget.FrameLayout;
import android.widget.TextView;

import androidx.annotation.NonNull;
import androidx.appcompat.app.AlertDialog;
import androidx.appcompat.app.AppCompatActivity;
import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;
import androidx.core.graphics.Insets;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowInsetsCompat;

import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

public class MainActivity extends AppCompatActivity implements AppUpdater.Listener {

    private static final String TAG = "GymKioskMain";
    private static final String ACTION_USB_PERMISSION = "com.gymsoftware.kioskwebview.USB_PERMISSION";

    private static final int REQ_PERMS = 1001;
    private static final int REQ_SETUP = 2001;

    private WebView webView;
    private CardReaderBridge cardReaderBridge;
    private PosPrinterBridge printerBridge;
    private RelayGatewayClient relayGatewayClient;
    private UsbManager usbManager;
    private BroadcastReceiver usbPermissionReceiver;

    private AppUpdater appUpdater;
    private final long createdAt = System.currentTimeMillis();
    private View updateBar;
    private TextView updateBarText;
    private Button updateBarNow;
    private Button updateBarLater;

    private boolean setupInFlight = false;
    private boolean urlExpiredDialogShowing = false;

    // The hidden admin menu: eight taps in the bottom-right corner, then the
    // gym's kiosk admin PIN. The corner is big enough that a finger tapping
    // the same spot eight times stays inside it, and never more than a
    // quarter of the screen so a small tablet is not swamped.
    private static final float ADMIN_CORNER_DP = 160f;
    private static final float ADMIN_CORNER_MAX_FRACTION = 0.25f;
    private final KioskAdminGate adminGate = new KioskAdminGate();
    private final KioskAdminPinClient adminPinClient = new KioskAdminPinClient();
    private ExecutorService adminExecutor;
    private boolean adminDialogShowing = false;

    // Set when the page posts to /logout; the next page to start sends the
    // tablet back to pairing. Written on WebView's network thread.
    private volatile boolean signOutPending = false;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        if (getResources().getBoolean(R.bool.kiosk_prints_receipts)) {
            // A receipt is printed from a picture of a page that is never on
            // screen, and Android only draws the visible part of a page unless
            // told otherwise. It has to be told before the first WebView exists.
            WebView.enableSlowWholeDocumentDraw();
        }
        setContentView(R.layout.activity_main);

        webView = findViewById(R.id.webview);
        relayGatewayClient = new RelayGatewayClient();
        usbManager = (UsbManager) getSystemService(Context.USB_SERVICE);

        requestRuntimePermissionsIfNeeded();
        installUsbPermissionReceiver();
        requestFingerprintUsbPermissionIfNeeded();
        configureWebView(webView);

        // Expose DigitalPersona bridge to page as: window.DigitalPersona
        webView.addJavascriptInterface(new DigitalPersonaBridge(getApplicationContext(), webView), "DigitalPersona");
        installRelayBridge();
        installCardReaderBridge();
        installPrinterBridge();
        webView.addJavascriptInterface(new KioskAppBridge(this::onPageSignOut), KioskAppBridge.JS_NAME);
        installUpdateBar();

        String url = currentKioskUrl();
        if (url == null || url.trim().isEmpty()) {
            openSetup();
            return;
        }

        openKiosk(url);
    }

    /**
     * Open the kiosk address. The till also gets the licence secret in a
     * header, which is what signs this tablet in without a staff password.
     */
    private void openKiosk(String url) {
        webView.loadUrl(url, KioskSetupFlow.tillSignInHeaders(
                url,
                UrlStore.getKioskSecret(this),
                getString(R.string.kiosk_entry_path)
        ));
    }

    /**
     * The stored address, moved on to where this build opens if it has moved.
     *
     * Only the POS flavor has anywhere to move to: a till linked before /pos
     * existed still holds the old kiosk POS page. Nothing else in the stored
     * details is touched — the secret stays, and it is what lets this tablet
     * keep asking for updates — so the tablet arrives on the new till without
     * being linked again.
     */
    private String currentKioskUrl() {
        String stored = UrlStore.getAssociatedUrl(this);
        String current = KioskSetupFlow.entryUrlForStoredUrl(stored, getString(R.string.kiosk_entry_path));

        if (current != null && !current.equals(stored)) {
            Log.i(TAG, "Moved the stored kiosk address to " + current);
            UrlStore.setAssociatedUrl(this, current);
        }

        return current;
    }

    // ── App updates ──────────────────────────────────────────────────────

    private void installUpdateBar() {
        updateBar = findViewById(R.id.updateBar);
        updateBarText = findViewById(R.id.updateBarText);
        updateBarNow = findViewById(R.id.updateBarNow);
        updateBarLater = findViewById(R.id.updateBarLater);

        appUpdater = AppUpdater.get(this);
        updateBarNow.setOnClickListener(v -> appUpdater.installNow());
        updateBarLater.setOnClickListener(v -> appUpdater.snooze());
        appUpdater.attach(this);
    }

    @Override
    public void onUpdateReady(@NonNull String versionName) {
        showUpdateBar(versionName.trim().isEmpty()
                ? getString(R.string.update_ready_no_version)
                : getString(R.string.update_ready, versionName.trim()), true);
    }

    @Override
    public void onUpdateInstalling() {
        showUpdateBar(getString(R.string.update_installing), false);
    }

    @Override
    public void onUpdateFailed() {
        showUpdateBar(getString(R.string.update_failed), true);
    }

    @Override
    public void onUpdateHidden() {
        if (updateBar != null) {
            updateBar.setVisibility(View.GONE);
        }
    }

    private void showUpdateBar(String text, boolean canAct) {
        if (updateBar == null || isFinishing() || isDestroyed()) {
            return;
        }

        updateBarText.setText(text);
        updateBarNow.setEnabled(canAct);
        updateBarLater.setEnabled(canAct);
        updateBar.setVisibility(View.VISIBLE);
    }

    @Override
    public boolean dispatchTouchEvent(MotionEvent event) {
        // An update nobody is asked about waits until the screen has been left
        // alone for a while, so it never interrupts a sign-in or a sale.
        if (appUpdater != null) {
            appUpdater.noteUserActivity();
        }
        if (event.getActionMasked() == MotionEvent.ACTION_DOWN) {
            noteAdminCornerTap(event);
        }
        return super.dispatchTouchEvent(event);
    }

    // ── Hidden admin menu ────────────────────────────────────────────────

    private void noteAdminCornerTap(MotionEvent event) {
        if (adminDialogShowing || setupInFlight) {
            return;
        }

        View root = getWindow().getDecorView();
        int width = root.getWidth();
        int height = root.getHeight();

        // A navigation bar along the bottom or right edge sits over the window,
        // and taps on it never reach the app. Measure the corner from the edge
        // of the screen the page actually gets, just above or beside the bar.
        WindowInsetsCompat insets = ViewCompat.getRootWindowInsets(root);
        if (insets != null) {
            Insets bars = insets.getInsets(WindowInsetsCompat.Type.systemBars());
            width -= bars.right;
            height -= bars.bottom;
        }

        float corner = Math.min(
                ADMIN_CORNER_DP * getResources().getDisplayMetrics().density,
                Math.min(width, height) * ADMIN_CORNER_MAX_FRACTION);
        if (adminGate.onTap(event.getX(), event.getY(), width, height, corner, System.currentTimeMillis())) {
            showAdminPinPrompt();
        }
    }

    private void showAdminPinPrompt() {
        if (isFinishing() || isDestroyed()) {
            return;
        }

        String origin = AppUpdatePolicy.originOf(UrlStore.getAssociatedUrl(this));
        String secret = UrlStore.getKioskSecret(this);
        if (origin == null || TextUtils.isEmpty(secret)) {
            // Set up by hand without a secret, so there is no gym to ask.
            // Nothing to protect either: offer the menu straight away.
            showAdminMenu();
            return;
        }

        EditText pinInput = new EditText(this);
        pinInput.setInputType(InputType.TYPE_CLASS_NUMBER | InputType.TYPE_NUMBER_VARIATION_PASSWORD);
        pinInput.setHint(R.string.admin_pin_hint);
        pinInput.setSingleLine(true);

        FrameLayout box = new FrameLayout(this);
        int pad = Math.round(20 * getResources().getDisplayMetrics().density);
        box.setPadding(pad, pad / 2, pad, 0);
        box.addView(pinInput);

        adminDialogShowing = true;
        AlertDialog dialog = new AlertDialog.Builder(this)
                .setTitle(R.string.admin_title)
                .setMessage(R.string.admin_pin_message)
                .setView(box)
                .setPositiveButton(R.string.admin_pin_unlock, null)
                .setNegativeButton(android.R.string.cancel, null)
                .setOnDismissListener(d -> adminDialogShowing = false)
                .create();

        dialog.setOnShowListener(d -> {
            Button unlock = dialog.getButton(AlertDialog.BUTTON_POSITIVE);
            unlock.setOnClickListener(v -> {
                String pin = pinInput.getText().toString().trim();
                if (pin.isEmpty()) {
                    pinInput.setError(getString(R.string.admin_pin_hint));
                    return;
                }

                unlock.setEnabled(false);
                dialog.setMessage(getString(R.string.admin_pin_checking));
                adminExecutor().execute(() -> {
                    KioskAdminPinClient.Result result = adminPinClient.verify(origin, secret.trim(), pin);
                    runOnUiThread(() -> {
                        if (!dialog.isShowing()) {
                            return;
                        }
                        if (result.accepted) {
                            dialog.dismiss();
                            showAdminMenu();
                            return;
                        }
                        unlock.setEnabled(true);
                        pinInput.setText("");
                        dialog.setMessage(result.message);
                    });
                });
            });
        });

        dialog.show();
    }

    private void showAdminMenu() {
        if (isFinishing() || isDestroyed()) {
            return;
        }

        adminDialogShowing = true;
        new AlertDialog.Builder(this)
                .setTitle(R.string.admin_title)
                .setItems(new CharSequence[]{
                        getString(R.string.admin_sign_out),
                        getString(R.string.admin_reload),
                }, (d, which) -> {
                    if (which == 0) {
                        confirmAdminSignOut();
                    } else if (webView != null) {
                        webView.reload();
                    }
                })
                .setNegativeButton(R.string.admin_close, null)
                .setOnDismissListener(d -> adminDialogShowing = false)
                .show();
    }

    private void confirmAdminSignOut() {
        if (isFinishing() || isDestroyed()) {
            return;
        }

        adminDialogShowing = true;
        new AlertDialog.Builder(this)
                .setTitle(R.string.admin_sign_out_title)
                .setMessage(R.string.admin_sign_out_message)
                .setPositiveButton(R.string.admin_sign_out, (d, w) -> signOutKiosk())
                .setNegativeButton(android.R.string.cancel, null)
                .setOnDismissListener(d -> adminDialogShowing = false)
                .show();
    }

    private ExecutorService adminExecutor() {
        if (adminExecutor == null) {
            adminExecutor = Executors.newSingleThreadExecutor();
        }
        return adminExecutor;
    }

    /**
     * The page pressed Sign out and asked for the tablet back on pairing
     * (window.GymKioskApp.signOut). Only the gym's own page is listened to:
     * anything the site embeds from elsewhere shares the bridge but not the
     * address.
     */
    private void onPageSignOut() {
        if (isFinishing() || isDestroyed() || webView == null) {
            return;
        }

        String pageUrl = webView.getUrl();
        if (!KioskAdminGate.isOwnSite(pageUrl, UrlStore.getAssociatedUrl(this))) {
            Log.w(TAG, "Ignored a sign-out asked for by a page that is not the gym's site: " + pageUrl);
            return;
        }

        signOutKiosk();
    }

    /**
     * Forget the gym and go back to the three-word pairing screen.
     *
     * The licence is not revoked, so the gym's other tablets and this
     * licence's secret carry on; this tablet just no longer holds it. Cookies
     * go too, or the till would sign the tablet straight back in from the
     * one it left behind. Page storage is kept: the till keeps sales it could
     * not send yet there, and they must survive the tablet being re-paired.
     */
    private void signOutKiosk() {
        signOutPending = false;
        if (setupInFlight) {
            return;
        }

        Log.i(TAG, "Signing this tablet out and returning to pairing.");
        UrlStore.clearKioskDetails(this);

        CookieManager cookies = CookieManager.getInstance();
        cookies.removeAllCookies(null);
        cookies.flush();

        if (webView != null) {
            webView.stopLoading();
            webView.loadUrl("about:blank");
            webView.clearHistory();
        }

        openSetup();
    }

    @Override
    protected void onResume() {
        super.onResume();
        // Coming back from Android's installer or its "install unknown apps"
        // switch. Not on the way in: the first check is left until the kiosk
        // page has had the network to itself for a moment.
        boolean justLaunched = System.currentTimeMillis() - createdAt < AppUpdatePolicy.FIRST_CHECK_DELAY_MS;
        if (appUpdater != null) {
            appUpdater.onScreenResumed(!justLaunched);
        }
    }

    @Override
    protected void onPause() {
        super.onPause();
        // The till keeps a cashier signed in with a session cookie, and WebView
        // writes cookies to disk in its own time. Flushing here means a tablet
        // that is switched off at the wall still has them in the morning.
        CookieManager.getInstance().flush();
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        requestFingerprintUsbPermissionIfNeeded();
    }

    private void installUsbPermissionReceiver() {
        if (usbPermissionReceiver != null) {
            return;
        }

        usbPermissionReceiver = new BroadcastReceiver() {
            @Override
            public void onReceive(Context context, Intent intent) {
                if (intent == null || !ACTION_USB_PERMISSION.equals(intent.getAction())) {
                    return;
                }

                UsbDevice device = intent.getParcelableExtra(UsbManager.EXTRA_DEVICE);
                boolean granted = intent.getBooleanExtra(UsbManager.EXTRA_PERMISSION_GRANTED, false);
                Log.i(TAG, "Fingerprint USB permission " + (granted ? "granted" : "denied")
                        + " for " + (device == null ? "unknown device" : device.getDeviceName()));
            }
        };

        IntentFilter filter = new IntentFilter(ACTION_USB_PERMISSION);
        ContextCompat.registerReceiver(this, usbPermissionReceiver, filter, ContextCompat.RECEIVER_NOT_EXPORTED);
    }

    private void requestFingerprintUsbPermissionIfNeeded() {
        Log.i(TAG, "Fingerprint USB scan: " + DigitalPersonaUsbPermission.describeDevices(usbManager));
        boolean requested = DigitalPersonaUsbPermission.requestPermissionIfNeeded(this, usbManager, ACTION_USB_PERMISSION);
        if (requested) {
            Log.i(TAG, "Requested USB permission for DigitalPersona fingerprint reader.");
        }
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);

        if (requestCode != REQ_SETUP) {
            return;
        }

        setupInFlight = false;

        if (resultCode != RESULT_OK || data == null) {
            // No URL configured; nothing useful to show.
            finish();
            return;
        }

        String url = data.getStringExtra(SetupActivity.EXTRA_URL);
        if (url == null || url.trim().isEmpty()) {
            finish();
            return;
        }

        String baseUrl = data.getStringExtra(SetupActivity.EXTRA_BASE_URL);
        String setupCode = data.getStringExtra(SetupActivity.EXTRA_SETUP_CODE);
        String secret = data.getStringExtra(SetupActivity.EXTRA_SECRET);
        String relayGatewayUrl = data.getStringExtra(SetupActivity.EXTRA_RELAY_GATEWAY_URL);
        String relayGatewayToken = data.getStringExtra(SetupActivity.EXTRA_RELAY_GATEWAY_TOKEN);
        String terminalId = data.getStringExtra(SetupActivity.EXTRA_TERMINAL_ID);
        String relayTopicPrefix = data.getStringExtra(SetupActivity.EXTRA_RELAY_TOPIC_PREFIX);
        int relayChannel = data.getIntExtra(SetupActivity.EXTRA_RELAY_CHANNEL, RelaySettings.DEFAULT_CHANNEL);
        int relayPulseMs = data.getIntExtra(SetupActivity.EXTRA_RELAY_PULSE_MS, RelaySettings.DEFAULT_PULSE_MS);
        String relayContactMode = data.getStringExtra(SetupActivity.EXTRA_RELAY_CONTACT_MODE);

        UrlStore.setKioskCredentials(this, url, baseUrl, setupCode, secret);
        UrlStore.setRelaySettings(
                this,
                relayGatewayUrl,
                relayGatewayToken,
                terminalId,
                relayTopicPrefix,
                relayChannel,
                relayPulseMs,
                relayContactMode
        );
        installRelayBridge();
        openKiosk(url);
    }

    /**
     * Hand the page a Bluetooth card reader, on the builds that have one.
     *
     * Null on a check-out or classes kiosk: those take no money and are built
     * without the Terminal SDK. The page checks for the bridge method it needs
     * before using it, so nothing there has to know which build it is on.
     */
    private void installCardReaderBridge() {
        cardReaderBridge = CardReaderSupport.create(this, webView);
        if (cardReaderBridge == null) {
            return;
        }

        for (String name : CardReaderSupport.javascriptInterfaceNames()) {
            webView.addJavascriptInterface(cardReaderBridge, name);
        }
    }

    /**
     * Hand the till page a receipt printer and a cash drawer.
     *
     * Only on the POS build. The other kiosks print nothing, so they are left
     * exactly as they were.
     */
    private void installPrinterBridge() {
        if (!getResources().getBoolean(R.bool.kiosk_prints_receipts)) {
            return;
        }

        try {
            printerBridge = new PosPrinterBridge(this, webView);
            webView.addJavascriptInterface(printerBridge, PosPrinterBridge.JS_NAME);
            printerBridge.start();
        } catch (Throwable t) {
            // A till that cannot print must still open and take money. The
            // page finds no printer bridge and carries on without one.
            Log.w(TAG, "The receipt printer could not be set up", t);
            printerBridge = null;
        }
    }

    private void requestRuntimePermissionsIfNeeded() {
        // Camera is needed because kiosk pages capture a webcam image for audit.
        // Record audio is sometimes requested by WebView getUserMedia flows even if audio is false.
        // The card reader flavors add Bluetooth and location on top: the Stripe
        // Terminal SDK will not work without location, and cannot see a reader
        // without Bluetooth. The other flavors add nothing.
        String[] readerPerms = CardReaderSupport.runtimePermissions();
        String[] perms = new String[2 + readerPerms.length];
        perms[0] = Manifest.permission.CAMERA;
        perms[1] = Manifest.permission.RECORD_AUDIO;
        System.arraycopy(readerPerms, 0, perms, 2, readerPerms.length);

        boolean need = false;
        for (String p : perms) {
            if (ContextCompat.checkSelfPermission(this, p) != android.content.pm.PackageManager.PERMISSION_GRANTED) {
                need = true;
                break;
            }
        }

        if (need) {
            ActivityCompat.requestPermissions(this, perms, REQ_PERMS);
        }
    }

    @SuppressLint({"SetJavaScriptEnabled"})
    private void configureWebView(WebView wv) {
        WebSettings s = wv.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setMediaPlaybackRequiresUserGesture(false);
        s.setLoadsImagesAutomatically(true);
        s.setUseWideViewPort(true);
        s.setLoadWithOverviewMode(true);

        // Kiosk ergonomics
        wv.setKeepScreenOn(true);

        wv.setWebViewClient(new KioskWebViewClient());
        wv.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onPermissionRequest(final PermissionRequest request) {
                // Auto-grant WebView media permissions (camera/mic) to allow the kiosk page's getUserMedia.
                // NOTE: this does not bypass Android runtime permissions.
                runOnUiThread(() -> request.grant(request.getResources()));
            }
        });
    }

    private void installRelayBridge() {
        if (webView == null || relayGatewayClient == null) {
            return;
        }

        webView.removeJavascriptInterface("GymKioskRelay");
        webView.addJavascriptInterface(
                new KioskRelayBridge(RelaySettings.fromStore(this), relayGatewayClient),
                "GymKioskRelay"
        );
    }

    private void injectRelayFetchBridge(WebView view) {
        if (view == null) {
            return;
        }

        RelaySettings settings = RelaySettings.fromStore(this);
        view.evaluateJavascript(KioskRelayScript.build(settings.getTerminalId()), null);
    }

    private void openSetup() {
        if (setupInFlight) {
            return;
        }

        setupInFlight = true;
        startActivityForResult(new Intent(this, SetupActivity.class), REQ_SETUP);
    }

    private void onKioskUrlExpired404(String failingUrl) {
        if (setupInFlight || urlExpiredDialogShowing) {
            return;
        }
        urlExpiredDialogShowing = true;

        // Ensure subsequent launches immediately return to setup.
        UrlStore.clearKioskDetails(this);

        if (webView != null) {
            webView.stopLoading();
            webView.loadUrl("about:blank");
        }

        runOnUiThread(() -> {
            if (isFinishing() || isDestroyed()) {
                return;
            }

            new AlertDialog.Builder(this)
                    .setTitle("Secret is invalid")
                    .setMessage("This kiosk link returned 404. The secret/link has likely been rotated.\n\nSaved kiosk details were removed. Scan the terminal URL QR and secret QR again to reconnect.\n\n" + failingUrl)
                    .setCancelable(false)
                    .setPositiveButton("Re-link kiosk", (d, w) -> {
                        urlExpiredDialogShowing = false;
                        openSetup();
                    })
                    .show();
        });
    }

    private static String normalizeUrlForCompare(String url) {
        if (url == null) {
            return null;
        }

        String s = url.trim();
        int hash = s.indexOf('#');
        if (hash >= 0) {
            s = s.substring(0, hash);
        }
        int q = s.indexOf('?');
        if (q >= 0) {
            s = s.substring(0, q);
        }
        while (s.endsWith("/")) {
            s = s.substring(0, s.length() - 1);
        }
        return s;
    }

    private boolean isStoredKioskUrl(String failingUrl) {
        String stored = UrlStore.getAssociatedUrl(this);
        if (TextUtils.isEmpty(stored) || TextUtils.isEmpty(failingUrl)) {
            return false;
        }

        String a = normalizeUrlForCompare(stored);
        String b = normalizeUrlForCompare(failingUrl);
        return a != null && a.equals(b);
    }

    private final class KioskWebViewClient extends WebViewClient {
        @Override
        public WebResourceResponse shouldInterceptRequest(WebView view, WebResourceRequest request) {
            // Only noticed here, never answered: the sign-out still has to
            // reach the site. This runs off the main thread.
            if (request != null && request.isForMainFrame() && KioskAdminGate.isSignOut(
                    request.getMethod(),
                    String.valueOf(request.getUrl()),
                    UrlStore.getAssociatedUrl(MainActivity.this))) {
                signOutPending = true;
            }
            return super.shouldInterceptRequest(view, request);
        }

        @Override
        public void onPageStarted(WebView view, String url, Bitmap favicon) {
            super.onPageStarted(view, url, favicon);
            // The site has answered the sign-out by now. What it answered
            // with is its staff sign-in page, which is not for this tablet.
            if (signOutPending) {
                signOutKiosk();
            }
        }

        @Override
        public void onPageFinished(WebView view, String url) {
            super.onPageFinished(view, url);
            injectRelayFetchBridge(view);
        }

        @Override
        public void onReceivedHttpError(WebView view, WebResourceRequest request, WebResourceResponse errorResponse) {
            if (request == null || errorResponse == null || !request.isForMainFrame()) {
                return;
            }

            if (errorResponse.getStatusCode() == 404) {
                String failingUrl = String.valueOf(request.getUrl());
                if (!isStoredKioskUrl(failingUrl)) {
                    return;
                }

                onKioskUrlExpired404(failingUrl);
            }
        }
    }

    @Override
    protected void onDestroy() {
        super.onDestroy();
        if (appUpdater != null) {
            appUpdater.detach(this);
        }
        if (usbPermissionReceiver != null) {
            try {
                unregisterReceiver(usbPermissionReceiver);
            } catch (IllegalArgumentException ignored) {
            }
            usbPermissionReceiver = null;
        }
        if (relayGatewayClient != null) {
            relayGatewayClient.shutdown();
        }
        if (adminExecutor != null) {
            adminExecutor.shutdownNow();
            adminExecutor = null;
        }
        if (printerBridge != null) {
            // Jobs still waiting stay in the queue on disk and print the next
            // time the app is open.
            printerBridge.destroy();
            printerBridge = null;
        }
        if (cardReaderBridge != null) {
            // Leaves the reader connected — Stripe's guidance is not to
            // disconnect to save power, because the reader manages that
            // itself with standby. This only drops our listeners and timers.
            cardReaderBridge.destroy();
            cardReaderBridge = null;
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, @NonNull String[] permissions, @NonNull int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        // We intentionally keep this simple; the kiosk page will show an error if camera access fails.
    }

    @Override
    public void onBackPressed() {
        // In kiosk mode, you often don't want navigation. Keep it simple: back navigates WebView history.
        if (webView != null && webView.canGoBack()) {
            webView.goBack();
            return;
        }
        super.onBackPressed();
    }
}
