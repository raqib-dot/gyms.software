package com.gymsoftware.kioskwebview;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

/**
 * What the page can ask of a Bluetooth card reader paired with this tablet.
 *
 * Only three of the five kiosk flavors carry the Stripe Terminal SDK, because
 * only three of them take money. So the implementation lives in a flavor
 * source set and this interface is the seam: nothing in src/main needs the SDK
 * on its classpath, or needs to know whether there is one.
 *
 * Every method returns a JSON string rather than an object, because that is
 * all a WebView JavaScript bridge can carry.
 */
public interface CardReaderBridge {

    /**
     * Whether this build can drive a reader at all. False for the flavors
     * built without the SDK, and what lets the page tell "no reader on this
     * kind of tablet" apart from "no reader connected".
     */
    boolean isSupported();

    /**
     * The reader's state right now, as JSON: supported, connected, serial
     * number, battery level, label, device type, whether an update is
     * installing, and any readers seen but not connected.
     */
    @NonNull
    String getTerminalReaderStatus();

    /**
     * Collect a payment the server already created.
     *
     * Answers immediately with {"ok":false,"message":"…"} when there is no
     * reader to collect on. When it answers ok the collection has started, and
     * everything after that arrives as 'ordello-native-terminal' events.
     *
     * @param requestJson {"client_secret", "payment_intent_id", "amount_minor", "currency"}
     */
    @NonNull
    String collectTerminalPayment(@Nullable String requestJson);

    /** Stop a collection that is still waiting for a card. */
    void cancelTerminalPayment();

    /** Look for readers in range, so somebody can choose one. */
    @NonNull
    String startTerminalDiscovery();

    /**
     * Connect the reader with this serial and remember it for next time.
     *
     * @param requestJson {"serial_number", "label"}
     */
    @NonNull
    String connectTerminalReader(@Nullable String requestJson);

    /**
     * The connection token the page just fetched on the SDK's behalf.
     *
     * The SDK needs a token from Stripe before it can touch a reader, and
     * getting one means an authenticated call to this gym's own site. The page
     * is already signed in — a till holds a staff session, a kiosk holds its
     * token and secret — and Java holds neither. So when the SDK asks for a
     * token, the bridge asks the page, and the page hands it back here.
     *
     * @param requestId the id the bridge asked under, echoed back
     * @param secret    the ConnectionToken secret, or "" on failure
     * @param locationId the gym's Terminal location, needed to connect a reader
     * @param error     why it failed, or "" when it did not
     */
    void deliverConnectionToken(@Nullable String requestId,
                                @Nullable String secret,
                                @Nullable String locationId,
                                @Nullable String error);

    /**
     * Which reader the gym's settings say belongs to this terminal.
     *
     * This tablet remembers its pairing in its own storage and reconnects to
     * that serial on sight, which is the whole point — nobody wants to re-pair
     * a handheld every morning. But it meant taking a reader off a terminal on
     * the website changed nothing here: the tablet went on connecting to a
     * reader the gym had already removed, and no amount of removing it stopped
     * that. This is how the tablet is told, and "" means hold nothing.
     *
     * Called by the page whenever it has just asked the site for a connection
     * token, which it does before every connect.
     *
     * @param serialNumber the allowed serial, or "" when this terminal has none
     */
    void deliverPairedReader(@Nullable String serialNumber);

    /**
     * Let go of the reader this tablet is holding, and forget it.
     *
     * A Bluetooth reader answers to one tablet at a time — while this one has
     * it, it stops advertising, so no other terminal can even see it to try.
     * A gym that moves a handheld from the till to the sign-in kiosk has no
     * way through that except telling the tablet holding it to let go.
     *
     * The reader's row on the gym's own settings is left alone. This is about
     * which tablet is holding the thing, not whether the gym owns it.
     */
    @NonNull
    String forgetTerminalReader();

    /** Let go of listeners and timers. Called when the activity goes away. */
    void destroy();
}
