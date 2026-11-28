package com.gymsoftware.kioskwebview;

import org.junit.Test;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertNotNull;
import static org.junit.Assert.assertNull;
import static org.junit.Assert.assertTrue;

/**
 * A printer's address is typed in by somebody at a gym, so it turns up with
 * and without a port, and as a Bluetooth address.
 */
public class PrinterTargetTest {

    @Test
    public void aBareAddressGetsTheUsualPrintPort() {
        PrinterTarget target = PrinterTarget.parse("Counter printer", " 192.168.1.50 ");

        assertNotNull(target);
        assertFalse(target.isBluetooth());
        assertEquals("192.168.1.50", target.host);
        assertEquals(9100, target.port);
        assertEquals("192.168.1.50:9100", target.address());
        assertEquals("Counter printer", target.name);
    }

    @Test
    public void aPortThatWasTypedIsKept() {
        PrinterTarget withScheme = PrinterTarget.parse("Counter printer", "tcp://printer.local:9101");
        PrinterTarget without = PrinterTarget.parse("Counter printer", "printer.local:9101");

        assertNotNull(withScheme);
        assertNotNull(without);
        assertEquals("printer.local", withScheme.host);
        assertEquals(9101, withScheme.port);
        assertEquals(9101, without.port);
    }

    @Test
    public void aBluetoothAddressIsABluetoothPrinter() {
        PrinterTarget target = PrinterTarget.parse("", "aa:bb:cc:dd:ee:ff");

        assertNotNull(target);
        assertTrue(target.isBluetooth());
        assertEquals("AA:BB:CC:DD:EE:FF", target.mac);
        assertEquals("Printer", target.name);
    }

    @Test
    public void nothingThatIsNotAPrinterAddressIsGuessedAt() {
        assertNull(PrinterTarget.parse("Counter printer", ""));
        assertNull(PrinterTarget.parse("Counter printer", null));
        assertNull(PrinterTarget.parse("Counter printer", "http://192.168.1.50/"));
        assertNull(PrinterTarget.parse("Counter printer", "192.168.1.50:99999"));
    }
}
