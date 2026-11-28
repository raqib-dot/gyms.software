package com.gymsoftware.kioskwebview;

import org.junit.Test;

import java.util.Arrays;

import static org.junit.Assert.assertArrayEquals;
import static org.junit.Assert.assertEquals;

/**
 * The two things that decide whether paper comes out readable: which picture
 * format the printer is sent, and how the picture is packed into dots.
 */
public class ReceiptPrintFormatTest {

    private static String protocolFor(String settingsPage) {
        return PrinterProtocolResolver.identityForBody(settingsPage).protocol;
    }

    @Test
    public void aStarPrinterIsRecognisedFromItsSettingsPage() {
        String[] starPages = {
                "<title>TSP100IV Web Configuration</title>",
                "<html><body>Star Micronics TSP143</body></html>",
                "mC-Print3 network settings",
                "<title>MCP31 Setup</title>",
        };

        for (String page : starPages) {
            assertEquals(page, PrinterProtocolResolver.PROTOCOL_STAR, protocolFor(page));
        }
    }

    @Test
    public void anyOtherPrinterIsTreatedAsEscPos() {
        // The last two say "star" and are not Stars. Sending one of those a
        // Star picture would print it as pages of characters.
        String[] otherPages = {
                "<title>EPSON TM-T88VI</title>",
                "<html><body>Network Printer Configuration</body></html>",
                "",
                "<title>Starlight Cafe printer</title>",
                "Rated 5 star by our customers",
        };

        for (String page : otherPages) {
            assertEquals(page, PrinterProtocolResolver.PROTOCOL_ESCPOS, protocolFor(page));
        }
        assertEquals(PrinterProtocolResolver.PROTOCOL_ESCPOS, protocolFor(null));
    }

    @Test
    public void darkPixelsBecomeBlackDotsWithTheLeftmostInTheHighestBit() {
        int black = 0xFF000000;
        int white = 0xFFFFFFFF;
        int clear = 0x00000000;

        // Ten dots wide, so the second byte of each row is only part used.
        int[] pixels = new int[20];
        Arrays.fill(pixels, white);
        pixels[0] = black;
        pixels[7] = black;
        pixels[9] = black;
        pixels[10] = clear;
        pixels[11] = 0xFF303030;

        assertArrayEquals(
                new byte[]{(byte) 0b10000001, (byte) 0b01000000, (byte) 0b01000000, 0},
                ReceiptRasterizer.packRasterRows(pixels, 10, 2)
        );
    }

    @Test
    public void aReceiptFooterPrintsOneLinePerLineTheGymTyped() {
        assertEquals(
                Arrays.asList("Thanks for training with us", "No refunds on supplements"),
                EscPosTextRenderer.footerLines(" Thanks for training with us \r\n\r\nNo refunds on supplements\n", "Thank you!")
        );
        assertEquals(Arrays.asList("Thank you!"), EscPosTextRenderer.footerLines("  ", "Thank you!"));
    }
}
