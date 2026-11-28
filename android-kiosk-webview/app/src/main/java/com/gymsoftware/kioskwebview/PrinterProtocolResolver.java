package com.gymsoftware.kioskwebview;

import android.content.Context;
import android.content.SharedPreferences;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONException;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.Locale;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

/**
 * Works out which picture format a network printer takes: ESC/POS, which is
 * what Epson and most others use, or StarPRNT, which is Star's own.
 *
 * It matters because each prints the other's commands as text. A receipt
 * picture sent in the wrong format comes out as pages of random characters
 * until the roll runs out.
 *
 * The printer is asked on port 80 first, where it serves its own settings
 * page. A Star says so on that page. Anything that does not is treated as
 * ESC/POS, and is then asked its make and model on the print port with the
 * ESC/POS identity query (GS I), three bytes the printer answers without
 * printing. Most cheap printers have a settings page that names no model
 * (the Ethernet module's, not the printer's), and this is the only way to
 * put a name beside their address in the Device hub.
 *
 * The answer is remembered per address. A printer whose settings page could
 * not be reached is not remembered, so a printer that was switched off when
 * first asked is not stuck with a guess.
 */
final class PrinterProtocolResolver {

    static final String PROTOCOL_ESCPOS = "escpos";
    static final String PROTOCOL_STAR = "star";

    private static final String PREFS_NAME = "kiosk_printer_identity";
    private static final int PROBE_TIMEOUT_MS = 2_500;
    private static final int MAX_BODY = 20_000;

    // The identity query answers in a few bytes; a printer that does not
    // understand it answers nothing, and this is how long that costs.
    private static final int IDENTITY_READ_TIMEOUT_MS = 1_500;

    /**
     * Office printers (an HP or Brother on the same network, say) take print
     * jobs over IPP on this port; receipt printers do not. One that answers
     * here is not asked the identity query, which it would print as a page.
     */
    private static final int IPP_PORT = 631;
    private static final int IPP_PROBE_TIMEOUT_MS = 1_000;

    /** GS I n: ask the printer about itself. 66 is its maker, 67 its model. */
    private static final byte[] GS_I_MAKER = {0x1d, 0x49, 66};
    private static final byte[] GS_I_MODEL = {0x1d, 0x49, 67};

    private static final String[] STAR_MARKERS = {
            "tsp100", "tsp143", "tsp654", "tsp847", "tsp100iv",
            "mc-print", "mcprint", "mcp31", "mcp21", "star micronics",
    };
    private static final Pattern MODEL = Pattern.compile("tsp\\d{3}[a-z]*|mc-?print\\w*", Pattern.CASE_INSENSITIVE);

    static final class Identity {
        @NonNull
        final String make;
        @NonNull
        final String model;
        @NonNull
        final String protocol;

        Identity(@NonNull String make, @NonNull String model, @NonNull String protocol) {
            this.make = make;
            this.model = model;
            this.protocol = protocol;
        }
    }

    private final SharedPreferences prefs;

    PrinterProtocolResolver(@NonNull Context context) {
        this.prefs = context.getApplicationContext().getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
    }

    /** The format for this address. Blocks while it asks, the first time. */
    @NonNull
    String protocolFor(@Nullable String host) {
        if (host == null || host.trim().isEmpty()) {
            return PROTOCOL_ESCPOS;
        }

        String cached = prefs.getString(key(host), null);
        if (cached != null) {
            try {
                return new JSONObject(cached).optString("protocol", PROTOCOL_ESCPOS);
            } catch (JSONException e) {
                // Unreadable, so ask again.
            }
        }

        Identity identity = lookUp(host);

        return identity == null ? PROTOCOL_ESCPOS : identity.protocol;
    }

    /**
     * Ask a printer what it is, and remember the answer for its first job.
     *
     * Null when its settings page could not be reached. Blocks while it asks.
     */
    @Nullable
    Identity lookUp(@NonNull String host) {
        return lookUp(host, PrinterTarget.DEFAULT_PORT);
    }

    /**
     * As above, for a printer on a port other than the usual one.
     *
     * @param port the print port, where the identity query is sent when the
     *             settings page did not say what the printer is
     */
    @Nullable
    Identity lookUp(@NonNull String host, int port) {
        Identity identity = identify(host, port);
        if (identity == null) {
            return null;
        }

        try {
            JSONObject json = new JSONObject();
            json.put("make", identity.make);
            json.put("model", identity.model);
            json.put("protocol", identity.protocol);
            prefs.edit().putString(key(host), json.toString()).apply();
        } catch (JSONException e) {
            // Not remembered this time. The next job asks again.
        }

        return identity;
    }

    /**
     * Null when neither the settings page nor the print port answered, which
     * is not an answer. A page that named the printer settles it; otherwise
     * the printer itself is asked.
     */
    @Nullable
    private Identity identify(@NonNull String host, int port) {
        String body = fetch("http://" + host + "/");
        if (body == null) {
            body = fetch("http://" + host + "/index.htm");
        }

        Identity fromPage = body == null ? null : identityForBody(body);
        if (fromPage != null && !fromPage.make.isEmpty()) {
            return fromPage;
        }

        if (isOfficePrinter(host)) {
            return new Identity("", "Office printer", PROTOCOL_ESCPOS);
        }

        String[] names = askPrinter(host, port);
        if (names == null) {
            return fromPage;
        }

        return new Identity(names[0], names[1], fromPage == null ? PROTOCOL_ESCPOS : fromPage.protocol);
    }

    /**
     * The printer's own answer to the ESC/POS identity query: its maker and
     * model, each as it says them ("Epson", "TM-T88III"). Null when the
     * printer did not answer, or answered nothing readable.
     */
    @Nullable
    static String[] askPrinter(@NonNull String host, int port) {
        try (Socket socket = new Socket()) {
            socket.connect(new InetSocketAddress(host, port), PROBE_TIMEOUT_MS);
            socket.setSoTimeout(IDENTITY_READ_TIMEOUT_MS);
            OutputStream out = socket.getOutputStream();
            InputStream in = socket.getInputStream();

            String maker = nameCase(identityReply(ask(out, in, GS_I_MAKER)));
            String model = identityReply(ask(out, in, GS_I_MODEL));
            if (maker.isEmpty() && model.isEmpty()) {
                return null;
            }

            return new String[] {maker, model};
        } catch (Exception e) {
            return null;
        }
    }

    /** Whether this is an office printer: one that takes IPP, which no receipt printer does. */
    static boolean isOfficePrinter(@NonNull String host) {
        try (Socket socket = new Socket()) {
            socket.connect(new InetSocketAddress(host, IPP_PORT), IPP_PROBE_TIMEOUT_MS);

            return true;
        } catch (Exception e) {
            return false;
        }
    }

    /** Send one query and read its reply, which ends with a NUL. */
    @NonNull
    private static byte[] ask(@NonNull OutputStream out, @NonNull InputStream in, @NonNull byte[] query) throws Exception {
        out.write(query);
        out.flush();

        ByteArrayOutputStream reply = new ByteArrayOutputStream();
        int next;
        try {
            while (reply.size() < 80 && (next = in.read()) >= 0) {
                reply.write(next);
                if (next == 0) {
                    break;
                }
            }
        } catch (java.net.SocketTimeoutException e) {
            // Whatever arrived is the reply.
        }

        return reply.toByteArray();
    }

    /**
     * The text of an identity reply: "_TM-T88III\0" gives "TM-T88III". The
     * leading underscore is the header the printer puts on every such
     * answer, and anything that is not plain readable text is no name.
     */
    @NonNull
    static String identityReply(@NonNull byte[] reply) {
        StringBuilder text = new StringBuilder();
        for (byte b : reply) {
            int c = b & 0xff;
            if (c == 0) {
                break;
            }
            if (c < 0x20 || c > 0x7e) {
                return "";
            }
            text.append((char) c);
        }

        String name = text.toString().trim();
        if (name.startsWith("_")) {
            name = name.substring(1).trim();
        }

        return name;
    }

    /** "EPSON" as "Epson"; a name with any lower case in it is left as the printer wrote it. */
    @NonNull
    static String nameCase(@NonNull String name) {
        if (name.isEmpty() || !name.equals(name.toUpperCase(Locale.US))) {
            return name;
        }

        return name.charAt(0) + name.substring(1).toLowerCase(Locale.US);
    }

    @Nullable
    private String fetch(@NonNull String address) {
        HttpURLConnection connection = null;
        try {
            connection = (HttpURLConnection) new URL(address).openConnection();
            connection.setConnectTimeout(PROBE_TIMEOUT_MS);
            connection.setReadTimeout(PROBE_TIMEOUT_MS);
            connection.setRequestMethod("GET");
            connection.setInstanceFollowRedirects(true);
            connection.setRequestProperty("User-Agent", "GymSoftwareKiosk PrinterId");

            int status = connection.getResponseCode();
            if (status < 200 || status > 399) {
                return null;
            }

            try (InputStream in = connection.getInputStream()) {
                ByteArrayOutputStream out = new ByteArrayOutputStream();
                byte[] buffer = new byte[4096];
                int read;
                while (out.size() < MAX_BODY && (read = in.read(buffer)) != -1) {
                    out.write(buffer, 0, read);
                }

                return new String(out.toByteArray(), StandardCharsets.UTF_8);
            }
        } catch (Exception e) {
            return null;
        } finally {
            if (connection != null) {
                connection.disconnect();
            }
        }
    }

    @NonNull
    private static String key(@NonNull String host) {
        return "proto:" + host.trim().toLowerCase(Locale.US);
    }

    /**
     * Which format a printer takes, going by what its settings page says.
     *
     * It only says Star on a positive match. Nearly every receipt printer is
     * ESC/POS, and calling one of those a Star would break it, so the word
     * "star" alone is not enough: it also turns up in a café's name or a
     * five-star rating.
     */
    @NonNull
    static Identity identityForBody(@Nullable String body) {
        String text = body == null ? "" : body;
        String lower = text.toLowerCase(Locale.US);

        boolean star = lower.contains("star") && lower.contains("web configuration");
        for (String marker : STAR_MARKERS) {
            if (lower.contains(marker)) {
                star = true;
                break;
            }
        }

        Matcher matcher = MODEL.matcher(text);
        String model = matcher.find() ? matcher.group().toUpperCase(Locale.US) : "";

        if (star) {
            return new Identity("Star", model.isEmpty() ? "Star" : model, PROTOCOL_STAR);
        }

        return new Identity("", model, PROTOCOL_ESCPOS);
    }
}
