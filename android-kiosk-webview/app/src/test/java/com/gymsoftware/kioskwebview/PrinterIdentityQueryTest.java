package com.gymsoftware.kioskwebview;

import org.junit.Test;

import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.InetAddress;
import java.net.ServerSocket;
import java.net.Socket;
import java.nio.charset.StandardCharsets;

import static org.junit.Assert.assertArrayEquals;
import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertNull;

/**
 * A printer with no name on its settings page is asked its make and model
 * on the print port, with the ESC/POS identity query. These check the reply
 * is read as the printer sends it, and that a printer that says nothing is
 * left nameless rather than given a guess.
 */
public class PrinterIdentityQueryTest {

    @Test
    public void theReplyIsReadWithoutItsHeaderAndTerminator() {
        assertEquals("TM-T88III", PrinterProtocolResolver.identityReply("_TM-T88III\0".getBytes(StandardCharsets.US_ASCII)));
        assertEquals("EPSON", PrinterProtocolResolver.identityReply("_EPSON\0junk".getBytes(StandardCharsets.US_ASCII)));
        assertEquals("", PrinterProtocolResolver.identityReply(new byte[] {0x1b, 0x40, 0x00}));
        assertEquals("", PrinterProtocolResolver.identityReply(new byte[0]));
    }

    @Test
    public void aShoutedMakerIsWrittenLikeAName() {
        assertEquals("Epson", PrinterProtocolResolver.nameCase("EPSON"));
        assertEquals("Star Micronics", PrinterProtocolResolver.nameCase("Star Micronics"));
        assertEquals("", PrinterProtocolResolver.nameCase(""));
    }

    @Test
    public void thePrinterIsAskedItsMakerAndModelOnThePrintPort() throws Exception {
        try (ServerSocket printer = new ServerSocket(0, 1, InetAddress.getByName("127.0.0.1"))) {
            Thread serving = new Thread(() -> answerIdentityQueries(printer));
            serving.setDaemon(true);
            serving.start();

            assertArrayEquals(
                    new String[] {"Epson", "TM-T88III"},
                    PrinterProtocolResolver.askPrinter("127.0.0.1", printer.getLocalPort())
            );
        }
    }

    @Test
    public void aPrinterThatSaysNothingIsNotNamed() throws Exception {
        try (ServerSocket silent = new ServerSocket(0, 1, InetAddress.getByName("127.0.0.1"))) {
            Thread serving = new Thread(() -> {
                try (Socket client = silent.accept()) {
                    client.getInputStream().read(new byte[16]);
                    Thread.sleep(3_000);
                } catch (Exception e) {
                    // The test is over.
                }
            });
            serving.setDaemon(true);
            serving.start();

            assertNull(PrinterProtocolResolver.askPrinter("127.0.0.1", silent.getLocalPort()));
        }
    }

    /** Answers GS I 66 with the maker and GS I 67 with the model, as an ESC/POS printer does. */
    private static void answerIdentityQueries(ServerSocket server) {
        try (Socket client = server.accept()) {
            InputStream in = client.getInputStream();
            OutputStream out = client.getOutputStream();
            byte[] query = new byte[3];
            for (int i = 0; i < 2; i++) {
                int read = 0;
                while (read < 3) {
                    int n = in.read(query, read, 3 - read);
                    if (n < 0) {
                        return;
                    }
                    read += n;
                }
                String reply = query[2] == 66 ? "_EPSON\0" : "_TM-T88III\0";
                out.write(reply.getBytes(StandardCharsets.US_ASCII));
                out.flush();
            }
        } catch (IOException e) {
            // Done.
        }
    }
}
