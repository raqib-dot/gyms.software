package com.gymsoftware.kioskwebview;

import org.junit.Test;

import java.net.InetAddress;
import java.net.ServerSocket;
import java.util.Arrays;
import java.util.Collections;
import java.util.HashSet;
import java.util.List;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertNull;
import static org.junit.Assert.assertTrue;

/**
 * A printer on the network is whatever answers on a print port. This stands
 * a few up on this machine's own addresses and checks they are found, that
 * the ones already set up are left alone, and that nothing is sent to any.
 */
public class PrinterScannerTest {

    private final PrinterScanner scanner = new PrinterScanner();

    @Test
    public void everyPrinterOnTheNetworkIsFoundInAddressOrder() throws Exception {
        try (ServerSocket ten = listenOn("127.0.0.10", 0);
             ServerSocket nine = listenOn("127.0.0.9", ten.getLocalPort())) {
            List<PrinterScanner.Found> found = scanner.scan(
                    Collections.singletonList("127.0.0"),
                    Collections.<String>emptySet(),
                    new int[] {ten.getLocalPort()},
                    400
            );

            assertEquals(2, found.size());
            assertEquals("127.0.0.9", found.get(0).host);
            assertEquals("127.0.0.10", found.get(1).host);
            assertEquals(ten.getLocalPort(), found.get(0).port);
        }
    }

    @Test
    public void aPrinterAlreadySetUpIsLeftAlone() throws Exception {
        try (ServerSocket known = listenOn("127.0.0.20", 0);
             ServerSocket fresh = listenOn("127.0.0.21", known.getLocalPort())) {
            // Nobody may connect to the known one, so it gets a queue of one
            // and that one is still waiting when the scan is over.
            List<PrinterScanner.Found> found = scanner.scan(
                    Collections.singletonList("127.0.0"),
                    new HashSet<>(Collections.singletonList("127.0.0.20")),
                    new int[] {known.getLocalPort()},
                    400
            );

            assertEquals(1, found.size());
            assertEquals("127.0.0.21", found.get(0).host);

            known.setSoTimeout(200);
            try {
                known.accept().close();
                throw new AssertionError("The printer already set up was connected to.");
            } catch (java.net.SocketTimeoutException expected) {
                // Left alone.
            }
        }
    }

    @Test
    public void aPrinterOpenOnBothPortsIsListedOnceOnTheFirst() throws Exception {
        try (ServerSocket usual = listenOn("127.0.0.30", 0);
             ServerSocket other = listenOn("127.0.0.30", 0)) {
            List<PrinterScanner.Found> found = scanner.scan(
                    Collections.singletonList("127.0.0"),
                    Collections.<String>emptySet(),
                    new int[] {usual.getLocalPort(), other.getLocalPort()},
                    400
            );

            assertEquals(1, found.size());
            assertEquals(usual.getLocalPort(), found.get(0).port);
        }
    }

    @Test
    public void theUsualPortIsLeftOffTheAddress() {
        assertEquals("192.168.1.50", new PrinterScanner.Found("192.168.1.50", 9100).address());
        assertEquals("192.168.1.50:9101", new PrinterScanner.Found("192.168.1.50", 9101).address());
    }

    @Test
    public void onlyTheGymsOwnNetworksAreSearched() throws Exception {
        List<String> subnets = PrinterScanner.subnetsOf(Arrays.asList(
                InetAddress.getByName("fe80::1"),
                InetAddress.getByName("100.72.14.3"),
                InetAddress.getByName("192.168.1.23"),
                InetAddress.getByName("192.168.1.24"),
                InetAddress.getByName("10.0.5.7"),
                InetAddress.getByName("172.16.9.2")
        ));

        // A phone network's address is not local, the same network counts
        // once, and a third network is one too many to search.
        assertEquals(Arrays.asList("192.168.1", "10.0.5"), subnets);
        assertTrue(PrinterScanner.subnetsOf(Collections.singletonList(InetAddress.getByName("8.8.8.8"))).isEmpty());
    }

    @Test
    public void theHostIsReadOutOfAnAddressHoweverItWasTyped() {
        assertEquals("192.168.1.50", PrinterScanner.hostOf("192.168.1.50"));
        assertEquals("192.168.1.50", PrinterScanner.hostOf("tcp://192.168.1.50:9100"));
        assertEquals("192.168.1.50", PrinterScanner.hostOf(" 192.168.1.50:9101 "));
        assertNull(PrinterScanner.hostOf("AA:BB:CC:DD:EE:FF"));
        assertNull(PrinterScanner.hostOf(""));
    }

    private static ServerSocket listenOn(String address, int port) throws Exception {
        return new ServerSocket(port, 50, InetAddress.getByName(address));
    }
}
