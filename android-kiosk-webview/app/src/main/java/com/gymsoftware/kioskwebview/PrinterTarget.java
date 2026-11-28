package com.gymsoftware.kioskwebview;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import java.util.Locale;
import java.util.UUID;
import java.util.regex.Pattern;

/**
 * Where a printer is: an address on the gym's network, or a paired Bluetooth
 * device. It says nothing about how the bytes get there — that is a
 * PrinterTransport.
 */
final class PrinterTarget {

    /** The raw print port nearly every network receipt printer listens on. */
    static final int DEFAULT_PORT = 9100;

    /** Bluetooth Serial Port Profile, which is what thermal printers speak. */
    static final UUID SPP_UUID = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB");

    private static final Pattern MAC = Pattern.compile("^[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){5}$");

    @NonNull
    final String name;

    /** Set for a network printer, null for a Bluetooth one. */
    @Nullable
    final String host;

    final int port;

    /** Set for a Bluetooth printer, null for a network one. */
    @Nullable
    final String mac;

    private PrinterTarget(@NonNull String name, @Nullable String host, int port, @Nullable String mac) {
        this.name = name;
        this.host = host;
        this.port = port;
        this.mac = mac;
    }

    @NonNull
    static PrinterTarget network(@NonNull String name, @NonNull String host, int port) {
        return new PrinterTarget(name, host, port, null);
    }

    @NonNull
    static PrinterTarget bluetooth(@NonNull String name, @NonNull String mac) {
        return new PrinterTarget(name, null, 0, mac.toUpperCase(Locale.US));
    }

    boolean isBluetooth() {
        return mac != null;
    }

    /** The address as somebody would type it: host:port, or the MAC. */
    @NonNull
    String address() {
        return mac != null ? mac : host + ":" + port;
    }

    /**
     * Read an address as a gym typed it into Devices.
     *
     * Understood:
     *   - "tcp://host:port"
     *   - "host:port"
     *   - "host", which gets port 9100
     *   - "AA:BB:CC:DD:EE:FF", a Bluetooth MAC
     *
     * Null for anything else, including a web address: a printer is not
     * reached over http, and guessing would send a receipt at a web server.
     */
    @Nullable
    static PrinterTarget parse(@Nullable String name, @Nullable String address) {
        String trimmed = address == null ? "" : address.trim();
        if (trimmed.isEmpty()) {
            return null;
        }

        String label = name == null || name.trim().isEmpty() ? "Printer" : name.trim();

        if (MAC.matcher(trimmed).matches()) {
            return bluetooth(label, trimmed);
        }

        String stripped = trimmed;
        if (stripped.regionMatches(true, 0, "tcp://", 0, 6)) {
            stripped = stripped.substring(6);
        }
        if (stripped.contains("://")) {
            return null;
        }

        String[] parts = stripped.split(":", 2);
        String host = parts[0].trim();
        if (host.isEmpty()) {
            return null;
        }

        int port = DEFAULT_PORT;
        if (parts.length > 1) {
            try {
                port = Integer.parseInt(parts[1].trim());
            } catch (NumberFormatException e) {
                port = DEFAULT_PORT;
            }
        }
        if (port < 1 || port > 65535) {
            return null;
        }

        return network(label, host, port);
    }
}
