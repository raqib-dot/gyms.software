package com.gymsoftware.kioskwebview;

import android.app.Activity;
import android.bluetooth.BluetoothAdapter;
import android.content.Intent;
import android.os.Handler;
import android.os.Looper;
import android.text.TextUtils;
import android.util.Log;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.core.app.ActivityCompat;

import com.stripe.stripeterminal.Terminal;
import com.stripe.stripeterminal.external.callable.Callback;
import com.stripe.stripeterminal.external.callable.Cancelable;
import com.stripe.stripeterminal.external.callable.ConnectionTokenCallback;
import com.stripe.stripeterminal.external.callable.ConnectionTokenProvider;
import com.stripe.stripeterminal.external.callable.DiscoveryListener;
import com.stripe.stripeterminal.external.callable.MobileReaderListener;
import com.stripe.stripeterminal.external.callable.PaymentIntentCallback;
import com.stripe.stripeterminal.external.callable.ReaderCallback;
import com.stripe.stripeterminal.external.callable.TerminalListener;
import com.stripe.stripeterminal.external.models.ConnectionConfiguration;
import com.stripe.stripeterminal.external.models.ConnectionStatus;
import com.stripe.stripeterminal.external.models.ConnectionTokenException;
import com.stripe.stripeterminal.external.models.DiscoveryConfiguration;
import com.stripe.stripeterminal.external.models.PaymentIntent;
import com.stripe.stripeterminal.external.models.Reader;
import com.stripe.stripeterminal.external.models.ReaderDisplayMessage;
import com.stripe.stripeterminal.external.models.ReaderInputOptions;
import com.stripe.stripeterminal.external.models.ReaderSoftwareUpdate;
import com.stripe.stripeterminal.external.models.TerminalException;
import com.stripe.stripeterminal.log.LogLevel;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicLong;

/**
 * Takes a card on a Bluetooth reader paired with this tablet.
 *
 * Stripe cannot put an amount on a handheld reader. A WisePad 3 has no
 * connection of its own — it talks to this app over Bluetooth, and this SDK is
 * the only thing that can ask it for a card. So the split is: the server
 * creates the PaymentIntent and stays the authority on whether money moved,
 * and this class collects and confirms it. The page polls the server either
 * way, so a payment is never recorded on the strength of what happens here.
 *
 * Two things are deliberately not done in Java:
 *
 *  - No HTTP. A connection token means an authenticated call to the gym's own
 *    site, and the page is the thing that is signed in — a till holds a staff
 *    session, a kiosk holds its token and secret. So the SDK's token request
 *    is passed out to the page and the answer comes back through
 *    deliverConnectionToken.
 *  - No success reporting. The page hears 'confirmed' and then waits for the
 *    server's own reading of the PaymentIntent. If this app dies between the
 *    tap and the reply, the money is still findable, because Stripe and the
 *    server both know about it and neither depends on this process.
 */
final class StripeTerminalBridge implements CardReaderBridge {

    private static final String TAG = "GymCardReader";

    /** Its own request code, so MainActivity's camera grant is untouched. */
    private static final int REQUEST_CARD_READER_PERMISSIONS = 4711;

    /**
     * How long to keep looking for readers. Zero means until told to stop.
     *
     * It used to be 20 seconds, and that was the wrong shape for this job. A
     * handheld is switched on when somebody gets round to it — it sits in a
     * drawer until the first member walks in — so a scan that gives up after
     * twenty seconds spends its life missing the moment. Stripe stops a scan
     * when a connect starts, and every other path through this class cancels
     * its own, so an open-ended scan ends when there is a reason to end it.
     */
    private static final int DISCOVERY_TIMEOUT_SECONDS = 0;

    /** How long the page gets to hand back a connection token. */
    private static final long TOKEN_TIMEOUT_MS = 20_000L;

    private final Activity activity;
    private final WebView webView;
    private final CardReaderStore store;
    private final Handler main = new Handler(Looper.getMainLooper());
    private final AtomicLong requestIds = new AtomicLong(1L);
    private final AtomicLong discoveryScans = new AtomicLong(0L);

    /** Token requests the SDK is waiting on, by the id the page was given. */
    private final Map<String, ConnectionTokenCallback> pendingTokens = new ConcurrentHashMap<>();

    /** Readers seen in the last discovery, by serial. */
    private final Map<String, Reader> discovered = new ConcurrentHashMap<>();

    private volatile Cancelable discoveryCancelable;
    /** The serial the running discovery will connect on sight, or "". */
    private volatile String discoveringFor = "";
    private volatile Cancelable collectCancelable;
    private volatile String locationId = "";
    private volatile String activePaymentReference = "";
    private volatile boolean updateInProgress = false;
    private volatile float updateProgress = 0f;
    private volatile boolean connecting = false;

    /**
     * The serial being paired right now, before the SDK has handed back a
     * reader — "" otherwise.
     *
     * The remembered serial cannot answer "is a pairing under way?", and on a
     * WisePad 3 that matters more than it sounds: a first pairing almost
     * always pulls a compulsory firmware update onto the reader, and the SDK
     * holds the connect callback back for the fifteen to twenty-five minutes
     * that takes. Without this the gym is shown "Not paired yet" through the
     * whole of it, which reads as a failure and gets the reader switched off
     * half way through.
     */
    private volatile String connectingSerial = "";

    /**
     * Which connect attempt a callback belongs to.
     *
     * A connect cannot be called off. Disconnecting only queues behind it on
     * the SDK's one worker thread, and a firmware update runs inline on that
     * same thread, so the connect finishes regardless — minutes later. Without
     * this counter the callback that eventually lands would pair a reader
     * somebody had already given up on.
     */
    private volatile int connectGeneration = 0;

    /** A pairing waiting for this gym's Stripe location to arrive, or "". */
    private volatile String pendingPairSerial = "";
    private volatile String pendingPairLabel = "";

    /**
     * The serial the gym's settings page says belongs to this terminal, and
     * whether the site has said so yet.
     *
     * The pairing this tablet remembers is its own note to itself, and it used
     * to be the only thing consulted before reconnecting. So a gym that took a
     * reader off a terminal on the website watched it connect anyway, every
     * time the app started, with nothing on either side to stop it. The site
     * is the authority on which reader belongs here; this is its answer, and
     * "" means this terminal is to hold none.
     *
     * Unknown until the page has been asked once, and unknown must not mean
     * yes: reconnecting before the answer arrives is exactly the tablet
     * deciding for itself that caused the problem.
     */
    private volatile String allowedSerial = "";
    private volatile boolean allowedSerialKnown = false;

    /** True while the page is being asked where this gym's readers live. */
    private final AtomicBoolean locationRequestInFlight = new AtomicBoolean(false);

    private volatile String lastError = "";
    private volatile boolean destroyed = false;

    StripeTerminalBridge(@NonNull Activity activity, @NonNull WebView webView) {
        this.activity = activity;
        this.webView = webView;
        this.store = new CardReaderStore(activity);
    }

    // ── Lifecycle ────────────────────────────────────────────────────────

    /**
     * Start the SDK, and reconnect the reader this tablet was last paired with.
     *
     * Safe to call more than once: the SDK is a singleton and says so itself.
     */
    void start() {
        if (destroyed) {
            return;
        }

        try {
            if (!Terminal.isInitialized()) {
                // The last argument is the offline listener, which is only for
                // store-and-forward payments. We have none: an offline hub
                // takes cash, because Stripe cannot authorise a card without
                // a network whatever the reader is.
                Terminal.init(
                        activity.getApplicationContext(),
                        LogLevel.ERROR,
                        new PageConnectionTokenProvider(),
                        new StatusListener(),
                        null
                );
            }
        } catch (Throwable t) {
            // A missing location permission is the usual reason, and the SDK
            // refuses to work without one. Record it so the page can say so
            // rather than showing a reader that will never take a card.
            lastError = readableError(t, "The card reader could not start on this tablet.");
            Log.w(TAG, "Terminal SDK did not initialise", t);

            return;
        }

        // Ask the page for this gym's reader location straight away, rather
        // than finding out it is missing at the moment somebody is standing
        // there waiting to pair. The page may not have booted yet, in which
        // case this goes nowhere and the pairing asks again for itself.
        // Asking for a location also asks which reader belongs to this
        // terminal, and the answer is what allows a reconnect. Starting one
        // here instead would be reconnecting before the site had been asked —
        // which is how a removed reader kept coming back.
        primeLocation();
    }

    /**
     * Ask the page for a connection token, purely to learn the location that
     * comes back with it.
     *
     * Stripe attaches a Bluetooth reader to a location at the moment it
     * connects and will not connect without one, and the location is only
     * known to the gym's own site. Java does no HTTP here, so the page is
     * asked — the same way the SDK asks — and the answer arrives at
     * deliverConnectionToken. The token itself is thrown away, which costs a
     * short-lived token and saves a pairing that would otherwise be impossible
     * to start.
     */
    private void primeLocation() {
        if (destroyed || !locationId.isEmpty()) {
            return;
        }

        // One question at a time. Asking is not free — the page answers it by
        // making Stripe issue a connection token — and this is reached from
        // the app starting, from the page, and from a pairing that finds no
        // location, which can easily land together.
        if (!locationRequestInFlight.compareAndSet(false, true)) {
            return;
        }

        String requestId = "loc-" + requestIds.getAndIncrement();

        main.post(() -> webView.evaluateJavascript(
                "window.__gymCardReader && window.__gymCardReader.fetchConnectionToken("
                        + JSONObject.quote(requestId) + ")",
                null
        ));

        // A page that never answers must not block every later attempt.
        main.postDelayed(() -> locationRequestInFlight.set(false), TOKEN_TIMEOUT_MS);
    }

    @Override
    public void destroy() {
        destroyed = true;
        // Any connect still running belongs to a page that has gone. Moving
        // the counter on means its callback cannot pair a reader behind the
        // back of whatever loads next.
        connectGeneration++;
        pendingPairSerial = "";
        pendingPairLabel = "";
        cancelDiscovery();
        cancelTerminalPayment();
        pendingTokens.clear();
    }

    // ── What the page can call ───────────────────────────────────────────

    @Override
    @JavascriptInterface
    public boolean isSupported() {
        return true;
    }

    @Override
    @JavascriptInterface
    @NonNull
    public String getTerminalReaderStatus() {
        JSONObject json = new JSONObject();

        try {
            Reader reader = connectedReader();

            json.put("supported", true);
            json.put("connected", reader != null);
            json.put("serial_number", reader != null ? nullToEmpty(reader.getSerialNumber()) : store.serialNumber());
            json.put("reader_label", reader != null && !nullToEmpty(reader.getLabel()).isEmpty()
                    ? nullToEmpty(reader.getLabel())
                    : store.label());
            json.put("device_type", reader != null ? deviceTypeOf(reader) : store.deviceType());
            json.put("battery_level", reader != null && reader.getBatteryLevel() != null
                    ? (double) reader.getBatteryLevel()
                    : JSONObject.NULL);
            json.put("update_in_progress", updateInProgress);
            json.put("update_progress", Math.round(updateProgress * 100f));
            // A pairing waiting on the gym's location is still a pairing under
            // way. Saying otherwise invites the page to start a fresh scan on
            // top of it, which cancels the one about to succeed.
            json.put("connecting", connecting || !pendingPairSerial.isEmpty());
            json.put("connecting_serial", connectingSerial.isEmpty() ? pendingPairSerial : connectingSerial);
            json.put("paired_serial_number", store.serialNumber());
            json.put("location_id", locationId);
            json.put("error", lastError);

            // What is stopping this tablet scanning at all. Bluetooth off, or
            // a permission never granted, is not something the Stripe SDK can
            // describe — it reports both as the same unhelpful sentence — and
            // it is the difference between a reader that is broken and one
            // nobody has switched anything on for.
            String blocker = CardReaderReadiness.evaluate(activity);
            json.put("blocker", blocker);
            json.put("blocker_message", CardReaderReadiness.message(blocker));

            // Readers seen but not connected, so a settings page can offer a
            // choice when there is more than one handheld in the room.
            JSONArray candidates = new JSONArray();
            for (Reader candidate : discovered.values()) {
                JSONObject entry = new JSONObject();
                entry.put("serial_number", nullToEmpty(candidate.getSerialNumber()));
                entry.put("device_type", deviceTypeOf(candidate));
                entry.put("battery_level", candidate.getBatteryLevel() != null
                        ? (double) candidate.getBatteryLevel()
                        : JSONObject.NULL);
                candidates.put(entry);
            }
            json.put("candidates", candidates);
        } catch (JSONException e) {
            return "{\"supported\":true,\"connected\":false}";
        }

        return json.toString();
    }

    @Override
    @JavascriptInterface
    @NonNull
    public String collectTerminalPayment(@Nullable String requestJson) {
        JSONObject request = parse(requestJson);
        String clientSecret = request.optString("client_secret", "").trim();
        String reference = request.optString("payment_intent_id", "").trim();

        if (clientSecret.isEmpty()) {
            return fail("This payment did not come with anything the reader can use.");
        }

        Reader reader = connectedReader();
        if (reader == null) {
            return fail(store.hasReader()
                    ? "The card reader is not connected to this till. Switch it on and wait for it to pair."
                    : "No card reader is paired with this till.");
        }

        if (!activePaymentReference.isEmpty()) {
            return fail("This till is already taking a payment on the reader.");
        }

        activePaymentReference = reference;

        main.post(() -> retrieveThenCollect(clientSecret, reference));

        return ok();
    }

    @Override
    @JavascriptInterface
    public void cancelTerminalPayment() {
        Cancelable cancelable = collectCancelable;
        collectCancelable = null;

        if (cancelable != null && !cancelable.isCompleted()) {
            cancelable.cancel(new Callback() {
                @Override
                public void onSuccess() {
                    // The page hears about it through the 'canceled' event the
                    // collect callback raises.
                }

                @Override
                public void onFailure(@NonNull TerminalException e) {
                    Log.w(TAG, "Could not cancel a reader collection", e);
                }
            });
        }

        activePaymentReference = "";
    }

    @Override
    @JavascriptInterface
    @NonNull
    public String startTerminalDiscovery() {
        String blocked = blockedReason();
        if (!blocked.isEmpty()) {
            return fail(blocked);
        }

        if (!Terminal.isInitialized()) {
            start();
        }

        if (!Terminal.isInitialized()) {
            return fail(lastError.isEmpty() ? "The card reader could not start on this tablet." : lastError);
        }

        main.post(() -> discover(null, ""));

        return ok();
    }

    /**
     * Why a Bluetooth scan cannot work on this tablet right now, or "".
     *
     * Checked before starting one, because the SDK's answer to a switched-off
     * radio and to a tablet that has no radio is the same sentence, and one of
     * those two readings sends a gym looking for a setting that does not
     * exist. It is also recorded as the last error, so a page that only asks
     * for status gets the same explanation.
     */
    @NonNull
    private String blockedReason() {
        String blocker = CardReaderReadiness.evaluate(activity);
        if (CardReaderReadiness.READY.equals(blocker)) {
            return "";
        }

        lastError = CardReaderReadiness.message(blocker);
        emitReaderEvent("blocked", lastError, "");
        offerToFix(blocker);

        return lastError;
    }

    /**
     * Try to put right what is blocking the scan, rather than only naming it.
     *
     * A kiosk tablet is bolted to a wall with nobody logged into it, so
     * "allow Bluetooth in Android Settings" is advice that often never gets
     * followed. Both of these put the fix in front of whoever is standing
     * there: the permission prompt is the app's own, and the Bluetooth one is
     * a single system consent that hands control straight back.
     *
     * Neither is forced. If the tablet refuses — some kiosk builds will, and a
     * pinned screen can block the consent — the message stands on its own and
     * the gym is no worse off than before.
     */
    private void offerToFix(@NonNull String blocker) {
        if (destroyed) {
            return;
        }

        if (CardReaderReadiness.NEEDS_PERMISSIONS.equals(blocker)) {
            main.post(() -> {
                try {
                    ActivityCompat.requestPermissions(
                            activity,
                            CardReaderSupport.runtimePermissions(),
                            REQUEST_CARD_READER_PERMISSIONS
                    );
                } catch (Throwable t) {
                    Log.w(TAG, "Could not ask for the card reader permissions", t);
                }
            });

            return;
        }

        if (CardReaderReadiness.BLUETOOTH_OFF.equals(blocker)) {
            main.post(() -> {
                try {
                    // Not BluetoothAdapter.enable(): deprecated, and a no-op
                    // for apps like this one from Android 13.
                    activity.startActivity(new Intent(BluetoothAdapter.ACTION_REQUEST_ENABLE));
                } catch (Throwable t) {
                    Log.w(TAG, "Could not offer to switch Bluetooth on", t);
                }
            });
        }
    }

    @Override
    @JavascriptInterface
    @NonNull
    public String connectTerminalReader(@Nullable String requestJson) {
        JSONObject request = parse(requestJson);
        String serial = request.optString("serial_number", "").trim();
        String label = request.optString("label", "").trim();

        if (serial.isEmpty()) {
            return fail("Pick which reader to pair with.");
        }

        // The gym's settings decide which reader belongs to this terminal, not
        // whatever is advertising itself in the room. Pairing anything else
        // used to work and then register itself on the gym's card readers,
        // which is how readers nobody had added turned up there.
        if (!allowedSerialKnown) {
            primeLocation();

            return fail("This terminal is still checking which card reader it has been given. Try again in a moment.");
        }

        if (allowedSerial.isEmpty()) {
            return fail("No card reader has been assigned to this terminal. Add it in Settings with the serial number printed on it, then assign it here.");
        }

        if (!serial.equalsIgnoreCase(allowedSerial)) {
            return fail("That is not the card reader assigned to this terminal. Check the serial number in Settings.");
        }

        String blocked = blockedReason();
        if (!blocked.isEmpty()) {
            return fail(blocked);
        }

        if (!Terminal.isInitialized()) {
            start();
        }

        if (!Terminal.isInitialized()) {
            return fail(lastError.isEmpty() ? "The card reader could not start on this tablet." : lastError);
        }

        if (!activePaymentReference.isEmpty()) {
            return fail("This till is taking a payment. Pair the reader once it has finished.");
        }

        // A pairing already under way is left alone. The SDK will not scan
        // while it is connecting or pushing firmware onto a reader — it
        // refuses with an error about the wrong operation being in progress —
        // and to whoever is watching, that looks like the reader disappearing
        // just as it was about to work.
        if (connecting || updateInProgress || serial.equalsIgnoreCase(pendingPairSerial)) {
            return ok();
        }

        Reader current = connectedReader();
        if (current != null) {
            if (serial.equalsIgnoreCase(nullToEmpty(current.getSerialNumber()).trim())) {
                return ok();
            }

            // The gym has put a different reader beside this terminal. The SDK
            // holds one reader at a time, so the old one has to be let go
            // before the new one can be found. It is forgotten too, or the
            // next start would go back to it.
            store.forget();
            main.post(() -> disconnectThenDiscover(serial, label));

            return ok();
        }

        // Already looking for this one — the app does that by itself on start.
        // Asking again would cancel the scan that is about to find it.
        if (discoveryCancelable != null && serial.equalsIgnoreCase(discoveringFor)) {
            return ok();
        }

        Reader known = discovered.get(serial);
        if (known != null) {
            main.post(() -> connect(known, label));

            return ok();
        }

        // Stripe is explicit that a reader object from an old discovery must
        // not be reused, so a serial we have not just seen means discovering
        // again and connecting whatever comes back under that serial.
        main.post(() -> discover(serial, label));

        return ok();
    }

    @Override
    @JavascriptInterface
    @NonNull
    public String forgetTerminalReader() {
        if (!activePaymentReference.isEmpty()) {
            return fail("This till is taking a payment. Let it finish before letting the reader go.");
        }

        // Invalidate anything in flight first. A connect cannot be called off
        // — a firmware update can hold it for twenty minutes — so moving the
        // counter on is the only way to stop its callback pairing the reader
        // straight back again after somebody asked for it to be let go.
        connectGeneration++;
        pendingPairSerial = "";
        pendingPairLabel = "";
        connecting = false;
        connectingSerial = "";
        updateInProgress = false;
        updateProgress = 0f;
        lastError = "";

        String serial = store.serialNumber();
        Reader current = connectedReader();
        if (current != null) {
            String live = nullToEmpty(current.getSerialNumber()).trim();
            if (!live.isEmpty()) {
                serial = live;
            }
        }

        final String released = serial;

        cancelDiscovery();
        discovered.clear();
        store.forget();

        try {
            Terminal.getInstance().disconnectReader(new Callback() {
                @Override
                public void onSuccess() {
                    emitReaderEvent("released", "", released);
                }

                @Override
                public void onFailure(@NonNull TerminalException e) {
                    // The pairing is forgotten either way, so the next page
                    // load starts clean. Say so rather than claiming the
                    // reader answered when it did not.
                    Log.w(TAG, "Could not disconnect the reader", e);
                    emitReaderEvent("released",
                            readableError(e, "The reader did not answer, but this tablet has let it go."),
                            released);
                }
            });
        } catch (Throwable t) {
            Log.w(TAG, "Reader disconnect could not start", t);
            emitReaderEvent("released", "", released);
        }

        return ok();
    }

    @Override
    @JavascriptInterface
    public void deliverPairedReader(@Nullable String serialNumber) {
        // Folded the way Settings stores a typed serial, so the comparison is
        // about the reader and not about how the SDK capitalised it.
        String allowed = nullToEmpty(serialNumber).replaceAll("\\s+", "").trim();

        allowedSerial = allowed;
        allowedSerialKnown = true;

        main.post(this::applyPairingPolicy);
    }

    @Override
    @JavascriptInterface
    public void deliverConnectionToken(@Nullable String requestId,
                                       @Nullable String secret,
                                       @Nullable String locationIdFromPage,
                                       @Nullable String error) {
        String id = nullToEmpty(requestId).trim();
        ConnectionTokenCallback callback = id.isEmpty() ? null : pendingTokens.remove(id);

        locationRequestInFlight.set(false);

        String location = nullToEmpty(locationIdFromPage).trim();
        if (!location.isEmpty()) {
            locationId = location;
            resumePendingPairing();
        }

        // Nothing is waiting on this answer — it was asked for to learn the
        // location, which has just been taken above.
        if (callback == null) {
            return;
        }

        String token = nullToEmpty(secret).trim();
        String failure = nullToEmpty(error).trim();

        if (!token.isEmpty()) {
            lastError = "";
            callback.onSuccess(token);

            // The page may have loaded after the app went looking for its
            // reader, in which case that first attempt failed for want of a
            // token and nothing would ever try again. Now that there is one,
            // reconnect. Without this, a tablet that boots faster than the
            // kiosk page loads comes up with no reader and stays that way.
            if (store.hasReader() && !connecting && !isConnected()) {
                main.post(this::reconnectRememberedReader);
            }

            return;
        }

        lastError = failure.isEmpty()
                ? "This till could not get a reader token from the gym's Stripe account."
                : failure;
        callback.onFailure(new ConnectionTokenException(lastError));
    }

    // ── Discovery and connection ─────────────────────────────────────────

    /**
     * Reconnect the remembered reader, but only if the site still says it
     * belongs to this terminal.
     *
     * Every automatic reconnection goes through here, so this is the one place
     * that has to hold the line.
     */
    private void reconnectRememberedReader() {
        String remembered = store.serialNumber();
        if (remembered.isEmpty() || connecting || isConnected()) {
            return;
        }

        if (!allowedSerialKnown) {
            // Not told yet, so there is nothing to do but wait. start() has
            // already asked, and the answer comes back through
            // applyPairingPolicy, which reconnects from there.
            //
            // Deliberately not asking again here: this runs off the back of a
            // token arriving, so asking would fetch another token, which would
            // arrive, which would run this again — a page built before the
            // site answered this question at all would spin forever.
            return;
        }

        if (!remembered.equalsIgnoreCase(allowedSerial)) {
            releaseReaderTakenAway(remembered);

            return;
        }

        discover(remembered, store.label());
    }

    /**
     * Let go of a reader the gym has taken off this terminal.
     *
     * Forgetting it is the part that matters: the remembered serial is what
     * drives every reconnect, so leaving it behind would bring the reader back
     * on the next start.
     */
    private void releaseReaderTakenAway(@NonNull String serial) {
        // Refuses mid-payment, and rightly so — dropping the reader with a
        // card in it strands the sale. The next answer says the same thing,
        // and it goes then.
        forgetTerminalReader();

        emitReaderEvent("removed",
                "This card reader has been taken off this terminal in the gym's settings.",
                serial);
    }

    /**
     * Act on what the site just said about this terminal's reader.
     *
     * Runs on the main thread, where every other connect and disconnect is
     * posted, so it cannot race one of them half way through.
     */
    private void applyPairingPolicy() {
        if (destroyed) {
            return;
        }

        // A pairing somebody asked for is the instruction itself, and the
        // reader is not on the site yet — it is not registered until this
        // connect finishes and the page reports it. Releasing it here would
        // undo the very thing being asked for.
        boolean pairingUnderWay = connecting
                || updateInProgress
                || !pendingPairSerial.isEmpty()
                || (!discoveringFor.isEmpty() && !discoveringFor.equalsIgnoreCase(store.serialNumber()));

        if (pairingUnderWay) {
            return;
        }

        Reader current = connectedReader();
        String live = current == null ? "" : nullToEmpty(current.getSerialNumber()).trim();
        String held = live.isEmpty() ? store.serialNumber() : live;

        if (held.isEmpty()) {
            return;
        }

        if (!held.equalsIgnoreCase(allowedSerial)) {
            releaseReaderTakenAway(held);

            return;
        }

        if (!isConnected()) {
            reconnectRememberedReader();
        }
    }

    /**
     * Carry on a pairing that was waiting for the gym's reader location.
     *
     * The reader found before the wait is not reused: Stripe is explicit that
     * a reader object from an earlier scan is stale, so this looks again and
     * connects whatever answers to that serial.
     */
    private void resumePendingPairing() {
        String serial = pendingPairSerial;
        String label = pendingPairLabel;

        if (destroyed || serial.isEmpty() || connecting || isConnected()) {
            return;
        }

        pendingPairSerial = "";
        pendingPairLabel = "";

        main.post(() -> discover(serial, label));
    }

    /**
     * Look for readers, and connect one if we are looking for a particular one.
     *
     * @param serialToConnect the serial to connect on sight, or null to just list
     */
    private void discover(@Nullable String serialToConnect, @NonNull String label) {
        if (destroyed) {
            return;
        }

        cancelDiscovery();
        discovered.clear();
        discoveringFor = serialToConnect == null ? "" : serialToConnect.trim();

        // A cancelled scan still reports back, after the scan that replaced it
        // has started. Its callbacks must not clear the new scan's state, so
        // each scan only answers for its own number.
        final long scan = discoveryScans.incrementAndGet();

        DiscoveryConfiguration config =
                new DiscoveryConfiguration.BluetoothDiscoveryConfiguration(DISCOVERY_TIMEOUT_SECONDS, false);

        try {
            discoveryCancelable = Terminal.getInstance().discoverReaders(
                    config,
                    new DiscoveryListener() {
                        @Override
                        public void onUpdateDiscoveredReaders(@NonNull List<Reader> readers) {
                            for (Reader reader : readers) {
                                String serial = nullToEmpty(reader.getSerialNumber()).trim();
                                if (!serial.isEmpty()) {
                                    discovered.put(serial, reader);
                                }
                            }

                            emitReaderEvent("discovered", "", "");

                            if (serialToConnect == null || serialToConnect.trim().isEmpty()) {
                                return;
                            }

                            Reader match = discovered.get(serialToConnect.trim());
                            if (match != null && !connecting && !isConnected()) {
                                main.post(() -> connect(match, label));
                            }
                        }
                    },
                    new Callback() {
                        @Override
                        public void onSuccess() {
                            if (scan != discoveryScans.get()) {
                                return;
                            }

                            discoveryCancelable = null;
                            discoveringFor = "";
                        }

                        @Override
                        public void onFailure(@NonNull TerminalException e) {
                            if (scan != discoveryScans.get()) {
                                return;
                            }

                            discoveryCancelable = null;
                            discoveringFor = "";
                            lastError = readableError(e, "Could not look for card readers.");
                            Log.w(TAG, "Reader discovery failed", e);
                            emitReaderEvent("discovery_failed", lastError, "");
                        }
                    }
            );
        } catch (Throwable t) {
            lastError = readableError(t, "Could not look for card readers.");
            Log.w(TAG, "Reader discovery could not start", t);
        }
    }

    private void connect(@NonNull Reader reader, @NonNull String label) {
        if (destroyed || connecting || isConnected()) {
            return;
        }

        String wanted = nullToEmpty(reader.getSerialNumber()).trim();

        // Already waiting on a location for this very reader.
        //
        // The scan below is open-ended, so it keeps reporting a reader that is
        // sitting in range — several times a second. Without this, every one
        // of those reports would come back through here, ask the site for
        // another connection token and queue another watchdog, which is a
        // quiet flood of authenticated requests for as long as the reader is
        // switched on.
        if (!wanted.isEmpty() && wanted.equals(pendingPairSerial)) {
            return;
        }

        if (locationId.isEmpty()) {
            // Stripe attaches a Bluetooth reader to a location at the moment
            // it connects, and will not do it without one. The location is
            // only known to the gym's site, and it reaches this app alongside
            // a connection token.
            //
            // This used to give up here, which could never come right: the
            // SDK only asks the page for a token once a connect has started,
            // and a connect could not start without the location that answer
            // carries. So the first pairing of a handheld stood no chance —
            // the reader was found over Bluetooth every time and the connect
            // was refused every time, with nothing said to anybody. Now the
            // reader is put aside, the page is asked, and the pairing carries
            // on the moment the location lands.
            pendingPairSerial = wanted;
            pendingPairLabel = label;
            // Stop looking while we wait. The reader is not going anywhere,
            // resuming starts a fresh scan anyway, and Stripe is explicit that
            // a reader found by an earlier scan must not be reused — so
            // holding this one open would burn Bluetooth for nothing.
            cancelDiscovery();
            primeLocation();
            emitReaderEvent("pairing", "Getting this gym's reader location.", wanted);

            // A pairing that is waiting counts as a pairing under way, so the
            // page stops asking while this sits here. If the answer never
            // comes — the site is unreachable, the gym has no address for
            // Stripe to make a location from — that would be the end of it.
            // Let it go after the same wait the SDK gives a token, so the next
            // attempt asks again and somebody is told why.
            main.postDelayed(() -> {
                if (destroyed || !wanted.equals(pendingPairSerial) || !locationId.isEmpty()) {
                    return;
                }

                pendingPairSerial = "";
                pendingPairLabel = "";
                lastError = "This gym has no card reader location yet. Check the gym's address in "
                        + "Settings > General, and that Stripe is connected.";
                emitReaderEvent("connect_failed", lastError, wanted);
            }, TOKEN_TIMEOUT_MS);

            return;
        }

        pendingPairSerial = "";
        pendingPairLabel = "";
        connecting = true;
        connectingSerial = wanted;
        final int generation = ++connectGeneration;
        cancelDiscovery();

        ConnectionConfiguration config = new ConnectionConfiguration.BluetoothConnectionConfiguration(
                locationId,
                true,
                new ReaderEventListener()
        );

        try {
            Terminal.getInstance().connectReader(reader, config, new ReaderCallback() {
                @Override
                public void onSuccess(@NonNull Reader connected) {
                    // Somebody paired a different reader, or gave up on this
                    // one, while the SDK was still flashing firmware. The
                    // connect could not be stopped, so the result is dropped
                    // rather than quietly pairing the reader they walked away
                    // from — and left for the attempt that replaced it.
                    if (generation != connectGeneration) {
                        clearStaleUpdateFlags();

                        return;
                    }

                    connecting = false;
                    connectingSerial = "";
                    updateInProgress = false;
                    updateProgress = 0f;
                    lastError = "";

                    String serial = nullToEmpty(connected.getSerialNumber()).trim();
                    store.remember(serial, label, deviceTypeOf(connected));

                    // Tell the page, so it can register the reader against this
                    // gym. Stripe only creates a reader object once it has been
                    // attached to a location, which has just happened — so this
                    // is the first moment its id exists at all.
                    emitReaderEvent("connected", "", serial);
                }

                @Override
                public void onFailure(@NonNull TerminalException e) {
                    if (generation != connectGeneration) {
                        clearStaleUpdateFlags();

                        return;
                    }

                    connecting = false;
                    connectingSerial = "";
                    // A compulsory update that dies part way — the reader
                    // carried out of range, its battery flat — does not always
                    // report itself finished. Clearing it here is the only
                    // reason the tablet recovers without being restarted.
                    updateInProgress = false;
                    updateProgress = 0f;
                    lastError = readableError(e, "The card reader would not pair with this till.");
                    Log.w(TAG, "Reader connection failed", e);
                    emitReaderEvent("connect_failed", lastError, nullToEmpty(reader.getSerialNumber()));
                }
            });
        } catch (Throwable t) {
            // Nothing is coming back to clear these, so they cannot be left on.
            connecting = false;
            connectingSerial = "";
            updateInProgress = false;
            updateProgress = 0f;
            lastError = readableError(t, "The card reader would not pair with this till.");
            Log.w(TAG, "Reader connection could not start", t);
            emitReaderEvent("connect_failed", lastError, nullToEmpty(reader.getSerialNumber()));
        }
    }

    /**
     * Put down the update flags left by a connect that has been superseded.
     *
     * The reader listener is one shared object with no notion of which attempt
     * it belongs to, so a dead connect's update can switch these on again
     * after a newer attempt cleared them. Only clear them when no newer
     * connect is running: while one is, they are its to own.
     */
    private void clearStaleUpdateFlags() {
        if (connecting) {
            return;
        }

        updateInProgress = false;
        updateProgress = 0f;
    }

    /** Let go of the connected reader, then look for the one asked for. */
    private void disconnectThenDiscover(@NonNull String serial, @NonNull String label) {
        if (destroyed) {
            return;
        }

        try {
            Terminal.getInstance().disconnectReader(new Callback() {
                @Override
                public void onSuccess() {
                    main.post(() -> discover(serial, label));
                }

                @Override
                public void onFailure(@NonNull TerminalException e) {
                    lastError = readableError(e, "The card reader already paired with this till would not disconnect.");
                    Log.w(TAG, "Could not disconnect the current reader", e);
                    emitReaderEvent("connect_failed", lastError, serial);
                }
            });
        } catch (Throwable t) {
            lastError = readableError(t, "The card reader already paired with this till would not disconnect.");
            Log.w(TAG, "Reader disconnect could not start", t);
        }
    }

    private void cancelDiscovery() {
        Cancelable cancelable = discoveryCancelable;
        discoveryCancelable = null;
        discoveringFor = "";

        // Stopping a scan on purpose is not a failed scan. Moving the number
        // on makes the cancelled scan's own callbacks fall silent.
        discoveryScans.incrementAndGet();

        if (cancelable != null && !cancelable.isCompleted()) {
            cancelable.cancel(new Callback() {
                @Override
                public void onSuccess() {
                }

                @Override
                public void onFailure(@NonNull TerminalException e) {
                }
            });
        }
    }

    // ── Collecting a card ────────────────────────────────────────────────

    private void retrieveThenCollect(@NonNull String clientSecret, @NonNull String reference) {
        try {
            Terminal.getInstance().retrievePaymentIntent(clientSecret, new PaymentIntentCallback() {
                @Override
                public void onSuccess(@NonNull PaymentIntent paymentIntent) {
                    collect(paymentIntent, reference);
                }

                @Override
                public void onFailure(@NonNull TerminalException e) {
                    finishPayment("failed", readableError(e, "This payment could not be sent to the reader."), reference);
                }
            });
        } catch (Throwable t) {
            finishPayment("failed", readableError(t, "This payment could not be sent to the reader."), reference);
        }
    }

    private void collect(@NonNull PaymentIntent paymentIntent, @NonNull String reference) {
        emitPaymentEvent("collecting", "Present card on the reader", reference);

        try {
            collectCancelable = Terminal.getInstance().collectPaymentMethod(paymentIntent, new PaymentIntentCallback() {
                @Override
                public void onSuccess(@NonNull PaymentIntent collected) {
                    collectCancelable = null;
                    confirm(collected, reference);
                }

                @Override
                public void onFailure(@NonNull TerminalException e) {
                    collectCancelable = null;

                    // A collection somebody cancelled is not a fault, and the
                    // page shows the two differently.
                    String phase = isCancellation(e) ? "canceled" : "failed";
                    finishPayment(phase, readableError(e, "The card was not read. Try again."), reference);
                }
            });
        } catch (Throwable t) {
            collectCancelable = null;
            finishPayment("failed", readableError(t, "The card was not read. Try again."), reference);
        }
    }

    private void confirm(@NonNull PaymentIntent paymentIntent, @NonNull String reference) {
        emitPaymentEvent("processing", "Processing payment…", reference);

        try {
            Terminal.getInstance().confirmPaymentIntent(paymentIntent, new PaymentIntentCallback() {
                @Override
                public void onSuccess(@NonNull PaymentIntent confirmed) {
                    // Deliberately not reported as success. The server reads
                    // the PaymentIntent itself and that is what records the
                    // sale — so a confirm whose answer this app never saw
                    // still ends up as a paid membership.
                    activePaymentReference = "";
                    emitPaymentEvent("confirmed", "", reference);
                }

                @Override
                public void onFailure(@NonNull TerminalException e) {
                    finishPayment("failed", readableError(e, "The card was declined. Try another card."), reference);
                }
            });
        } catch (Throwable t) {
            finishPayment("failed", readableError(t, "The card was declined. Try another card."), reference);
        }
    }

    private void finishPayment(@NonNull String phase, @NonNull String message, @NonNull String reference) {
        activePaymentReference = "";
        collectCancelable = null;
        emitPaymentEvent(phase, message, reference);
    }

    // ── SDK listeners ────────────────────────────────────────────────────

    /** Asks the page for a connection token, because only the page is signed in. */
    private final class PageConnectionTokenProvider implements ConnectionTokenProvider {
        @Override
        public void fetchConnectionToken(@NonNull ConnectionTokenCallback callback) {
            String requestId = "ct-" + requestIds.getAndIncrement();
            pendingTokens.put(requestId, callback);

            main.post(() -> webView.evaluateJavascript(
                    "window.__gymCardReader && window.__gymCardReader.fetchConnectionToken("
                            + JSONObject.quote(requestId) + ")",
                    null
            ));

            // A page that never answers must not leave the SDK waiting for
            // ever — it would never ask again, and the reader would look
            // permanently broken with nothing said about why.
            main.postDelayed(() -> {
                ConnectionTokenCallback stale = pendingTokens.remove(requestId);
                if (stale != null) {
                    lastError = "This till could not reach the gym's site for a reader token.";
                    stale.onFailure(new ConnectionTokenException(lastError));
                }
            }, TOKEN_TIMEOUT_MS);
        }
    }

    private final class StatusListener implements TerminalListener {
        @Override
        public void onConnectionStatusChange(@NonNull ConnectionStatus status) {
            if (status == ConnectionStatus.NOT_CONNECTED) {
                emitReaderEvent("disconnected", "", store.serialNumber());
            }
        }
    }

    /** Reader prompts, and the updates a reader refuses to work without. */
    private final class ReaderEventListener implements MobileReaderListener {
        @Override
        public void onRequestReaderInput(@NonNull ReaderInputOptions options) {
            emitDisplayEvent(readerInputText(options));
        }

        @Override
        public void onRequestReaderDisplayMessage(@NonNull ReaderDisplayMessage message) {
            emitDisplayEvent(readerDisplayText(message));
        }

        @Override
        public void onStartInstallingUpdate(@NonNull ReaderSoftwareUpdate update, @Nullable Cancelable cancelable) {
            updateInProgress = true;
            updateProgress = 0f;
            // The first pairing of a WisePad 3 nearly always lands here, and
            // it is not quick: a quarter of an hour is normal and half an hour
            // happens. Say so, or the reader gets switched off part way
            // through for looking dead.
            emitReaderEvent("updating", "The card reader is updating itself. This can take "
                    + "20 minutes. Keep it switched on and nearby.", connectingSerial);
            emitDisplayEvent("The card reader is updating itself. Keep it switched on and nearby.");
        }

        @Override
        public void onReportReaderSoftwareUpdateProgress(float progress) {
            updateProgress = progress;
            emitDisplayEvent(String.format(
                    Locale.UK,
                    "Updating the card reader — %d%% done. Keep it switched on and nearby.",
                    Math.round(progress * 100f)
            ));
        }

        @Override
        public void onFinishInstallingUpdate(@Nullable ReaderSoftwareUpdate update, @Nullable TerminalException e) {
            updateInProgress = false;
            updateProgress = 0f;

            if (e != null) {
                lastError = readableError(e, "The card reader could not finish updating itself.");
                emitReaderEvent("update_failed", lastError, store.serialNumber());
            }
        }
    }

    // ── Events out to the page ───────────────────────────────────────────

    private void emitDisplayEvent(@NonNull String message) {
        if (message.trim().isEmpty()) {
            return;
        }

        JSONObject detail = new JSONObject();
        try {
            detail.put("type", "display");
            detail.put("message", message);
            detail.put("payment_intent_id", activePaymentReference);
        } catch (JSONException e) {
            return;
        }

        dispatch(detail);
    }

    private void emitPaymentEvent(@NonNull String phase, @NonNull String message, @NonNull String reference) {
        JSONObject detail = new JSONObject();
        try {
            detail.put("type", "payment");
            detail.put("phase", phase);
            detail.put("message", message);
            detail.put("payment_intent_id", reference);
        } catch (JSONException e) {
            return;
        }

        dispatch(detail);
    }

    private void emitReaderEvent(@NonNull String phase, @NonNull String message, @NonNull String serial) {
        Reader reader = connectedReader();

        JSONObject detail = new JSONObject();
        try {
            detail.put("type", "reader");
            detail.put("phase", phase);
            detail.put("message", message);
            detail.put("serial_number", !serial.trim().isEmpty()
                    ? serial.trim()
                    : (reader != null ? nullToEmpty(reader.getSerialNumber()) : ""));
            detail.put("device_type", reader != null ? deviceTypeOf(reader) : store.deviceType());
            detail.put("stripe_reader_id", reader != null ? nullToEmpty(reader.getId()) : "");
            detail.put("location_id", locationId);
            detail.put("label", store.label());
        } catch (JSONException e) {
            return;
        }

        dispatch(detail);
    }

    private void dispatch(@NonNull JSONObject detail) {
        if (destroyed) {
            return;
        }

        String script = "window.dispatchEvent(new CustomEvent('ordello-native-terminal',{detail:"
                + detail + "}))";

        main.post(() -> {
            try {
                webView.evaluateJavascript(script, null);
            } catch (Throwable t) {
                Log.w(TAG, "Could not tell the page about the card reader", t);
            }
        });
    }

    // ── Odds and ends ────────────────────────────────────────────────────

    @Nullable
    private Reader connectedReader() {
        try {
            return Terminal.isInitialized() ? Terminal.getInstance().getConnectedReader() : null;
        } catch (Throwable t) {
            return null;
        }
    }

    private boolean isConnected() {
        return connectedReader() != null;
    }

    /**
     * The reader's model, spelt the way Stripe's API spells it.
     *
     * The enum's own name is not that: the SDK says WISEPAD_3 where the API
     * says bbpos_wisepad3, and the server stores and compares the API's
     * spelling. getDeviceName() is the API's. The enum name is only a fallback
     * for a model that reports no device name, and the server translates the
     * ones it knows.
     */
    @NonNull
    private static String deviceTypeOf(@NonNull Reader reader) {
        try {
            if (reader.getDeviceType() == null) {
                return "";
            }

            String apiName = nullToEmpty(reader.getDeviceType().getDeviceName()).trim();

            return !apiName.isEmpty()
                    ? apiName.toLowerCase(Locale.ROOT)
                    : reader.getDeviceType().name().toLowerCase(Locale.ROOT);
        } catch (Throwable t) {
            return "";
        }
    }

    /**
     * The reader's own words, turned into something a member can act on.
     *
     * The SDK's enum names are shouted constants; nobody standing at a kiosk
     * should be shown SWIPE_INSERT_OR_TAP.
     */
    @NonNull
    private static String readerInputText(@NonNull ReaderInputOptions options) {
        String raw = String.valueOf(options).toLowerCase(Locale.ROOT);
        boolean tap = raw.contains("tap") || raw.contains("contactless");
        boolean insert = raw.contains("insert");
        boolean swipe = raw.contains("swipe");

        if (tap && insert) {
            return "Tap or insert your card";
        }
        if (tap) {
            return "Tap your card";
        }
        if (insert) {
            return "Insert your card";
        }
        if (swipe) {
            return "Swipe your card";
        }

        return "Present your card on the reader";
    }

    @NonNull
    private static String readerDisplayText(@NonNull ReaderDisplayMessage message) {
        String name = String.valueOf(message).toUpperCase(Locale.ROOT);

        if (name.contains("REMOVE_CARD")) {
            return "Take your card out";
        }
        if (name.contains("RETRY_CARD")) {
            return "That did not read. Try the card again";
        }
        if (name.contains("INSERT_OR_SWIPE")) {
            return "Insert or swipe your card";
        }
        if (name.contains("INSERT_CARD")) {
            return "Insert your card";
        }
        if (name.contains("MULTIPLE_CONTACTLESS")) {
            return "Present one card only";
        }
        if (name.contains("TRY_ANOTHER_READ_METHOD")) {
            return "Try inserting the card instead";
        }
        if (name.contains("TRY_ANOTHER_CARD")) {
            return "Try another card";
        }
        if (name.contains("CARD_REMOVED")) {
            return "Card removed";
        }
        if (name.contains("CHECK_MOBILE_DEVICE")) {
            return "Check your phone or watch";
        }

        return "";
    }

    private static boolean isCancellation(@NonNull TerminalException e) {
        return String.valueOf(e.getErrorCode()).toUpperCase(Locale.ROOT).contains("CANCELED");
    }

    @NonNull
    private static String readableError(@NonNull Throwable t, @NonNull String fallback) {
        if (t instanceof TerminalException) {
            String message = nullToEmpty(((TerminalException) t).getErrorMessage()).trim();
            if (!message.isEmpty()) {
                return message;
            }
        }

        String message = nullToEmpty(t.getMessage()).trim();

        return message.isEmpty() ? fallback : message;
    }

    @NonNull
    private static JSONObject parse(@Nullable String json) {
        if (TextUtils.isEmpty(json)) {
            return new JSONObject();
        }

        try {
            return new JSONObject(json);
        } catch (JSONException e) {
            return new JSONObject();
        }
    }

    @NonNull
    private static String ok() {
        return "{\"ok\":true,\"message\":\"\"}";
    }

    @NonNull
    private static String fail(@NonNull String message) {
        JSONObject json = new JSONObject();
        try {
            json.put("ok", false);
            json.put("message", message);
        } catch (JSONException e) {
            return "{\"ok\":false,\"message\":\"\"}";
        }

        return json.toString();
    }

    @NonNull
    private static String nullToEmpty(@Nullable String value) {
        return value == null ? "" : value;
    }
}
