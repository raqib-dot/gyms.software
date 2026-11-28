package com.gymsoftware.kioskwebview;

import org.junit.Test;

import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.InetAddress;
import java.net.ServerSocket;
import java.net.Socket;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.Collections;
import java.util.List;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertNull;
import static org.junit.Assert.assertTrue;

/**
 * The settings page of the Ethernet module in most cheap receipt printers is
 * HTTP/0.9: the page comes back bare, with no status line. These check it is
 * read either way, that only that module's form is filled in, and that the
 * factory networks searched are the ones the tablet is not already on.
 */
public class PrinterNetworkConfigTest {

    private static final String FORM = "<HTML><FORM action=\"/ip_config.htm\" method=\"get\">"
            + "<INPUT type=radio value=1 name=dhcp_mode><INPUT type=radio CHECKED value=0 name=dhcp_mode>"
            + "<INPUT class=num value=192 name=IP_1></FORM></HTML>";

    @Test
    public void aBarePageAndOneWithHeadersReadTheSame() {
        String bare = "<HTML>hello</HTML>";
        String withHeaders = "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n\r\n" + bare;

        assertEquals(bare, PrinterNetworkConfig.bodyOf(bare.getBytes(StandardCharsets.ISO_8859_1)));
        assertEquals(bare, PrinterNetworkConfig.bodyOf(withHeaders.getBytes(StandardCharsets.ISO_8859_1)));
    }

    @Test
    public void onlyTheKnownSettingsFormIsFilledIn() {
        assertTrue(PrinterNetworkConfig.isConfigurable(FORM));
        assertFalse(PrinterNetworkConfig.isConfigurable("<HTML><TITLE>Epson</TITLE></HTML>"));
        assertFalse(PrinterNetworkConfig.isConfigurable(null));
    }

    @Test
    public void thePrinterIsSwitchedToDhcpAndRestartedThroughItsOwnPage() throws Exception {
        List<String> requests = Collections.synchronizedList(new ArrayList<>());
        try (ServerSocket printer = new ServerSocket(0, 8, InetAddress.getByName("127.0.0.1"))) {
            Thread serving = new Thread(() -> serveBarePages(printer, requests));
            serving.setDaemon(true);
            serving.start();

            // The module listens on port 80; here it is wherever the test got.
            String form = PrinterNetworkConfig.get("127.0.0.1", printer.getLocalPort(), PrinterNetworkConfig.CONFIG_PATH, null);
            assertTrue(PrinterNetworkConfig.isConfigurable(form));
            assertTrue(PrinterNetworkConfig.switchToDhcp("127.0.0.1", printer.getLocalPort(), null));
        }

        assertEquals(4, requests.size());
        assertTrue(requests.get(1).startsWith("GET /ip_config.htm HTTP/1.0"));
        assertTrue(requests.get(2).startsWith("GET /ip_config.htm?dhcp_mode=1&DHCP_time=30&__use_dhcp=0&save=+Save+ HTTP/1.0"));
        assertTrue(requests.get(3).startsWith("GET /reset_prt.htm?reboot=Restart HTTP/1.0"));
    }

    @Test
    public void aPrinterThatDoesNotAnswerIsNotConfigured() throws Exception {
        int closedPort;
        try (ServerSocket taken = new ServerSocket(0, 1, InetAddress.getByName("127.0.0.1"))) {
            closedPort = taken.getLocalPort();
        }

        assertNull(PrinterNetworkConfig.get("127.0.0.1", closedPort, PrinterNetworkConfig.CONFIG_PATH, null));
        assertFalse(PrinterNetworkConfig.switchToDhcp("127.0.0.1", closedPort, null));
    }

    @Test
    public void theFactoryNetworksSearchedAreTheOnesTheTabletIsNotOn() {
        assertEquals(
                java.util.Arrays.asList("192.168.123", "192.168.192"),
                PrinterScanner.factorySubnetsToSearch(java.util.Arrays.asList("192.168.0", "10.0.0"))
        );
        assertEquals(3, PrinterScanner.factorySubnetsToSearch(Collections.singletonList("192.168.1")).size());
    }

    /** Answers every request with the settings form, bare, the way the module does. */
    private static void serveBarePages(ServerSocket server, List<String> requests) {
        while (!server.isClosed()) {
            try (Socket client = server.accept()) {
                InputStream in = client.getInputStream();
                byte[] buffer = new byte[2048];
                int read = in.read(buffer);
                requests.add(read <= 0 ? "" : new String(buffer, 0, read, StandardCharsets.ISO_8859_1));
                OutputStream out = client.getOutputStream();
                out.write(FORM.getBytes(StandardCharsets.ISO_8859_1));
                out.flush();
            } catch (IOException e) {
                return;
            }
        }
    }
}
