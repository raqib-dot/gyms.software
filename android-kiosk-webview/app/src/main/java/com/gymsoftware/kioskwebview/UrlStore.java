package com.gymsoftware.kioskwebview;

import android.content.Context;
import android.content.SharedPreferences;

import androidx.annotation.Nullable;

public final class UrlStore {

    private static final String PREFS = "kiosk_prefs";
    private static final String KEY_ASSOCIATED_URL = "associated_url";
    private static final String KEY_BASE_URL = "base_url";
    private static final String KEY_SETUP_CODE = "setup_code";
    private static final String KEY_KIOSK_SECRET = "kiosk_secret";
    private static final String KEY_RELAY_GATEWAY_URL = "relay_gateway_url";
    private static final String KEY_RELAY_GATEWAY_TOKEN = "relay_gateway_token";
    private static final String KEY_TERMINAL_ID = "terminal_id";
    private static final String KEY_RELAY_TOPIC_PREFIX = "relay_topic_prefix";
    private static final String KEY_RELAY_CHANNEL = "relay_channel";
    private static final String KEY_RELAY_PULSE_MS = "relay_pulse_ms";
    private static final String KEY_RELAY_CONTACT_MODE = "relay_contact_mode";
    private static final String KEY_PAIRING_SERVER_URL = "pairing_server_url";

    private UrlStore() {}

    @Nullable
    public static String getAssociatedUrl(Context context) {
        return prefs(context).getString(KEY_ASSOCIATED_URL, null);
    }

    public static void setAssociatedUrl(Context context, String url) {
        prefs(context).edit().putString(KEY_ASSOCIATED_URL, url).apply();
    }

    public static void clearAssociatedUrl(Context context) {
        prefs(context).edit().remove(KEY_ASSOCIATED_URL).apply();
    }

    @Nullable
    public static String getBaseUrl(Context context) {
        return prefs(context).getString(KEY_BASE_URL, null);
    }

    public static void setBaseUrl(Context context, String baseUrl) {
        prefs(context).edit().putString(KEY_BASE_URL, baseUrl).apply();
    }

    @Nullable
    public static String getSetupCode(Context context) {
        return prefs(context).getString(KEY_SETUP_CODE, null);
    }

    public static void setSetupCode(Context context, String setupCode) {
        prefs(context).edit().putString(KEY_SETUP_CODE, setupCode).apply();
    }

    @Nullable
    public static String getKioskSecret(Context context) {
        return prefs(context).getString(KEY_KIOSK_SECRET, null);
    }

    public static void setKioskSecret(Context context, String kioskSecret) {
        prefs(context).edit().putString(KEY_KIOSK_SECRET, kioskSecret).apply();
    }

    @Nullable
    public static String getRelayGatewayUrl(Context context) {
        return prefs(context).getString(KEY_RELAY_GATEWAY_URL, null);
    }

    @Nullable
    public static String getRelayGatewayToken(Context context) {
        return prefs(context).getString(KEY_RELAY_GATEWAY_TOKEN, null);
    }

    @Nullable
    public static String getTerminalId(Context context) {
        return prefs(context).getString(KEY_TERMINAL_ID, RelaySettings.DEFAULT_TERMINAL_ID);
    }

    @Nullable
    public static String getRelayTopicPrefix(Context context) {
        return prefs(context).getString(KEY_RELAY_TOPIC_PREFIX, RelaySettings.DEFAULT_TOPIC_PREFIX);
    }

    public static int getRelayChannel(Context context) {
        return prefs(context).getInt(KEY_RELAY_CHANNEL, RelaySettings.DEFAULT_CHANNEL);
    }

    public static int getRelayPulseMs(Context context) {
        return prefs(context).getInt(KEY_RELAY_PULSE_MS, RelaySettings.DEFAULT_PULSE_MS);
    }

    @Nullable
    public static String getRelayContactMode(Context context) {
        return prefs(context).getString(KEY_RELAY_CONTACT_MODE, RelaySettings.DEFAULT_CONTACT_MODE);
    }

    public static void setKioskCredentials(
            Context context,
            @Nullable String associatedUrl,
            @Nullable String baseUrl,
            @Nullable String setupCode,
            @Nullable String kioskSecret
    ) {
        SharedPreferences.Editor editor = prefs(context).edit();
        putOrRemove(editor, KEY_ASSOCIATED_URL, associatedUrl);
        putOrRemove(editor, KEY_BASE_URL, baseUrl);
        putOrRemove(editor, KEY_SETUP_CODE, setupCode);
        putOrRemove(editor, KEY_KIOSK_SECRET, kioskSecret);
        editor.apply();
    }

    public static void setRelaySettings(
            Context context,
            @Nullable String relayGatewayUrl,
            @Nullable String relayGatewayToken,
            @Nullable String terminalId,
            @Nullable String relayTopicPrefix,
            int relayChannel,
            int relayPulseMs,
            @Nullable String relayContactMode
    ) {
        SharedPreferences.Editor editor = prefs(context).edit();
        putOrRemove(editor, KEY_RELAY_GATEWAY_URL, relayGatewayUrl);
        putOrRemove(editor, KEY_RELAY_GATEWAY_TOKEN, relayGatewayToken);
        putOrRemove(editor, KEY_TERMINAL_ID, terminalId);
        putOrRemove(editor, KEY_RELAY_TOPIC_PREFIX, relayTopicPrefix);
        editor.putInt(KEY_RELAY_CHANNEL, relayChannel > 0 ? relayChannel : RelaySettings.DEFAULT_CHANNEL);
        editor.putInt(KEY_RELAY_PULSE_MS, relayPulseMs > 0 ? relayPulseMs : RelaySettings.DEFAULT_PULSE_MS);
        putOrRemove(editor, KEY_RELAY_CONTACT_MODE, relayContactMode);
        editor.apply();
    }

    /**
     * Where an unconfigured kiosk asks for its pairing key. Empty means the
     * platform default (https://gyms.software); only changed for testing
     * against another server.
     */
    @Nullable
    public static String getPairingServerUrl(Context context) {
        return prefs(context).getString(KEY_PAIRING_SERVER_URL, null);
    }

    public static void setPairingServerUrl(Context context, @Nullable String url) {
        SharedPreferences.Editor editor = prefs(context).edit();
        putOrRemove(editor, KEY_PAIRING_SERVER_URL, url);
        editor.apply();
    }

    public static void clearKioskDetails(Context context) {
        prefs(context).edit()
                .remove(KEY_ASSOCIATED_URL)
                .remove(KEY_BASE_URL)
                .remove(KEY_SETUP_CODE)
                .remove(KEY_KIOSK_SECRET)
                .apply();
    }

    private static void putOrRemove(SharedPreferences.Editor editor, String key, @Nullable String value) {
        if (value == null || value.trim().isEmpty()) {
            editor.remove(key);
            return;
        }

        editor.putString(key, value.trim());
    }

    private static SharedPreferences prefs(Context context) {
        return context.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }
}
