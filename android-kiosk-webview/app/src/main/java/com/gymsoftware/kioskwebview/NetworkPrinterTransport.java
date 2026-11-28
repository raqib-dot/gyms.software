package com.gymsoftware.kioskwebview;

import androidx.annotation.NonNull;

import java.io.IOException;
import java.io.OutputStream;
import java.net.InetSocketAddress;
import java.net.Socket;

/**
 * A printer on the gym's network, written to over a plain socket on its raw
 * print port.
 */
final class NetworkPrinterTransport implements PrinterTransport {

    private static final int CONNECT_TIMEOUT_MS = 4_000;
    private static final int SOCKET_TIMEOUT_MS = 8_000;

    @Override
    public void send(@NonNull PrinterTarget target, @NonNull byte[] bytes) throws IOException {
        if (target.host == null) {
            throw new IOException("Not a network printer");
        }

        try (Socket socket = new Socket()) {
            socket.setSoTimeout(SOCKET_TIMEOUT_MS);
            socket.connect(new InetSocketAddress(target.host, target.port), CONNECT_TIMEOUT_MS);

            try (OutputStream out = socket.getOutputStream()) {
                out.write(bytes);
                out.flush();
            }
        }
    }

    @Override
    public boolean probe(@NonNull PrinterTarget target, int timeoutMs) {
        if (target.host == null) {
            return false;
        }

        try (Socket socket = new Socket()) {
            socket.connect(new InetSocketAddress(target.host, target.port), timeoutMs);

            return true;
        } catch (IOException | RuntimeException e) {
            return false;
        }
    }
}
