package com.gymsoftware.kioskwebview;

import android.content.Context;
import android.util.Log;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

/**
 * Prints what is in the tablet's queue, one job at a time.
 *
 * Each job is turned into printer bytes — a picture of the receipt page when
 * that can be made, plain text when it cannot — and sent to the printer. A job
 * that does not go through is tried again later, a little further apart each
 * time, and stays in the queue across restarts until it prints or is given up
 * on. Nothing here needs the gym's site: the printer on the gym's own network
 * is all it talks to.
 *
 * One job at a time on purpose. A receipt printer takes one connection, and
 * drawing a receipt costs memory a cheap tablet does not have twice over.
 */
final class PrintQueueWorker {

    /** Hears how each try went, on the print thread. */
    interface Listener {
        void onPrinted(@NonNull PrintQueueItem item, @NonNull PrinterTarget target);

        /**
         * @param printerName the printer it was meant for, or "" when there is none
         * @param attempt     which try this was, counting from 1
         * @param gaveUp      true when the job will not be tried again
         */
        void onFailed(@NonNull PrintQueueItem item, @NonNull String printerName, @NonNull String error,
                      int attempt, boolean gaveUp);
    }

    /** Makes the picture. Null when it cannot, and the text version is printed instead. */
    interface Rasterizer {
        @Nullable
        byte[] capture(@NonNull String html, int widthPx, @NonNull String protocol);
    }

    private static final String TAG = "GymPrintWorker";
    private static final long IDLE_WAIT_MS = 30_000L;

    /** Held while a job is picked and tried. See printNextDue. */
    private static final Object PRINTING = new Object();

    private final PrintQueue queue;
    private final PrinterStore printers;
    private final ReceiptBrandingCache branding;
    private final PrinterProtocolResolver protocols;
    private final Rasterizer rasterizer;
    private final Listener listener;

    private final PrinterTransport network = new NetworkPrinterTransport();
    private final PrinterTransport bluetooth;

    private final Object wake = new Object();
    private boolean woken = false;
    private volatile boolean running = false;
    @Nullable
    private Thread thread;

    PrintQueueWorker(@NonNull Context context, @NonNull PrintQueue queue, @NonNull PrinterStore printers,
                     @NonNull ReceiptBrandingCache branding, @NonNull Rasterizer rasterizer,
                     @NonNull Listener listener) {
        this.queue = queue;
        this.printers = printers;
        this.branding = branding;
        this.protocols = new PrinterProtocolResolver(context);
        this.bluetooth = new BluetoothPrinterTransport(context);
        this.rasterizer = rasterizer;
        this.listener = listener;
    }

    synchronized void start() {
        if (running) {
            return;
        }

        running = true;
        thread = new Thread(this::loop, "gym-print-queue");
        thread.setDaemon(true);
        thread.start();
    }

    synchronized void stop() {
        running = false;
        if (thread != null) {
            thread.interrupt();
            thread = null;
        }
    }

    /** A job has just been added, so do not wait out the rest of the pause. */
    void signal() {
        synchronized (wake) {
            woken = true;
            wake.notifyAll();
        }
    }

    @NonNull
    PrinterTransport transportFor(@NonNull PrinterTarget target) {
        return target.isBluetooth() ? bluetooth : network;
    }

    private void loop() {
        while (running) {
            long pause = IDLE_WAIT_MS;
            try {
                if (printNextDue()) {
                    continue;
                }

                // Nothing due. Sleep until the next retry, or until signalled.
                long untilNext = queue.msUntilNextDue();
                if (untilNext >= 0) {
                    pause = Math.max(50L, Math.min(untilNext, IDLE_WAIT_MS));
                }
            } catch (Throwable t) {
                // An error that escapes a thread closes the whole app, and a
                // till must not close because its print queue could not be read.
                Log.w(TAG, "The print queue could not be read", t);
            }

            synchronized (wake) {
                try {
                    if (!woken) {
                        wake.wait(pause);
                    }
                } catch (InterruptedException e) {
                    return;
                }
                woken = false;
            }
        }
    }

    /**
     * Take the next due job and try it. False when nothing was due.
     *
     * The job is picked and tried under one lock shared by the whole app.
     * Android can end up with two copies of the activity open at once, each
     * with a worker of its own reading the same queue, and without this both
     * would pick the same receipt and print it twice.
     */
    private boolean printNextDue() {
        synchronized (PRINTING) {
            PrintQueueItem item = queue.nextDue();
            if (item == null) {
                return false;
            }

            try {
                attempt(item);
            } catch (Throwable t) {
                // Counted as a failed try. Left alone, the same job would come
                // straight back round and fail the same way without a pause.
                Log.w(TAG, "A print job could not be worked", t);
                fail(item, "", "print_error: " + t.getMessage());
            }

            return true;
        }
    }

    private void attempt(@NonNull PrintQueueItem item) {
        PrinterTarget target = targetFor(item);
        if (target == null) {
            fail(item, "", "no_printer_configured");

            return;
        }

        // Which picture format this printer takes. Sent the wrong one, a
        // printer prints the picture as pages of characters.
        String protocol = target.isBluetooth()
                ? PrinterProtocolResolver.PROTOCOL_ESCPOS
                : protocols.protocolFor(target.host);

        byte[] bytes = render(item, protocol);
        if (bytes == null || bytes.length == 0) {
            fail(item, target.name, PrinterProtocolResolver.PROTOCOL_STAR.equals(protocol)
                    ? "star_needs_picture"
                    : "render_failed");

            return;
        }

        try {
            transportFor(target).send(target, bytes);
        } catch (Exception e) {
            fail(item, target.name, "printer_unreachable: " + e.getMessage());

            return;
        }

        Log.i(TAG, "Printed job " + item.id + " on " + target.name);
        queue.recordPrinted(item.dedupKey);
        queue.remove(item);
        queue.clearLastError();
        listener.onPrinted(item, target);
    }

    /** The printer the job names, or else the one this till is set to. */
    @Nullable
    private PrinterTarget targetFor(@NonNull PrintQueueItem item) {
        if (item.printerAddress != null) {
            PrinterTarget named = PrinterTarget.parse(item.printerName, item.printerAddress);
            if (named != null) {
                return named;
            }
        }

        return printers.receiptPrinter();
    }

    @Nullable
    private byte[] render(@NonNull PrintQueueItem item, @NonNull String protocol) {
        if (item.html != null) {
            byte[] picture = rasterizer.capture(item.html, item.widthPx(), protocol);
            if (picture != null && picture.length > 0) {
                return picture;
            }
            Log.w(TAG, "No picture for job " + item.id + ", printing it as text");
        }

        // The text version is written in ESC/POS commands, which a Star prints
        // as characters. No paper is better than a roll of nonsense, so the
        // job fails and is tried again as a picture.
        if (PrinterProtocolResolver.PROTOCOL_STAR.equals(protocol) || item.payload == null) {
            return null;
        }

        if (PrintQueueItem.TYPE_TEST.equals(item.jobType)) {
            return EscPosTextRenderer.plainLines(item.payload.optJSONArray("lines"));
        }

        return EscPosTextRenderer.receipt(item.payload, branding.load(), item.paper);
    }

    private void fail(@NonNull PrintQueueItem item, @NonNull String printerName, @NonNull String error) {
        int attempt = item.attempts + 1;
        Log.w(TAG, "Job " + item.id + " try " + attempt + " failed: " + error);

        boolean gaveUp = queue.markAttempt(item, error) == null;
        listener.onFailed(item, printerName, error, attempt, gaveUp);
    }
}
