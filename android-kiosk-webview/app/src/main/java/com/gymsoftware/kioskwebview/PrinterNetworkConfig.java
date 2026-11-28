package com.gymsoftware.kioskwebview;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.InetAddress;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.nio.charset.StandardCharsets;

/**
 * The settings page of the Ethernet module most cheap receipt printers are
 * built on, used to move a printer onto the gym's network.
 *
 * Those modules serve a tiny site on port 80 (a "J-Speed Ethernet Interface
 * Module", by its own description): a form at /ip_config.htm with the
 * printer's address, and /reset_prt.htm to restart it so a change takes.
 * The form is submitted with GET, and the module speaks HTTP/0.9, answering
 * with the page and no headers, which an ordinary HTTP client rejects. So
 * the request is written to a socket by hand and whatever comes back is read.
 *
 * The printer is switched to DHCP rather than given a fixed address: the app
 * cannot know which addresses the gym's router hands out, and a clash with a
 * laptop would be worse than a lease. The Device hub tells the owner to
 * reserve the address the router gave it.
 */
final class PrinterNetworkConfig {

    static final int PORT = 80;

    private static final int CONNECT_TIMEOUT_MS = 3_000;
    private static final int READ_TIMEOUT_MS = 6_000;

    /** The settings form, as these modules name it. */
    static final String CONFIG_PATH = "/ip_config.htm";
    static final String RESTART_PATH = "/reset_prt.htm?reboot=Restart";

    /**
     * The form submitted for DHCP. The address boxes are disabled on the page
     * once DHCP is picked, so a browser would leave them out too. The module
     * waits this many seconds for a lease before falling back to its fixed
     * address, so a router that answers at once is not kept waiting.
     */
    static final String DHCP_QUERY = "dhcp_mode=1&DHCP_time=30&__use_dhcp=0&save=+Save+";

    private PrinterNetworkConfig() {
    }

    /** Whether a page is the settings form this class knows how to fill in. */
    static boolean isConfigurable(@Nullable String page) {
        return page != null && page.contains("name=dhcp_mode") && page.contains("name=IP_1");
    }

    /** The page of an HTTP answer, whether or not it came with headers (HTTP/0.9 sends none). */
    @NonNull
    static String bodyOf(@NonNull byte[] answer) {
        String text = new String(answer, StandardCharsets.ISO_8859_1);
        if (!text.startsWith("HTTP/")) {
            return text;
        }

        int blank = text.indexOf("\r\n\r\n");
        if (blank < 0) {
            blank = text.indexOf("\n\n");

            return blank < 0 ? "" : text.substring(blank + 2);
        }

        return text.substring(blank + 4);
    }

    /**
     * Switch the printer at this address to DHCP and restart it. True when
     * the printer showed the form this class knows and took both requests;
     * false when it has some other settings page, or none.
     */
    static boolean switchToDhcp(@NonNull String host, @Nullable InetAddress from) {
        return switchToDhcp(host, PORT, from);
    }

    /** As above, on a port other than 80: for a test's stand-in printer. */
    static boolean switchToDhcp(@NonNull String host, int port, @Nullable InetAddress from) {
        String form = get(host, port, CONFIG_PATH, from);
        if (!isConfigurable(form)) {
            return false;
        }

        String saved = get(host, port, CONFIG_PATH + "?" + DHCP_QUERY, from);
        if (saved == null) {
            return false;
        }

        return get(host, port, RESTART_PATH, from) != null;
    }

    /** GET a page, HTTP/0.9 and all. Null when the printer did not answer. */
    @Nullable
    static String get(@NonNull String host, @NonNull String path, @Nullable InetAddress from) {
        return get(host, PORT, path, from);
    }

    @Nullable
    static String get(@NonNull String host, int port, @NonNull String path, @Nullable InetAddress from) {
        try (Socket socket = new Socket()) {
            if (from != null) {
                socket.bind(new InetSocketAddress(from, 0));
            }
            socket.connect(new InetSocketAddress(host, port), CONNECT_TIMEOUT_MS);
            socket.setSoTimeout(READ_TIMEOUT_MS);

            OutputStream out = socket.getOutputStream();
            out.write(("GET " + path + " HTTP/1.0\r\nHost: " + host + "\r\nConnection: close\r\n\r\n").getBytes(StandardCharsets.ISO_8859_1));
            out.flush();

            ByteArrayOutputStream answer = new ByteArrayOutputStream();
            byte[] buffer = new byte[2048];
            InputStream in = socket.getInputStream();
            int read;
            while ((read = in.read(buffer)) >= 0) {
                answer.write(buffer, 0, read);
                if (answer.size() > 256 * 1024) {
                    break;
                }
            }

            return bodyOf(answer.toByteArray());
        } catch (Exception e) {
            return null;
        }
    }
}
