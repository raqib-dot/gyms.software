package com.gymsoftware.kioskwebview;

import androidx.annotation.NonNull;

import java.io.IOException;

/**
 * Gets a finished print job to a printer.
 *
 * The bytes are already in the printer's own language (ESC/POS or StarPRNT).
 * A transport only opens the connection, writes them and closes it. Both
 * methods block, so they are never called on the main thread.
 */
interface PrinterTransport {

    /** Send one whole job. Throws with a reason when the printer did not take it. */
    void send(@NonNull PrinterTarget target, @NonNull byte[] bytes) throws IOException;

    /** Whether the printer can be reached right now. Never throws, never prints. */
    boolean probe(@NonNull PrinterTarget target, int timeoutMs);
}
