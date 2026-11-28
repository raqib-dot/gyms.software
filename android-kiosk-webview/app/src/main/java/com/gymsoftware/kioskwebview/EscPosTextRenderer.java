package com.gymsoftware.kioskwebview;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONArray;
import org.json.JSONObject;

import java.nio.charset.StandardCharsets;
import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Date;
import java.util.List;
import java.util.Locale;

/**
 * A receipt as plain text, for when the picture of it could not be made.
 *
 * The till normally prints a picture of the receipt page, logo and all. That
 * can fail — the tablet is short of memory, or the page takes too long — and a
 * customer still needs something to take away. This prints the same lines from
 * the same sale as text, which a printer can always do.
 *
 * Lines are 32 characters on an 80mm roll and 24 on a 58mm one.
 */
final class EscPosTextRenderer {

    private static final String ESC = "\u001B";
    private static final String GS = "\u001D";
    private static final String ON = "\u0001";
    private static final String OFF = "\u0000";
    private static final String BIG = "\u0011";
    private static final String LF = "\n";

    private EscPosTextRenderer() {
    }

    static int lineWidthForPaper(int paper) {
        return paper == 58 ? 24 : 32;
    }

    /**
     * A sale's receipt.
     *
     * @param payload  what receiptComposer.js built: order_ref, items, the totals
     * @param branding the gym's receipt header and footer, when the till has sent them
     */
    @NonNull
    static byte[] receipt(@NonNull JSONObject payload, @Nullable JSONObject branding, int paper) {
        int width = lineWidthForPaper(paper);
        List<String> lines = new ArrayList<>();

        lines.add(ESC + "@");

        boolean showTax = payload.optBoolean("show_tax", true);
        if (branding != null && branding.optBoolean("print_company_details", false)) {
            addCentered(lines, bold(text(branding, "company_name")), text(branding, "company_name"));
            addCentered(lines, text(branding, "company_address"), text(branding, "company_address"));
            addCentered(lines, "Tel: " + text(branding, "company_telephone"), text(branding, "company_telephone"));
            addCentered(lines, "VAT: " + text(branding, "vat_number"), text(branding, "vat_number"));
        }

        lines.add(repeat("=", width));

        String reference = text(payload, "order_ref");
        if (reference.isEmpty() && payload.optLong("sale_id", 0L) > 0) {
            reference = String.valueOf(payload.optLong("sale_id"));
        }
        while (reference.startsWith("#")) {
            reference = reference.substring(1);
        }
        lines.add(bold("Receipt #" + reference));
        lines.add(new SimpleDateFormat("dd MMM yyyy HH:mm", Locale.US).format(new Date()));
        lines.add(repeat("-", width));

        JSONArray items = payload.optJSONArray("items");
        for (int i = 0; items != null && i < items.length(); i++) {
            JSONObject item = items.optJSONObject(i);
            if (item == null) {
                continue;
            }

            int quantity = item.optInt("quantity", 0);
            String lineTotal = money(item.optDouble("line_total", 0.0));
            String left = (quantity > 0 ? quantity + " x " : "") + text(item, "product_name");
            int room = Math.max(1, width - lineTotal.length() - 1);
            lines.add(twoColumn(left.length() > room ? left.substring(0, room) : left, lineTotal, width));
        }

        lines.add(repeat("-", width));

        double subtotal = payload.optDouble("subtotal", 0.0);
        double taxTotal = payload.optDouble("tax_total", 0.0);
        if (!showTax) {
            subtotal += taxTotal;
        }
        lines.add(twoColumn(showTax ? "Subtotal" : "Subtotal (incl tax)", money(subtotal), width));

        double discountTotal = payload.optDouble("discount_total", 0.0);
        if (discountTotal > 0) {
            lines.add(twoColumn("Discounts", "-" + money(discountTotal), width));
        }
        if (showTax) {
            lines.add(twoColumn("Tax", money(taxTotal), width));
        }

        // Double-size characters are twice as wide, so the line holds half as many.
        lines.add(big(twoColumn("TOTAL", money(payload.optDouble("total", 0.0)), Math.max(8, width / 2))));
        lines.add(repeat("=", width));

        String footer = branding == null ? "" : text(branding, "footer_text");
        for (String line : footerLines(footer, "Thank you!")) {
            lines.add(centered(line));
        }

        return finish(lines);
    }

    /** A few centred lines and a cut. The test page. */
    @NonNull
    static byte[] plainLines(@Nullable JSONArray text) {
        List<String> lines = new ArrayList<>();
        lines.add(ESC + "@");

        for (int i = 0; text != null && i < text.length(); i++) {
            String line = text.optString(i, "").trim();
            if (!line.isEmpty()) {
                lines.add(centered(i == 0 ? bold(line) : line));
            }
        }

        return finish(lines);
    }

    /**
     * The pulse that opens a cash drawer wired to the printer.
     *
     * @param pin   which of the printer's two drawer pins, 0 or 1
     * @param onMs  how long the pulse lasts, in 2ms units as the printer counts them
     * @param offMs how long before another pulse is allowed, in the same units
     */
    @NonNull
    static byte[] drawerPulse(int pin, int onMs, int offMs) {
        return new byte[]{0x1B, 0x40, 0x1B, 0x70, (byte) pin, (byte) onMs, (byte) offMs};
    }

    /**
     * The gym's receipt footer, one entry per line it typed, with blank lines
     * dropped. The same rule receiptComposer.js uses for the picture, so the
     * text receipt ends the way the picture would have.
     */
    @NonNull
    static List<String> footerLines(@Nullable String footerText, @NonNull String fallback) {
        List<String> lines = new ArrayList<>();
        String raw = footerText == null ? "" : footerText.trim();

        for (String line : raw.split("\\r\\n|\\r|\\n")) {
            String trimmed = line.trim();
            if (!trimmed.isEmpty()) {
                lines.add(trimmed);
            }
        }
        if (lines.isEmpty()) {
            lines.add(fallback);
        }

        return lines;
    }

    @NonNull
    private static byte[] finish(@NonNull List<String> lines) {
        // Enough blank paper to clear the cutter, then cut.
        lines.add(LF + LF);
        lines.add(GS + "V" + ON);

        StringBuilder out = new StringBuilder();
        for (int i = 0; i < lines.size(); i++) {
            if (i > 0) {
                out.append(LF);
            }
            out.append(lines.get(i));
        }

        return out.toString().getBytes(StandardCharsets.UTF_8);
    }

    private static void addCentered(@NonNull List<String> lines, @NonNull String line, @NonNull String value) {
        if (!value.isEmpty()) {
            lines.add(centered(line));
        }
    }

    @NonNull
    private static String text(@NonNull JSONObject json, @NonNull String key) {
        return json.isNull(key) ? "" : json.optString(key, "").trim();
    }

    @NonNull
    private static String money(double value) {
        return String.format(Locale.US, "%,.2f", value);
    }

    @NonNull
    private static String twoColumn(@NonNull String left, @NonNull String right, int width) {
        return left + repeat(" ", Math.max(1, width - left.length() - right.length())) + right;
    }

    @NonNull
    private static String repeat(@NonNull String character, int count) {
        StringBuilder out = new StringBuilder();
        for (int i = 0; i < count; i++) {
            out.append(character);
        }

        return out.toString();
    }

    @NonNull
    private static String bold(@NonNull String text) {
        return ESC + "E" + ON + text + ESC + "E" + OFF;
    }

    @NonNull
    private static String big(@NonNull String text) {
        return GS + "!" + BIG + ESC + "E" + ON + text + ESC + "E" + OFF + GS + "!" + OFF;
    }

    @NonNull
    private static String centered(@NonNull String text) {
        return ESC + "a" + ON + text + ESC + "a" + OFF;
    }
}
