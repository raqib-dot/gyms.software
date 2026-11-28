package com.gymsoftware.kioskwebview;

import android.content.Context;

public final class RelaySettings {

    public static final String DEFAULT_TERMINAL_ID = "front-kiosk-1";
    public static final String DEFAULT_TOPIC_PREFIX = "/dingtian/relay100";
    public static final int DEFAULT_CHANNEL = 1;
    public static final int DEFAULT_PULSE_MS = 1000;
    public static final String DEFAULT_CONTACT_MODE = "normally_open";

    private final String gatewayUrl;
    private final String gatewayToken;
    private final String terminalId;
    private final String topicPrefix;
    private final int channel;
    private final int pulseMs;
    private final String contactMode;

    public RelaySettings(
            String gatewayUrl,
            String gatewayToken,
            String terminalId,
            String topicPrefix,
            int channel,
            int pulseMs,
            String contactMode
    ) {
        this.gatewayUrl = trim(gatewayUrl);
        this.gatewayToken = trim(gatewayToken);
        this.terminalId = isBlank(terminalId) ? DEFAULT_TERMINAL_ID : trim(terminalId);
        this.topicPrefix = isBlank(topicPrefix) ? DEFAULT_TOPIC_PREFIX : trim(topicPrefix);
        this.channel = channel <= 0 ? DEFAULT_CHANNEL : channel;
        this.pulseMs = pulseMs <= 0 ? DEFAULT_PULSE_MS : pulseMs;
        this.contactMode = isBlank(contactMode) ? DEFAULT_CONTACT_MODE : trim(contactMode);
    }

    public static RelaySettings fromStore(Context context) {
        return new RelaySettings(
                UrlStore.getRelayGatewayUrl(context),
                UrlStore.getRelayGatewayToken(context),
                UrlStore.getTerminalId(context),
                UrlStore.getRelayTopicPrefix(context),
                UrlStore.getRelayChannel(context),
                UrlStore.getRelayPulseMs(context),
                UrlStore.getRelayContactMode(context)
        );
    }

    public boolean isEnabled() {
        return !isBlank(gatewayUrl);
    }

    public String getGatewayUrl() {
        return gatewayUrl;
    }

    public String getGatewayToken() {
        return gatewayToken;
    }

    public String getTerminalId() {
        return terminalId;
    }

    public String unlockEndpoint() {
        String base = gatewayUrl;
        while (base.endsWith("/")) {
            base = base.substring(0, base.length() - 1);
        }
        return base + "/unlock";
    }

    public String toUnlockJson() {
        return "{"
                + "\"topic_prefix\":\"" + escapeJson(topicPrefix) + "\","
                + "\"channel\":" + channel + ","
                + "\"pulse_ms\":" + pulseMs + ","
                + "\"contact_mode\":\"" + escapeJson(contactMode) + "\","
                + "\"retain\":false"
                + "}";
    }

    private static String trim(String value) {
        return value == null ? "" : value.trim();
    }

    private static boolean isBlank(String value) {
        return value == null || value.trim().isEmpty();
    }

    private static String escapeJson(String value) {
        String safe = value == null ? "" : value;
        return safe
                .replace("\\", "\\\\")
                .replace("\"", "\\\"")
                .replace("\n", "\\n")
                .replace("\r", "\\r")
                .replace("\t", "\\t");
    }
}
