package com.gymsoftware.kioskwebview;

import android.Manifest;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.text.TextUtils;
import android.view.View;
import android.widget.Button;
import android.widget.EditText;
import android.widget.TextView;
import android.widget.Toast;

import androidx.annotation.NonNull;
import androidx.appcompat.app.AppCompatActivity;
import androidx.camera.core.CameraInfo;
import androidx.camera.core.CameraSelector;
import androidx.camera.core.ImageAnalysis;
import androidx.camera.core.Preview;
import androidx.camera.lifecycle.ProcessCameraProvider;
import androidx.camera.view.PreviewView;
import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;

import com.google.common.util.concurrent.ListenableFuture;

import org.json.JSONObject;

import java.util.List;
import java.util.Locale;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

public class SetupActivity extends AppCompatActivity {

    public static final String EXTRA_URL = "kiosk_url";
    public static final String EXTRA_BASE_URL = "kiosk_base_url";
    public static final String EXTRA_SETUP_CODE = "kiosk_setup_code";
    public static final String EXTRA_SECRET = "kiosk_secret";
    public static final String EXTRA_RELAY_GATEWAY_URL = "relay_gateway_url";
    public static final String EXTRA_RELAY_GATEWAY_TOKEN = "relay_gateway_token";
    public static final String EXTRA_TERMINAL_ID = "terminal_id";
    public static final String EXTRA_RELAY_TOPIC_PREFIX = "relay_topic_prefix";
    public static final String EXTRA_RELAY_CHANNEL = "relay_channel";
    public static final String EXTRA_RELAY_PULSE_MS = "relay_pulse_ms";
    public static final String EXTRA_RELAY_CONTACT_MODE = "relay_contact_mode";
    /** Optional launch extra: point pairing at another platform server (testing). */
    public static final String EXTRA_PAIRING_SERVER_URL = "pairing_server_url";

    private static final int REQ_CAMERA = 3001;
    private static final int SCAN_TARGET_URL_OR_CODE = 1;
    private static final int SCAN_TARGET_SECRET = 2;
    private static final String SECRET_QR_PREFIX = "KIOSK_SECRET:";

    private PreviewView previewView;
    private View scanContainer;
    private Button scanUrlButton;
    private Button scanSecretButton;
    private Button stopScanButton;
    private TextView scanHintText;

    private EditText valueInput;
    private EditText baseUrlInput;
    private EditText secretInput;
    private EditText relayGatewayUrlInput;
    private EditText relayGatewayTokenInput;
    private EditText terminalIdInput;
    private EditText relayTopicPrefixInput;
    private EditText relayChannelInput;
    private EditText relayPulseMsInput;
    private EditText relayContactModeInput;

    private ExecutorService cameraExecutor;
    private ProcessCameraProvider cameraProvider;
    private int pendingScanTarget = SCAN_TARGET_URL_OR_CODE;

    // Pairing: the three-word key shown on screen and the poll loop behind it.
    private TextView pairingKeyText;
    private TextView pairingStatusText;
    private Button newKeyButton;
    private View manualSetupContainer;
    private ExecutorService pairingExecutor;
    private final Handler pairingHandler = new Handler(Looper.getMainLooper());
    private KioskPairingClient pairingClient;
    private KioskPairingClient.StartedPairing activePairing;
    private int pairingGeneration = 0;
    private boolean pairingFinished = false;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_setup);

        previewView = findViewById(R.id.previewView);
        scanContainer = findViewById(R.id.scanContainer);
        scanHintText = findViewById(R.id.scanHintText);
        scanUrlButton = findViewById(R.id.scanUrlButton);
        scanSecretButton = findViewById(R.id.scanSecretButton);
        stopScanButton = findViewById(R.id.stopScanButton);

        valueInput = findViewById(R.id.valueInput);
        baseUrlInput = findViewById(R.id.baseUrlInput);
        secretInput = findViewById(R.id.secretInput);
        relayGatewayUrlInput = findViewById(R.id.relayGatewayUrlInput);
        relayGatewayTokenInput = findViewById(R.id.relayGatewayTokenInput);
        terminalIdInput = findViewById(R.id.terminalIdInput);
        relayTopicPrefixInput = findViewById(R.id.relayTopicPrefixInput);
        relayChannelInput = findViewById(R.id.relayChannelInput);
        relayPulseMsInput = findViewById(R.id.relayPulseMsInput);
        relayContactModeInput = findViewById(R.id.relayContactModeInput);

        String lastBaseUrl = UrlStore.getBaseUrl(this);
        if (!TextUtils.isEmpty(lastBaseUrl)) {
            baseUrlInput.setText(lastBaseUrl);
        }

        String lastSetupCode = UrlStore.getSetupCode(this);
        if (!TextUtils.isEmpty(lastSetupCode)) {
            valueInput.setText(lastSetupCode);
        }

        String lastSecret = UrlStore.getKioskSecret(this);
        if (!TextUtils.isEmpty(lastSecret)) {
            secretInput.setText(lastSecret);
        }

        String relayGatewayUrl = UrlStore.getRelayGatewayUrl(this);
        if (!TextUtils.isEmpty(relayGatewayUrl)) {
            relayGatewayUrlInput.setText(relayGatewayUrl);
        }

        String relayGatewayToken = UrlStore.getRelayGatewayToken(this);
        if (!TextUtils.isEmpty(relayGatewayToken)) {
            relayGatewayTokenInput.setText(relayGatewayToken);
        }

        String terminalId = UrlStore.getTerminalId(this);
        terminalIdInput.setText(TextUtils.isEmpty(terminalId) ? RelaySettings.DEFAULT_TERMINAL_ID : terminalId);
        relayTopicPrefixInput.setText(defaultString(UrlStore.getRelayTopicPrefix(this), RelaySettings.DEFAULT_TOPIC_PREFIX));
        relayChannelInput.setText(String.valueOf(UrlStore.getRelayChannel(this)));
        relayPulseMsInput.setText(String.valueOf(UrlStore.getRelayPulseMs(this)));
        relayContactModeInput.setText(defaultString(UrlStore.getRelayContactMode(this), RelaySettings.DEFAULT_CONTACT_MODE));

        cameraExecutor = Executors.newSingleThreadExecutor();

        scanUrlButton.setOnClickListener(v -> startScan(SCAN_TARGET_URL_OR_CODE));
        scanSecretButton.setOnClickListener(v -> startScan(SCAN_TARGET_SECRET));
        stopScanButton.setOnClickListener(v -> stopScan());

        Button connectButton = findViewById(R.id.connectButton);
        connectButton.setOnClickListener(v -> connectFromInputs());

        Button cancelButton = findViewById(R.id.cancelButton);
        cancelButton.setOnClickListener(v -> {
            stopScan();
            setResult(RESULT_CANCELED);
            finish();
        });

        pairingKeyText = findViewById(R.id.pairingKeyText);
        pairingStatusText = findViewById(R.id.pairingStatusText);
        newKeyButton = findViewById(R.id.newKeyButton);
        manualSetupContainer = findViewById(R.id.manualSetupContainer);
        Button toggleManualButton = findViewById(R.id.toggleManualButton);

        String pairingServerOverride = getIntent() != null ? getIntent().getStringExtra(EXTRA_PAIRING_SERVER_URL) : null;
        if (!TextUtils.isEmpty(pairingServerOverride)) {
            UrlStore.setPairingServerUrl(this, pairingServerOverride);
        }
        String pairingServer = UrlStore.getPairingServerUrl(this);
        if (TextUtils.isEmpty(pairingServer)) {
            pairingServer = getString(R.string.kiosk_pairing_server_url);
        }
        pairingClient = new KioskPairingClient(pairingServer);
        pairingExecutor = Executors.newSingleThreadExecutor();

        newKeyButton.setOnClickListener(v -> requestPairingKey());
        toggleManualButton.setOnClickListener(v -> {
            boolean show = manualSetupContainer.getVisibility() != View.VISIBLE;
            manualSetupContainer.setVisibility(show ? View.VISIBLE : View.GONE);
            toggleManualButton.setText(show ? "Hide manual setup" : "Set up manually instead (QR or setup code)");
        });

        requestPairingKey();
    }

    // ---------------------------------------------------------------------
    // Pairing key flow
    // ---------------------------------------------------------------------

    private void requestPairingKey() {
        if (pairingFinished) {
            return;
        }

        final int generation = ++pairingGeneration;
        pairingHandler.removeCallbacksAndMessages(null);
        activePairing = null;
        pairingKeyText.setText("\u2026");
        pairingStatusText.setText("Asking Gyms.Software for a key\u2026");
        newKeyButton.setEnabled(false);

        final String kioskType = getString(R.string.kiosk_pairing_type);
        pairingExecutor.execute(() -> {
            try {
                KioskPairingClient.StartedPairing started = pairingClient.start(getApplicationContext(), kioskType);
                runOnUiThread(() -> {
                    if (generation != pairingGeneration || pairingFinished) {
                        return;
                    }
                    activePairing = started;
                    pairingKeyText.setText(started.display);
                    pairingStatusText.setText("Waiting to be linked\u2026 Type these words on your Terminals page.");
                    newKeyButton.setEnabled(true);
                    schedulePoll(generation, started.pollIntervalSeconds * 1000L);
                });
            } catch (Exception e) {
                runOnUiThread(() -> {
                    if (generation != pairingGeneration || pairingFinished) {
                        return;
                    }
                    pairingKeyText.setText("\u2014");
                    pairingStatusText.setText("Can't reach " + pairingClient.getServerUrl() + " (" + shortError(e) + "). Check the kiosk's internet connection. Retrying\u2026");
                    newKeyButton.setEnabled(true);
                    pairingHandler.postDelayed(() -> {
                        if (generation == pairingGeneration && !pairingFinished) {
                            requestPairingKey();
                        }
                    }, 8000L);
                });
            }
        });
    }

    private void schedulePoll(int generation, long delayMs) {
        pairingHandler.postDelayed(() -> pollPairing(generation), delayMs);
    }

    private void pollPairing(int generation) {
        if (generation != pairingGeneration || pairingFinished || activePairing == null) {
            return;
        }

        final KioskPairingClient.StartedPairing pairing = activePairing;
        pairingExecutor.execute(() -> {
            KioskPairingClient.PollResult result;
            try {
                result = pairingClient.poll(pairing.code, pairing.pollToken);
            } catch (Exception e) {
                runOnUiThread(() -> {
                    if (generation != pairingGeneration || pairingFinished) {
                        return;
                    }
                    pairingStatusText.setText("Waiting to be linked\u2026 (connection hiccup: " + shortError(e) + ")");
                    schedulePoll(generation, Math.max(5000L, pairing.pollIntervalSeconds * 1000L));
                });
                return;
            }

            runOnUiThread(() -> {
                if (generation != pairingGeneration || pairingFinished) {
                    return;
                }

                if (result.isClaimed()) {
                    finishWithPairing(result);
                    return;
                }

                if (result.isExpired()) {
                    pairingStatusText.setText("That key expired. Getting a new one\u2026");
                    requestPairingKey();
                    return;
                }

                pairingStatusText.setText("Waiting to be linked\u2026 Type these words on your Terminals page.");
                schedulePoll(generation, pairing.pollIntervalSeconds * 1000L);
            });
        });
    }

    private void finishWithPairing(KioskPairingClient.PollResult result) {
        pairingFinished = true;
        pairingHandler.removeCallbacksAndMessages(null);
        stopScan();

        String secret = result.secret == null ? "" : result.secret.trim();
        String finalUrl = withSecretQueryParam(result.url.trim(), secret);
        String derivedBase = deriveBaseUrl(finalUrl);
        String setupCode = deriveSetupCodeFromUrl(finalUrl);
        if (!TextUtils.isEmpty(derivedBase)) {
            UrlStore.setBaseUrl(this, derivedBase);
        }

        String gymName = TextUtils.isEmpty(result.gymName) ? "your gym" : result.gymName;
        pairingStatusText.setText("Linked to " + gymName + ". Opening the kiosk\u2026");
        Toast.makeText(this, "Kiosk linked to " + gymName, Toast.LENGTH_SHORT).show();

        Intent data = new Intent();
        data.putExtra(EXTRA_URL, finalUrl);
        data.putExtra(EXTRA_BASE_URL, derivedBase);
        data.putExtra(EXTRA_SETUP_CODE, setupCode);
        data.putExtra(EXTRA_SECRET, secret);

        JSONObject relay = result.relay;
        if (relay != null && !TextUtils.isEmpty(relay.optString("gateway_url", ""))) {
            // Relay settings come from the Terminals page now.
            data.putExtra(EXTRA_RELAY_GATEWAY_URL, normalizeOptionalUrl(relay.optString("gateway_url", "")));
            data.putExtra(EXTRA_RELAY_GATEWAY_TOKEN, relay.optString("gateway_token", ""));
            data.putExtra(EXTRA_TERMINAL_ID, normalizeTerminalId(relay.optString("device_id", "")));
            data.putExtra(EXTRA_RELAY_TOPIC_PREFIX, defaultString(relay.optString("topic_prefix", ""), RelaySettings.DEFAULT_TOPIC_PREFIX));
            data.putExtra(EXTRA_RELAY_CHANNEL, relay.optInt("channel", RelaySettings.DEFAULT_CHANNEL));
            data.putExtra(EXTRA_RELAY_PULSE_MS, relay.optInt("pulse_ms", RelaySettings.DEFAULT_PULSE_MS));
            data.putExtra(EXTRA_RELAY_CONTACT_MODE, defaultString(relay.optString("contact_mode", ""), RelaySettings.DEFAULT_CONTACT_MODE));
        } else {
            // No relay configured for this gym: keep whatever the manual fields hold (defaults).
            data.putExtra(EXTRA_RELAY_GATEWAY_URL, normalizeOptionalUrl(String.valueOf(relayGatewayUrlInput.getText()).trim()));
            data.putExtra(EXTRA_RELAY_GATEWAY_TOKEN, String.valueOf(relayGatewayTokenInput.getText()).trim());
            data.putExtra(EXTRA_TERMINAL_ID, normalizeTerminalId(String.valueOf(terminalIdInput.getText()).trim()));
            data.putExtra(EXTRA_RELAY_TOPIC_PREFIX, defaultString(String.valueOf(relayTopicPrefixInput.getText()).trim(), RelaySettings.DEFAULT_TOPIC_PREFIX));
            data.putExtra(EXTRA_RELAY_CHANNEL, parsePositiveInt(String.valueOf(relayChannelInput.getText()).trim(), RelaySettings.DEFAULT_CHANNEL));
            data.putExtra(EXTRA_RELAY_PULSE_MS, parsePositiveInt(String.valueOf(relayPulseMsInput.getText()).trim(), RelaySettings.DEFAULT_PULSE_MS));
            data.putExtra(EXTRA_RELAY_CONTACT_MODE, defaultString(String.valueOf(relayContactModeInput.getText()).trim(), RelaySettings.DEFAULT_CONTACT_MODE));
        }

        setResult(RESULT_OK, data);
        finish();
    }

    private static String shortError(Exception e) {
        String message = e.getMessage();
        if (TextUtils.isEmpty(message)) {
            return e.getClass().getSimpleName();
        }
        return message.length() > 80 ? message.substring(0, 80) + "\u2026" : message;
    }

    @Override
    protected void onDestroy() {
        super.onDestroy();
        stopScan();
        pairingFinished = true;
        pairingHandler.removeCallbacksAndMessages(null);
        if (pairingExecutor != null) {
            pairingExecutor.shutdownNow();
        }
        if (cameraExecutor != null) {
            cameraExecutor.shutdown();
        }
    }

    private void startScan(int target) {
        pendingScanTarget = target;

        if (ContextCompat.checkSelfPermission(this, Manifest.permission.CAMERA)
                != android.content.pm.PackageManager.PERMISSION_GRANTED) {
            ActivityCompat.requestPermissions(this, new String[]{Manifest.permission.CAMERA}, REQ_CAMERA);
            return;
        }

        if (scanHintText != null) {
            scanHintText.setText(target == SCAN_TARGET_SECRET
                    ? "Point at the kiosk secret QR"
                    : "Point at the terminal URL/setup-code QR");
        }

        scanContainer.setVisibility(View.VISIBLE);
        stopScanButton.setVisibility(View.VISIBLE);
        bindCamera();
    }

    private void stopScan() {
        if (cameraProvider != null) {
            cameraProvider.unbindAll();
        }
        if (scanContainer != null) {
            scanContainer.setVisibility(View.GONE);
        }
        if (stopScanButton != null) {
            stopScanButton.setVisibility(View.GONE);
        }
    }

    private void bindCamera() {
        ListenableFuture<ProcessCameraProvider> future = ProcessCameraProvider.getInstance(this);
        future.addListener(() -> {
            try {
                cameraProvider = future.get();

                Preview preview = new Preview.Builder().build();
                preview.setSurfaceProvider(previewView.getSurfaceProvider());

                ImageAnalysis analysis = new ImageAnalysis.Builder()
                        .setBackpressureStrategy(ImageAnalysis.STRATEGY_KEEP_ONLY_LATEST)
                        .build();

                analysis.setAnalyzer(cameraExecutor, new QrCodeAnalyzer(text -> runOnUiThread(() -> {
                    stopScan();
                    applyScannedValue(text);
                })));

                CameraSelector selector = selectCamera(cameraProvider);

                cameraProvider.unbindAll();
                cameraProvider.bindToLifecycle(this, selector, preview, analysis);
            } catch (Exception e) {
                Toast.makeText(this, "Failed to start camera", Toast.LENGTH_LONG).show();
                stopScan();
            }
        }, ContextCompat.getMainExecutor(this));
    }

    private static CameraSelector selectCamera(ProcessCameraProvider provider) {
        List<CameraInfo> cameras = provider.getAvailableCameraInfos();

        // Try each facing in preference order. External USB/OTG cameras report
        // LENS_FACING_EXTERNAL and are not matched by LENS_FACING_BACK, which is
        // why the scanner failed on devices with no built-in camera.
        int[] facingOrder = {
            CameraSelector.LENS_FACING_EXTERNAL,
            CameraSelector.LENS_FACING_BACK,
            CameraSelector.LENS_FACING_FRONT,
        };

        for (int facing : facingOrder) {
            try {
                CameraSelector selector = new CameraSelector.Builder()
                        .requireLensFacing(facing)
                        .build();
                if (!selector.filter(cameras).isEmpty()) {
                    return selector;
                }
            } catch (Exception ignored) {}
        }

        // Last resort: no facing constraint — accepts whatever camera is present.
        return new CameraSelector.Builder().build();
    }

    private void applyScannedValue(String rawValue) {
        String value = rawValue == null ? "" : rawValue.trim();
        if (value.isEmpty()) {
            Toast.makeText(this, "Scanned QR code is empty", Toast.LENGTH_SHORT).show();
            return;
        }

        if (pendingScanTarget == SCAN_TARGET_SECRET) {
            applySecretScan(value);
        } else {
            applyUrlOrCodeScan(value);
        }
    }

    private void applyUrlOrCodeScan(String value) {
        if (looksLikeUrl(value)) {
            valueInput.setText(value);

            String secretFromUrl = extractSecretFromUrl(value);
            KioskSetupFlow.UrlScanAction action = KioskSetupFlow.afterUrlQrScan(secretFromUrl);

            if (action.shouldClearExistingSecret()) {
                secretInput.setText("");
            }

            if (!TextUtils.isEmpty(secretFromUrl)) {
                secretInput.setText(secretFromUrl);
            }

            String derivedBase = deriveBaseUrl(value);
            if (!TextUtils.isEmpty(derivedBase)) {
                baseUrlInput.setText(derivedBase);
                UrlStore.setBaseUrl(this, derivedBase);
            }

            String message = TextUtils.isEmpty(secretFromUrl)
                    ? "Link scanned. Tap Scan Secret QR, enter turnstile details, then tap Connect."
                    : "Link scanned. Enter turnstile details, then tap Connect.";
            Toast.makeText(this, message, Toast.LENGTH_LONG).show();
            return;
        }

        String secretFromPayload = extractSecretFromPayload(value);
        if (!TextUtils.isEmpty(secretFromPayload) && isLikelySecretPayload(value)) {
            secretInput.setText(secretFromPayload);
            String message = TextUtils.isEmpty(String.valueOf(valueInput.getText()).trim())
                    ? "Secret scanned. Now scan URL or enter setup code."
                    : "Secret scanned. Enter turnstile details, then tap Connect.";
            Toast.makeText(this, message, Toast.LENGTH_LONG).show();
            return;
        }

        valueInput.setText(normalizeSetupCode(value));
        Toast.makeText(this, "Setup code scanned. Enter base URL and secret, then connect.", Toast.LENGTH_LONG).show();
    }

    private void applySecretScan(String value) {
        String secret = extractSecretFromPayload(value);
        if (TextUtils.isEmpty(secret)) {
            Toast.makeText(this, "Could not read a kiosk secret from this QR", Toast.LENGTH_LONG).show();
            return;
        }

        secretInput.setText(secret);

        if (looksLikeUrl(value) && TextUtils.isEmpty(String.valueOf(valueInput.getText()).trim())) {
            valueInput.setText(value);

            String derivedBase = deriveBaseUrl(value);
            if (!TextUtils.isEmpty(derivedBase)) {
                baseUrlInput.setText(derivedBase);
                UrlStore.setBaseUrl(this, derivedBase);
            }
        }

        Toast.makeText(this, "Secret scanned.", Toast.LENGTH_SHORT).show();
    }

    private void connectFromInputs() {
        String value = String.valueOf(valueInput.getText()).trim();
        String entryPath = kioskEntryPathFromResources();

        if (value.isEmpty() && entryPath.isEmpty()) {
            Toast.makeText(this, "Scan a QR code or enter a setup code", Toast.LENGTH_SHORT).show();
            return;
        }

        String secret = String.valueOf(secretInput.getText()).trim();
        String setupCode = null;
        String finalUrl;

        if (looksLikeUrl(value)) {
            finalUrl = value;
            setupCode = deriveSetupCodeFromUrl(finalUrl);
        } else if (!entryPath.isEmpty()) {
            // This flavor opens a page on the gym's own address rather than a
            // kiosk page on a token — the till at /pos, which the cashier
            // signs in to. The address is the whole of the setup, so there is
            // no code to type and either field may carry it.
            String base = value.isEmpty() ? String.valueOf(baseUrlInput.getText()).trim() : value;
            if (base.isEmpty()) {
                Toast.makeText(this, "Enter your gym's address (e.g. https://your-gym.gyms.software)", Toast.LENGTH_LONG).show();
                return;
            }

            base = normalizeBaseUrl(base);
            finalUrl = base + entryPath;

            UrlStore.setBaseUrl(this, base);
        } else {
            String base = String.valueOf(baseUrlInput.getText()).trim();
            if (base.isEmpty()) {
                Toast.makeText(this, "Enter the server base URL (e.g. https://your-domain)", Toast.LENGTH_LONG).show();
                return;
            }

            base = normalizeBaseUrl(base);
            setupCode = normalizeSetupCode(value);
            if (setupCode.isEmpty()) {
                Toast.makeText(this, "Enter a valid setup code", Toast.LENGTH_LONG).show();
                return;
            }

            String suffix = kioskPathSuffixFromResources();
            finalUrl = base + "/kiosk/" + setupCode + suffix;

            UrlStore.setBaseUrl(this, base);
        }

        if (secret.isEmpty()) {
            secret = extractSecretFromUrl(finalUrl);
        }

        secret = secret == null ? "" : secret.trim();

        // Only a kiosk page on a token reads the secret. A staff page signs the
        // person in instead, so asking for one there would be asking for a
        // credential that page never looks at.
        if (secret.isEmpty() && isKioskTokenUrl(finalUrl)) {
            Toast.makeText(this, "Enter or scan the kiosk secret", Toast.LENGTH_LONG).show();
            return;
        }

        finalUrl = withSecretQueryParam(finalUrl, secret);

        // If we got a full URL, store its base URL to make future manual entry easier.
        String derivedBase = deriveBaseUrl(finalUrl);
        if (!TextUtils.isEmpty(derivedBase)) {
            UrlStore.setBaseUrl(this, derivedBase);
            baseUrlInput.setText(derivedBase);
        }

        Intent data = new Intent();
        data.putExtra(EXTRA_URL, finalUrl);
        data.putExtra(EXTRA_BASE_URL, derivedBase);
        data.putExtra(EXTRA_SETUP_CODE, setupCode);
        data.putExtra(EXTRA_SECRET, secret);
        data.putExtra(EXTRA_RELAY_GATEWAY_URL, normalizeOptionalUrl(String.valueOf(relayGatewayUrlInput.getText()).trim()));
        data.putExtra(EXTRA_RELAY_GATEWAY_TOKEN, String.valueOf(relayGatewayTokenInput.getText()).trim());
        data.putExtra(EXTRA_TERMINAL_ID, normalizeTerminalId(String.valueOf(terminalIdInput.getText()).trim()));
        data.putExtra(EXTRA_RELAY_TOPIC_PREFIX, defaultString(String.valueOf(relayTopicPrefixInput.getText()).trim(), RelaySettings.DEFAULT_TOPIC_PREFIX));
        data.putExtra(EXTRA_RELAY_CHANNEL, parsePositiveInt(String.valueOf(relayChannelInput.getText()).trim(), RelaySettings.DEFAULT_CHANNEL));
        data.putExtra(EXTRA_RELAY_PULSE_MS, parsePositiveInt(String.valueOf(relayPulseMsInput.getText()).trim(), RelaySettings.DEFAULT_PULSE_MS));
        data.putExtra(EXTRA_RELAY_CONTACT_MODE, defaultString(String.valueOf(relayContactModeInput.getText()).trim(), RelaySettings.DEFAULT_CONTACT_MODE));
        setResult(RESULT_OK, data);
        finish();
    }

    private static String defaultString(String value, String fallback) {
        return value == null || value.trim().isEmpty() ? fallback : value.trim();
    }

    private static int parsePositiveInt(String value, int fallback) {
        try {
            int parsed = Integer.parseInt(value);
            return parsed > 0 ? parsed : fallback;
        } catch (Exception e) {
            return fallback;
        }
    }

    private static String normalizeOptionalUrl(String url) {
        if (url == null) {
            return "";
        }

        url = url.trim();
        if (url.isEmpty()) {
            return "";
        }

        while (url.endsWith("/")) {
            url = url.substring(0, url.length() - 1);
        }

        return url;
    }

    private static String normalizeTerminalId(String terminalId) {
        if (terminalId == null || terminalId.trim().isEmpty()) {
            return RelaySettings.DEFAULT_TERMINAL_ID;
        }

        return terminalId.trim();
    }

    private static boolean looksLikeUrl(String value) {
        return value.startsWith("http://") || value.startsWith("https://");
    }

    private static String normalizeSetupCode(String value) {
        String normalized = value == null ? "" : value.trim();
        normalized = normalized.replaceAll("\\s+", "");
        return normalized.toUpperCase(Locale.US);
    }

    private static String normalizeBaseUrl(String base) {
        // Allow users to type just a domain.
        if (!base.startsWith("http://") && !base.startsWith("https://")) {
            base = "https://" + base;
        }

        // Drop trailing slashes.
        while (base.endsWith("/")) {
            base = base.substring(0, base.length() - 1);
        }

        return base;
    }

    private static String withSecretQueryParam(String url, String secret) {
        if (secret == null || secret.trim().isEmpty() || !isKioskTokenUrl(url)) {
            return url;
        }

        try {
            Uri parsed = Uri.parse(url);
            Uri.Builder builder = parsed.buildUpon().clearQuery();

            for (String key : parsed.getQueryParameterNames()) {
                if ("secret".equalsIgnoreCase(key)) {
                    continue;
                }

                List<String> values = parsed.getQueryParameters(key);
                if (values == null || values.isEmpty()) {
                    continue;
                }

                for (String value : values) {
                    builder.appendQueryParameter(key, value);
                }
            }

            builder.appendQueryParameter("secret", secret);
            return builder.build().toString();
        } catch (Exception e) {
            String separator = url.contains("?") ? "&" : "?";
            return url + separator + "secret=" + Uri.encode(secret);
        }
    }

    private static String deriveBaseUrl(String url) {
        try {
            Uri u = Uri.parse(url);
            if (u.getScheme() == null || u.getAuthority() == null) {
                return null;
            }
            return u.getScheme() + "://" + u.getAuthority();
        } catch (Exception e) {
            return null;
        }
    }

    private static String deriveSetupCodeFromUrl(String url) {
        try {
            Uri u = Uri.parse(url);
            List<String> segments = u.getPathSegments();
            for (int i = 0; i < segments.size() - 1; i++) {
                if (!"kiosk".equalsIgnoreCase(segments.get(i))) {
                    continue;
                }

                String candidate = segments.get(i + 1);
                if (candidate == null) {
                    return null;
                }

                candidate = candidate.trim();
                return candidate.isEmpty() ? null : candidate;
            }
        } catch (Exception e) {
            // Ignore parse errors.
        }

        return null;
    }

    private static boolean isLikelySecretPayload(String value) {
        if (value.regionMatches(true, 0, SECRET_QR_PREFIX, 0, SECRET_QR_PREFIX.length())) {
            return true;
        }

        if (looksLikeUrl(value)) {
            return !TextUtils.isEmpty(extractSecretFromUrl(value));
        }

        // Kiosk secrets are generated as URL-safe random tokens with no spaces.
        return !value.contains(" ") && value.length() >= 16;
    }

    private static String extractSecretFromPayload(String payload) {
        if (payload == null) {
            return null;
        }

        String value = payload.trim();
        if (value.isEmpty()) {
            return null;
        }

        if (value.regionMatches(true, 0, SECRET_QR_PREFIX, 0, SECRET_QR_PREFIX.length())) {
            String secret = value.substring(SECRET_QR_PREFIX.length()).trim();
            return secret.isEmpty() ? null : secret;
        }

        String secretFromUrl = extractSecretFromUrl(value);
        if (!TextUtils.isEmpty(secretFromUrl)) {
            return secretFromUrl;
        }

        return value;
    }

    private static String extractSecretFromUrl(String maybeUrl) {
        if (!looksLikeUrl(maybeUrl)) {
            return null;
        }

        try {
            Uri u = Uri.parse(maybeUrl);
            String secret = u.getQueryParameter("secret");
            if (secret == null) {
                return null;
            }
            secret = secret.trim();
            return secret.isEmpty() ? null : secret;
        } catch (Exception e) {
            return null;
        }
    }

    /**
     * A page on the gym's own address this flavor opens instead of a kiosk page
     * on a token — the POS till at /pos. Empty for every kiosk flavor, which
     * keeps building base + /kiosk/ + code with the suffix below.
     */
    private String kioskEntryPathFromResources() {
        String path = getString(R.string.kiosk_entry_path);
        path = path == null ? "" : path.trim();
        if (path.isEmpty()) {
            return "";
        }

        if (!path.startsWith("/")) {
            path = "/" + path;
        }
        return path;
    }

    /**
     * Whether a URL is a kiosk page on a token, which is the only kind of page
     * that reads the kiosk secret.
     */
    private static boolean isKioskTokenUrl(String url) {
        if (TextUtils.isEmpty(url)) {
            return false;
        }

        try {
            String path = Uri.parse(url).getPath();
            return path != null && path.contains("/kiosk/");
        } catch (Exception e) {
            return false;
        }
    }

    private String kioskPathSuffixFromResources() {
        // Avoid BuildConfig.FLAVOR here: product flavors change applicationId, which changes
        // the generated BuildConfig package. Resources are stable under the module namespace.
        String suffix = getString(R.string.kiosk_path_suffix);
        suffix = suffix == null ? "" : suffix.trim();
        if (suffix.isEmpty()) {
            return "";
        }

        // Normalize so concatenation is safe.
        if (!suffix.startsWith("/")) {
            suffix = "/" + suffix;
        }
        return suffix;
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, @NonNull String[] permissions, @NonNull int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode == REQ_CAMERA) {
            if (grantResults.length > 0 && grantResults[0] == android.content.pm.PackageManager.PERMISSION_GRANTED) {
                startScan(pendingScanTarget);
                return;
            }

            Toast.makeText(this, "Camera permission is required to scan QR codes", Toast.LENGTH_LONG).show();
        }
    }
}
