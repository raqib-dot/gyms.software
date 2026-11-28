package com.gymsoftware.kioskwebview;

import org.junit.Test;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.net.ServerSocket;
import java.net.Socket;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;
import java.util.concurrent.TimeUnit;

import static org.junit.Assert.assertArrayEquals;
import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;
import static org.junit.Assert.fail;

/**
 * A network printer is a socket that takes whatever it is sent. This stands
 * one up on this machine and checks a job arrives whole.
 */
public class NetworkPrinterTransportTest {

    private final NetworkPrinterTransport transport = new NetworkPrinterTransport();

    @Test
    public void aJobArrivesAtThePrinterByteForByte() throws Exception {
        byte[] job = EscPosTextRenderer.drawerPulse(0, 25, 250);
        ExecutorService printer = Executors.newSingleThreadExecutor();

        try (ServerSocket listening = new ServerSocket(0)) {
            Future<byte[]> received = printer.submit(() -> {
                try (Socket connection = listening.accept(); InputStream in = connection.getInputStream()) {
                    ByteArrayOutputStream out = new ByteArrayOutputStream();
                    byte[] buffer = new byte[256];
                    int read;
                    while ((read = in.read(buffer)) != -1) {
                        out.write(buffer, 0, read);
                    }

                    return out.toByteArray();
                }
            });

            PrinterTarget target = PrinterTarget.network("Counter printer", "127.0.0.1", listening.getLocalPort());

            assertTrue(transport.probe(target, 1_000));
            // The probe took the first connection, so the job needs its own.
            received.get(5, TimeUnit.SECONDS);
            received = printer.submit(() -> {
                try (Socket connection = listening.accept(); InputStream in = connection.getInputStream()) {
                    ByteArrayOutputStream out = new ByteArrayOutputStream();
                    int next;
                    while ((next = in.read()) != -1) {
                        out.write(next);
                    }

                    return out.toByteArray();
                }
            });

            transport.send(target, job);

            assertArrayEquals(new byte[]{0x1B, 0x40, 0x1B, 0x70, 0, 25, (byte) 250}, received.get(5, TimeUnit.SECONDS));
        } finally {
            printer.shutdownNow();
        }
    }

    @Test
    public void aPrinterThatIsNotThereFailsWithAReasonInsteadOfHanging() throws Exception {
        int unusedPort;
        try (ServerSocket taken = new ServerSocket(0)) {
            unusedPort = taken.getLocalPort();
        }

        PrinterTarget target = PrinterTarget.network("Counter printer", "127.0.0.1", unusedPort);

        assertFalse(transport.probe(target, 1_000));
        try {
            transport.send(target, new byte[]{0x1B, 0x40});
            fail("Nothing is listening, so the send cannot have worked.");
        } catch (IOException expected) {
            // The print queue keeps the job and tries again.
        }
    }
}
