package com.gymsoftware.kioskwebview;

import android.app.Activity;
import android.os.Handler;
import android.os.Looper;
import android.util.Log;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.util.ArrayList;
import java.util.Collections;
import java.util.HashSet;
import java.util.List;
import java.util.Set;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Prints the till's receipts and opens its cash drawer.
 *
 * A web page cannot open a connection to a receipt printer, so the till page
 * hands its printing to this app: window.GymPosPrinter. The page builds the
 * receipt and passes it over; from then on this tablet owns it — it is saved
 * to the tablet's own queue before printLocalJob returns, and printed from
 * there, with retries, whether or not the gym's site can be reached.
 *
 * As with the card reader, nothing here calls the gym's site. The page is the
 * thing that is signed in, so the page tells this app which printer the till
 * is set to, and this app tells the page how each job went through
 * 'gym-pos-print' events. The one thing it does look at for itself is the
 * gym's own network, to find the printers on it (scanForPrinters).
 *
 * Every method answers with a JSON string or nothing, because that is all a
 * WebView JavaScript bridge can carry.
 */
final class PosPrinterBridge implements PrintQueueWorker.Listener {

    /** The name the page finds this under. */
    static final String JS_NAME = "GymPosPrinter";

    private static final String TAG = "GymPosPrinter";

    // The pulse most cash drawers open on: pin 2 of the printer's drawer
    // socket, 50ms on, 500ms before another is allowed.
    private static final int DRAWER_PIN = 0;
    private static final int DRAWER_ON = 25;
    private static final int DRAWER_OFF = 250;

    private final WebView webView;
    private final Handler main = new Handler(Looper.getMainLooper());

    private final PrintQueue queue;
    private final PrinterStore printers;
    private final ReceiptBrandingCache branding;
    private final ReceiptRasterizer rasterizer;
    private final PrintQueueWorker worker;

    /** The drawer has its own thread, so it opens now and not behind a receipt that is retrying. */
    private final ExecutorService drawerExecutor = Executors.newSingleThreadExecutor();

    /** Looking for printers takes a few seconds, and a receipt must not wait behind it. */
    private final ExecutorService scanExecutor = Executors.newSingleThreadExecutor();
    private final AtomicBoolean scanning = new AtomicBoolean(false);
    private final PrinterScanner scanner = new PrinterScanner();
    private final PrinterProtocolResolver identities;

    /**
     * The printers the last search found on the gym's own network. A printer
     * just moved onto it is whatever answers that was not among them.
     */
    private final Set<String> seenOnOwnNetwork = Collections.synchronizedSet(new HashSet<String>());

    /** A connectivity check is quick and must not queue behind a search. */
    private final ExecutorService checkExecutor = Executors.newSingleThreadExecutor();

    // A printer that was just moved restarts and asks for an address; this is
    // how long it is given to turn up, and how often the network is looked at.
    private static final long ADOPT_WAIT_MS = 75_000L;
    private static final long ADOPT_POLL_MS = 4_000L;

    // Long enough for a printer on slow Wi-Fi to answer a connection.
    private static final int CHECK_TIMEOUT_MS = 1_500;

    private volatile boolean destroyed = false;

    PosPrinterBridge(@NonNull Activity activity, @NonNull WebView webView) {
        this.webView = webView;
        this.queue = new PrintQueue(activity);
        this.printers = new PrinterStore(activity);
        this.branding = new ReceiptBrandingCache(activity);
        this.rasterizer = new ReceiptRasterizer(activity);
        this.worker = new PrintQueueWorker(activity, queue, printers, branding, rasterizer::capture, this);
        this.identities = new PrinterProtocolResolver(activity);
    }

    /** Start printing whatever was left in the queue when the app last closed. */
    void start() {
        worker.start();
    }

    void destroy() {
        destroyed = true;
        worker.stop();
        rasterizer.destroy();
        drawerExecutor.shutdownNow();
        scanExecutor.shutdownNow();
        checkExecutor.shutdownNow();
    }

    // ── What the page can ask for ────────────────────────────────────────

    /**
     * Print a job the page has built.
     *
     * The job is saved before this returns. Answers {"ok":true} when the
     * tablet has taken it, with "deduped":true when that same piece of paper
     * is already printed or waiting. Answers {"ok":false,"error":"…"} when it
     * will not be printed, so the page can do something else about it.
     *
     * @param jobJson {"job_type", "html", "payload", "paper", "dedup_key",
     *                "client_ref", and optionally "printer_address" and
     *                "printer_name" to print somewhere other than the till's
     *                own receipt printer}
     */
    @JavascriptInterface
    @NonNull
    public String printLocalJob(@Nullable String jobJson) {
        try {
            PrintQueueItem item = PrintQueueItem.fromBridgeJson(new JSONObject(jobJson == null ? "" : jobJson));
            if (item == null) {
                return refusal("invalid_job");
            }

            // With no printer to send it to, say so now. Left in the queue it
            // would only be given up on a day later, with nobody told.
            boolean hasPrinter = item.printerAddress != null
                    ? PrinterTarget.parse(item.printerName, item.printerAddress) != null
                    : printers.receiptPrinter() != null;
            if (!hasPrinter) {
                return refusal("no_printer_configured");
            }

            String outcome = queue.enqueue(item);
            if (PrintQueue.ERROR.equals(outcome)) {
                return refusal("enqueue_failed");
            }
            if (PrintQueue.QUEUED.equals(outcome)) {
                worker.signal();
            }

            return new JSONObject()
                    .put("ok", true)
                    .put("id", item.id)
                    .put("deduped", PrintQueue.DEDUPED.equals(outcome))
                    .toString();
        } catch (Throwable t) {
            Log.w(TAG, "Could not take a print job", t);

            return refusal("exception");
        }
    }

    /** How many jobs are waiting and what last went wrong: {"pending", "last_error"}. */
    @JavascriptInterface
    @NonNull
    public String getPrintQueueStatus() {
        try {
            String error = queue.lastError();

            return new JSONObject()
                    .put("pending", queue.pendingCount())
                    .put("last_error", error == null ? JSONObject.NULL : error)
                    .toString();
        } catch (Throwable t) {
            return "{\"pending\":0,\"last_error\":null}";
        }
    }

    /**
     * Keep the gym's receipt header and footer for text receipts.
     *
     * The same block also says which printer the till is set to, under
     * "printer", so a till that has only just loaded already knows where to
     * print. A block without that key leaves the printer as it was.
     */
    @JavascriptInterface
    public void updateBrandingCache(@Nullable String json) {
        try {
            branding.store(json);

            JSONObject parsed = new JSONObject(json == null ? "" : json);
            if (parsed.has("printer")) {
                printers.save(parsed.optJSONObject("printer"));
            }
        } catch (Throwable t) {
            Log.w(TAG, "Could not keep the receipt details", t);
        }
    }

    /**
     * Which printer this till prints to, straight after somebody chose one.
     *
     * @param printerJson {"name", "address", "connection_type"}, or "" or
     *                    "null" when the till is no longer set to print
     */
    @JavascriptInterface
    public void setReceiptPrinter(@Nullable String printerJson) {
        try {
            String raw = printerJson == null ? "" : printerJson.trim();
            printers.save(raw.isEmpty() || "null".equals(raw) ? null : new JSONObject(raw));
        } catch (Throwable t) {
            Log.w(TAG, "Could not keep the till's printer", t);
        }
    }

    /**
     * Open the cash drawer, which is wired to the receipt printer.
     *
     * Answers {"ok":false,"error":"no_printer_configured"} when the till has
     * no printer, so the page can say so. Otherwise answers ok at once and
     * sends the pulse in the background; a 'gym-pos-print' event of type
     * 'drawer' says whether the printer took it.
     */
    @JavascriptInterface
    @NonNull
    public String openCashDrawer(@Nullable String payloadJson) {
        final PrinterTarget target = printers.receiptPrinter();
        if (target == null || destroyed) {
            return refusal("no_printer_configured");
        }

        final byte[] pulse = drawerPulse(payloadJson);

        try {
            drawerExecutor.execute(() -> {
                String error = "";
                try {
                    worker.transportFor(target).send(target, pulse);
                } catch (Exception e) {
                    error = "printer_unreachable: " + e.getMessage();
                    Log.w(TAG, "The cash drawer did not open", e);
                }

                emit("drawer", error.isEmpty() ? "opened" : "failed", null, target.name, error, 1);
            });
        } catch (RuntimeException e) {
            return refusal("exception");
        }

        return "{\"ok\":true}";
    }

    /**
     * Look for receipt printers on the network this tablet is on.
     *
     * Answers at once: {"ok":true} when the search has started,
     * {"ok":false,"error":"no_network"} when the tablet is on no local
     * network, or "scan_in_progress" when one is already running. What it
     * found arrives a few seconds later as a 'gym-pos-printer-scan' event.
     *
     * Nothing is sent to any printer, so no paper is fed.
     *
     * @param optionsJson {"skip": ["192.168.1.50"]}: the addresses of the
     *                    printers already set up, which are left alone
     */
    @JavascriptInterface
    @NonNull
    public String scanForPrinters(@Nullable String optionsJson) {
        if (destroyed) {
            return refusal("exception");
        }

        final List<String> subnets = PrinterScanner.localSubnets();
        if (subnets.isEmpty()) {
            return refusal("no_network");
        }

        if (!scanning.compareAndSet(false, true)) {
            return refusal("scan_in_progress");
        }

        final Set<String> skip = skippedHosts(optionsJson);

        try {
            scanExecutor.execute(() -> {
                JSONObject detail = new JSONObject();
                try {
                    List<PrinterScanner.Found> found = new ArrayList<>(scanner.scan(subnets, skip));
                    seenOnOwnNetwork.clear();
                    for (PrinterScanner.Found printer : found) {
                        seenOnOwnNetwork.add(printer.host);
                    }
                    // Then the networks printers ship on, where one fresh
                    // from the box is still sitting. Only a rooted tablet
                    // can look there; the others find nothing and say so.
                    List<String> factory = PrinterScanner.factorySubnetsToSearch(subnets);
                    boolean searchedFactory = !factory.isEmpty() && RootShell.available();
                    if (searchedFactory) {
                        found.addAll(scanner.scanFactoryNetworks(subnets, skip));
                    }

                    detail.put("subnets", new JSONArray(subnets));
                    detail.put("factory_subnets", new JSONArray(searchedFactory ? factory : new ArrayList<String>()));
                    detail.put("printers", describe(found));
                    detail.put("status", "done");
                } catch (Throwable t) {
                    Log.w(TAG, "The search for printers did not finish", t);
                    try {
                        detail.put("status", "failed");
                        detail.put("error", "exception");
                    } catch (JSONException e) {
                        // Sent as it is. The page reads a missing status as a failure.
                    }
                } finally {
                    scanning.set(false);
                }

                dispatch("gym-pos-printer-scan", detail);
            });
        } catch (RuntimeException e) {
            scanning.set(false);

            return refusal("exception");
        }

        return "{\"ok\":true}";
    }

    @NonNull
    private static Set<String> skippedHosts(@Nullable String optionsJson) {
        Set<String> hosts = new HashSet<>();
        try {
            JSONArray skip = new JSONObject(optionsJson == null ? "" : optionsJson).optJSONArray("skip");
            for (int i = 0; skip != null && i < skip.length(); i++) {
                String host = PrinterScanner.hostOf(skip.optString(i, ""));
                if (host != null) {
                    hosts.add(host);
                }
            }
        } catch (JSONException e) {
            // Nothing to leave alone.
        }

        return hosts;
    }

    /**
     * Each printer found, with its make and model where it says.
     *
     * A printer is asked on its settings page, never on its print port. One
     * with no settings page is still a printer: it is listed by its address.
     */
    @NonNull
    private JSONArray describe(@NonNull List<PrinterScanner.Found> found) throws JSONException {
        JSONArray printers = new JSONArray();
        if (found.isEmpty()) {
            return printers;
        }

        // All asked at once: one with no settings page takes five seconds to
        // say nothing, and a gym with several must not wait that long for each.
        ExecutorService asking = Executors.newFixedThreadPool(Math.min(found.size(), 8));
        try {
            List<Future<PrinterProtocolResolver.Identity>> answers = new ArrayList<>();
            for (final PrinterScanner.Found printer : found) {
                // One on a factory network is out of reach again by now:
                // the borrowed address is gone. It is listed by its address.
                answers.add(printer.onFactoryNetwork() ? null : asking.submit(() -> identities.lookUp(printer.host, printer.port)));
            }

            for (int i = 0; i < found.size(); i++) {
                PrinterScanner.Found printer = found.get(i);
                PrinterProtocolResolver.Identity identity = null;
                try {
                    Future<PrinterProtocolResolver.Identity> answer = answers.get(i);
                    identity = answer == null ? null : answer.get();
                } catch (Exception e) {
                    // Listed by its address.
                }

                printers.put(new JSONObject()
                        .put("host", printer.host)
                        .put("port", printer.port)
                        .put("address", printer.address())
                        .put("network", printer.network == null ? JSONObject.NULL : printer.network)
                        .put("make", identity == null ? "" : identity.make)
                        .put("model", identity == null ? "" : identity.model));
            }
        } finally {
            asking.shutdownNow();
        }

        return printers;
    }

    /**
     * Move a printer the search found on a factory network onto the gym's
     * network, so the till can print to it.
     *
     * The printer is switched to DHCP through its own settings page and
     * restarted; the gym's router then gives it an address, and the search
     * is run again to learn which. Answers {"ok":true} at once; the outcome
     * arrives as a 'gym-pos-printer-adopt' event: {"status":"done", "host",
     * "port", "address", "make", "model"} with the printer's new address, or
     * {"status":"failed","error":"no_root" | "unsupported_printer" |
     * "not_found_after" | "exception"}.
     *
     * Only the module this app knows the settings page of can be moved
     * ("unsupported_printer" for the rest); and only a rooted tablet can
     * reach the printer to try ("no_root").
     *
     * @param optionsJson {"host":"192.168.123.100", "skip":["192.168.1.50"]}
     *                    — the printer to move, and the printers already set
     *                    up, which the search afterwards leaves alone
     */
    @JavascriptInterface
    @NonNull
    public String adoptPrinter(@Nullable String optionsJson) {
        if (destroyed) {
            return refusal("exception");
        }

        final String host;
        try {
            host = new JSONObject(optionsJson == null ? "" : optionsJson).optString("host", "").trim();
        } catch (JSONException e) {
            return refusal("exception");
        }
        if (host.isEmpty()) {
            return refusal("exception");
        }

        final List<String> subnets = PrinterScanner.localSubnets();
        if (subnets.isEmpty()) {
            return refusal("no_network");
        }

        if (!scanning.compareAndSet(false, true)) {
            return refusal("scan_in_progress");
        }

        final Set<String> skip = skippedHosts(optionsJson);

        try {
            scanExecutor.execute(() -> {
                JSONObject detail = new JSONObject();
                try {
                    String error = moveOntoThisNetwork(host, subnets, skip, detail);
                    detail.put("status", error == null ? "done" : "failed");
                    if (error != null) {
                        detail.put("error", error);
                    }
                } catch (Throwable t) {
                    Log.w(TAG, "Moving the printer did not finish", t);
                    try {
                        detail.put("status", "failed");
                        detail.put("error", "exception");
                    } catch (JSONException e) {
                        // Sent as it is.
                    }
                } finally {
                    scanning.set(false);
                }

                dispatch("gym-pos-printer-adopt", detail);
            });
        } catch (RuntimeException e) {
            scanning.set(false);

            return refusal("exception");
        }

        return "{\"ok\":true}";
    }

    /** Null when the printer is now on the gym's network and described in detail; else why not. */
    @Nullable
    private String moveOntoThisNetwork(@NonNull String host, @NonNull List<String> subnets, @NonNull Set<String> skip,
                                       @NonNull JSONObject detail) throws JSONException {
        NetworkAlias alias = NetworkAlias.borrow(NetworkAlias.subnetOf(host), subnets.get(0));
        if (alias == null) {
            return "no_root";
        }

        try {
            if (!PrinterNetworkConfig.switchToDhcp(host, alias.address)) {
                return "unsupported_printer";
            }
        } finally {
            alias.release();
        }

        // The printer restarts and asks the router for an address. It shows
        // up on the gym's network within a few seconds, usually; this keeps
        // looking for a minute before giving up on it.
        Set<String> leaveAlone = new HashSet<>(skip);
        leaveAlone.addAll(seenOnOwnNetwork);

        long deadline = System.currentTimeMillis() + ADOPT_WAIT_MS;
        while (System.currentTimeMillis() < deadline) {
            List<PrinterScanner.Found> arrived = scanner.scan(subnets, leaveAlone);
            if (!arrived.isEmpty()) {
                JSONArray described = describe(arrived);
                JSONObject printer = described.getJSONObject(0);
                detail.put("host", printer.getString("host"));
                detail.put("port", printer.getInt("port"));
                detail.put("address", printer.getString("address"));
                detail.put("make", printer.getString("make"));
                detail.put("model", printer.getString("model"));
                detail.put("printers", described);

                return null;
            }

            try {
                Thread.sleep(ADOPT_POLL_MS);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();

                return "exception";
            }
        }

        return "not_found_after";
    }

    /**
     * Whether each of the till's printers can be reached right now.
     *
     * Each network address is connected to on its print port and dropped at
     * once, the same as the search; nothing is sent, and the connection is
     * reset so a printer that takes any connection for a job sees one that
     * was called off. Answers {"ok":true}; the result arrives as a
     * 'gym-pos-printer-status' event: {"status":"done", "printers":
     * [{"address", "online": true|false}]}. A Bluetooth printer is not on the
     * network, so it is left out.
     *
     * @param optionsJson {"addresses":["192.168.1.50", "192.168.1.51:9100"]}
     */
    @JavascriptInterface
    @NonNull
    public String checkPrinters(@Nullable String optionsJson) {
        if (destroyed) {
            return refusal("exception");
        }

        final List<PrinterTarget> targets = new ArrayList<>();
        try {
            JSONArray addresses = new JSONObject(optionsJson == null ? "" : optionsJson).optJSONArray("addresses");
            for (int i = 0; addresses != null && i < addresses.length(); i++) {
                PrinterTarget target = PrinterTarget.parse("", addresses.optString(i, ""));
                if (target != null && !target.isBluetooth()) {
                    targets.add(target);
                }
            }
        } catch (JSONException e) {
            return refusal("exception");
        }

        try {
            checkExecutor.execute(() -> {
                JSONObject detail = new JSONObject();
                try {
                    JSONArray printers = new JSONArray();
                    for (PrinterTarget target : targets) {
                        printers.put(new JSONObject()
                                .put("address", target.port == PrinterTarget.DEFAULT_PORT ? target.host : target.host + ":" + target.port)
                                .put("online", PrinterScanner.answers(target.host, target.port, CHECK_TIMEOUT_MS)));
                    }
                    detail.put("printers", printers);
                    detail.put("status", "done");
                } catch (Throwable t) {
                    Log.w(TAG, "Checking the printers did not finish", t);
                    try {
                        detail.put("status", "failed");
                        detail.put("error", "exception");
                    } catch (JSONException e) {
                        // Sent as it is.
                    }
                }

                dispatch("gym-pos-printer-status", detail);
            });
        } catch (RuntimeException e) {
            return refusal("exception");
        }

        return "{\"ok\":true}";
    }

    // ── How each job went ────────────────────────────────────────────────

    @Override
    public void onPrinted(@NonNull PrintQueueItem item, @NonNull PrinterTarget target) {
        emit("job", "printed", item, target.name, "", item.attempts + 1);
    }

    @Override
    public void onFailed(@NonNull PrintQueueItem item, @NonNull String printerName, @NonNull String error,
                         int attempt, boolean gaveUp) {
        emit("job", gaveUp ? "failed" : "retrying", item, printerName, error, attempt);
    }

    /**
     * Tell the page, as a 'gym-pos-print' event.
     *
     * detail: {"type": "job" | "drawer", "status": "printed" | "retrying" |
     * "failed" | "opened", "printer", "error", "attempt", and for a job its
     * "id", "job_type" and "client_ref"}
     */
    private void emit(@NonNull String type, @NonNull String status, @Nullable PrintQueueItem item,
                      @NonNull String printerName, @NonNull String error, int attempt) {
        if (destroyed) {
            return;
        }

        JSONObject detail = new JSONObject();
        try {
            detail.put("type", type);
            detail.put("status", status);
            detail.put("printer", printerName);
            detail.put("error", error);
            detail.put("attempt", attempt);
            if (item != null) {
                detail.put("id", item.id);
                detail.put("job_type", item.jobType);
                detail.put("client_ref", item.clientRef);
            }
        } catch (JSONException e) {
            return;
        }

        dispatch("gym-pos-print", detail);
    }

    /** Raise an event on the page's window. */
    private void dispatch(@NonNull String event, @NonNull JSONObject detail) {
        if (destroyed) {
            return;
        }

        String script = "window.dispatchEvent(new CustomEvent('" + event + "',{detail:" + detail + "}))";

        main.post(() -> {
            try {
                if (!destroyed) {
                    webView.evaluateJavascript(script, null);
                }
            } catch (Throwable t) {
                Log.w(TAG, "Could not tell the page what happened", t);
            }
        });
    }

    /**
     * The drawer pulse for this request.
     *
     * Most drawers open on the default. One wired to the printer's other pin,
     * or one that needs a longer kick, can be given its own under "pulse":
     * {"pin": 0 or 1, "on_ms", "off_ms"}, the last two in the printer's 2ms
     * units and so 0 to 255.
     */
    @NonNull
    private static byte[] drawerPulse(@Nullable String payloadJson) {
        JSONObject pulse = null;
        try {
            pulse = new JSONObject(payloadJson == null ? "" : payloadJson).optJSONObject("pulse");
        } catch (JSONException e) {
            // No settings sent, so the default pulse.
        }

        if (pulse == null) {
            return EscPosTextRenderer.drawerPulse(DRAWER_PIN, DRAWER_ON, DRAWER_OFF);
        }

        return EscPosTextRenderer.drawerPulse(
                inByteRange(pulse.optInt("pin", DRAWER_PIN), DRAWER_PIN),
                inByteRange(pulse.optInt("on_ms", DRAWER_ON), DRAWER_ON),
                inByteRange(pulse.optInt("off_ms", DRAWER_OFF), DRAWER_OFF)
        );
    }

    private static int inByteRange(int value, int fallback) {
        return value < 0 || value > 255 ? fallback : value;
    }

    @NonNull
    private static String refusal(@NonNull String error) {
        return "{\"ok\":false,\"error\":\"" + error + "\"}";
    }
}
