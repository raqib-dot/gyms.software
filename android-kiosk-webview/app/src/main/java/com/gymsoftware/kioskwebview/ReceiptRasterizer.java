package com.gymsoftware.kioskwebview;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.graphics.Bitmap;
import android.graphics.Canvas;
import android.graphics.Color;
import android.os.Handler;
import android.os.Looper;
import android.util.Log;
import android.view.View;
import android.view.ViewGroup;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import java.io.ByteArrayOutputStream;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;

/**
 * Turns a receipt page into the picture a thermal printer prints.
 *
 * The till page builds the receipt as a small web page: the gym's logo, its
 * header, the lines, the totals. This loads that page into a second WebView
 * nobody sees, draws it into a bitmap, and packs the bitmap into the one bit
 * per dot a receipt printer takes. So the paper looks like the receipt on
 * screen, logo included, rather than like a column of typewriter text.
 *
 * The page arrives complete, with its styles and its logo inside it, so this
 * works with no network — and the hidden WebView is not allowed to fetch
 * anything, so a product name can never make it call out.
 *
 * MainActivity calls WebView.enableSlowWholeDocumentDraw() before it makes any
 * WebView. Without that, Android only draws the part of a page that is on
 * screen, and a long receipt would print with its bottom half blank.
 */
final class ReceiptRasterizer {

    private static final String TAG = "GymReceiptPicture";

    private static final long RENDER_TIMEOUT_MS = 10_000L;
    /** Time for the logo to decode and the layout to settle before the page is measured. */
    private static final long SETTLE_DELAY_MS = 1_200L;
    /** The picture is made a strip at a time, so a long receipt never needs one huge bitmap. */
    private static final int CHUNK_HEIGHT_PX = 192;
    private static final int MIN_HEIGHT_PX = 480;
    private static final int MAX_HEIGHT_PX = 12_000;
    private static final int BOTTOM_PADDING_PX = 24;
    private static final int CUT_FEED_LINES = 3;
    /** Anything darker than this prints as a black dot. */
    private static final int MONOCHROME_THRESHOLD = 190;

    private static final String HEIGHT_SCRIPT = "(function(){try{"
            + "var b=document.body||{},h=document.documentElement||{};"
            + "var m=Math.max(b.scrollHeight||0,b.offsetHeight||0,b.clientHeight||0,"
            + "h.scrollHeight||0,h.offsetHeight||0,h.clientHeight||0);"
            + "var n=document.body?document.body.querySelectorAll('*'):[];"
            + "for(var i=0;i<n.length;i++){var e=n[i];if(!e)continue;"
            + "var r=e.getBoundingClientRect?e.getBoundingClientRect():null;"
            + "var t=(r?r.top:0)+(window.scrollY||window.pageYOffset||0);"
            + "var x=Math.max(e.scrollHeight||0,e.offsetHeight||0,r?r.height:0);"
            + "m=Math.max(m,t+x);}"
            + "return m>0?m:null;}catch(_e){return null;}})();";

    private interface Result {
        void done(@Nullable byte[] bytes);
    }

    private final Activity activity;
    private final Handler main = new Handler(Looper.getMainLooper());

    @Nullable
    private FrameLayout host;
    private volatile boolean destroyed = false;

    ReceiptRasterizer(@NonNull Activity activity) {
        this.activity = activity;
    }

    /**
     * The receipt page as printer bytes, cut command included.
     *
     * Blocks until the picture is made, so it is called from the print thread
     * and never from the main one. Null when the picture could not be made,
     * and the caller prints the text version instead.
     *
     * @param protocol which picture format the printer takes; see PrinterProtocolResolver
     */
    @Nullable
    byte[] capture(@NonNull String html, int widthPx, @NonNull String protocol) {
        if (destroyed || Looper.myLooper() == Looper.getMainLooper()) {
            return null;
        }

        final byte[][] out = new byte[1][];
        final CountDownLatch finished = new CountDownLatch(1);

        main.post(() -> {
            try {
                render(html, widthPx, protocol, bytes -> {
                    out[0] = bytes;
                    finished.countDown();
                });
            } catch (Throwable t) {
                Log.w(TAG, "Could not start drawing a receipt", t);
                finished.countDown();
            }
        });

        try {
            // The render gives up by itself at RENDER_TIMEOUT_MS. The extra is
            // for a main thread that was busy when this was posted.
            if (!finished.await(RENDER_TIMEOUT_MS + 5_000L, TimeUnit.MILLISECONDS)) {
                return null;
            }
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();

            return null;
        }

        return out[0];
    }

    void destroy() {
        destroyed = true;
    }

    @SuppressLint("SetJavaScriptEnabled")
    private void render(@NonNull String html, int widthPx, @NonNull String protocol, @NonNull Result result) {
        if (destroyed || activity.isFinishing()) {
            result.done(null);

            return;
        }

        final WebView view = new WebView(activity);
        host().addView(view, new FrameLayout.LayoutParams(widthPx, MIN_HEIGHT_PX));

        WebSettings settings = view.getSettings();
        // Only for the script below that measures the page. The receipt page
        // has no script of its own.
        settings.setJavaScriptEnabled(true);
        settings.setCacheMode(WebSettings.LOAD_NO_CACHE);
        settings.setLoadWithOverviewMode(true);
        settings.setUseWideViewPort(true);
        settings.setBlockNetworkLoads(true);
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(false);

        final boolean[] completed = {false};
        final Runnable[] timeout = new Runnable[1];
        final Result finish = bytes -> {
            if (completed[0]) {
                return;
            }
            completed[0] = true;

            main.removeCallbacks(timeout[0]);
            try {
                view.stopLoading();
                ViewGroup parent = (ViewGroup) view.getParent();
                if (parent != null) {
                    parent.removeView(view);
                }
                view.destroy();
            } catch (Throwable t) {
                Log.w(TAG, "Could not clear up after drawing a receipt", t);
            }

            result.done(bytes);
        };

        timeout[0] = () -> {
            Log.w(TAG, "Drawing a receipt took too long");
            finish.done(null);
        };
        main.postDelayed(timeout[0], RENDER_TIMEOUT_MS);

        view.setWebViewClient(new WebViewClient() {
            @Override
            public void onPageFinished(WebView loaded, String url) {
                if (completed[0]) {
                    return;
                }

                main.postDelayed(() -> {
                    if (completed[0]) {
                        return;
                    }

                    loaded.evaluateJavascript(HEIGHT_SCRIPT, rawHeight -> {
                        if (completed[0]) {
                            return;
                        }

                        byte[] bytes = null;
                        try {
                            bytes = draw(loaded, cssHeight(rawHeight), widthPx, protocol);
                        } catch (Throwable t) {
                            // Out of memory lands here too, and the text
                            // receipt needs almost none.
                            Log.w(TAG, "Could not draw a receipt", t);
                        }

                        finish.done(bytes);
                    });
                }, SETTLE_DELAY_MS);
            }

            @Override
            public void onReceivedError(WebView failed, WebResourceRequest request, WebResourceError error) {
                if (request != null && request.isForMainFrame()) {
                    finish.done(null);
                }
            }
        });

        view.loadDataWithBaseURL("about:blank", html, "text/html", "utf-8", null);
    }

    /**
     * Somewhere to put the hidden WebView. A WebView that is not attached to
     * a window does not lay its page out, so it sits in a one-pixel corner of
     * the activity that nobody can see or touch.
     */
    @NonNull
    private FrameLayout host() {
        if (host == null) {
            FrameLayout created = new FrameLayout(activity);
            created.setAlpha(0.01f);
            created.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS);
            activity.addContentView(created, new FrameLayout.LayoutParams(1, 1));
            host = created;
        }

        return host;
    }

    private static int cssHeight(@Nullable String raw) {
        if (raw == null) {
            return 0;
        }

        String cleaned = raw.trim().replace("\"", "");
        try {
            return (int) Math.ceil(Double.parseDouble(cleaned));
        } catch (NumberFormatException e) {
            return 0;
        }
    }

    @NonNull
    @SuppressWarnings("deprecation")
    private static byte[] draw(@NonNull WebView view, int cssHeight, int widthPx, @NonNull String protocol) {
        boolean star = PrinterProtocolResolver.PROTOCOL_STAR.equals(protocol);

        float scale = view.getScale() > 0f ? view.getScale() : 1f;
        int measured = Math.max((int) (view.getContentHeight() * scale), Math.max(view.getMeasuredHeight(), view.getHeight()));
        int wanted = Math.max(measured, (int) Math.ceil(Math.max(0, cssHeight) * (double) scale));
        int height = Math.min(MAX_HEIGHT_PX, Math.max(MIN_HEIGHT_PX, wanted) + BOTTOM_PADDING_PX);

        view.measure(
                View.MeasureSpec.makeMeasureSpec(widthPx, View.MeasureSpec.EXACTLY),
                View.MeasureSpec.makeMeasureSpec(0, View.MeasureSpec.UNSPECIFIED)
        );
        view.layout(0, 0, widthPx, height);

        int widthBytes = (widthPx + 7) / 8;
        ByteArrayOutputStream out = new ByteArrayOutputStream();

        // Reset. The same two bytes in both formats.
        out.write(0x1B);
        out.write(0x40);

        if (star) {
            // A Star takes one picture per job and prints a second one as
            // garbage. So this is one header giving the full height, with the
            // strips written after it one at a time.
            write(out, 0x1B, 0x1D, 0x53, 0x01, widthBytes & 0xFF, (widthBytes >> 8) & 0xFF,
                    height & 0xFF, (height >> 8) & 0xFF, 0x00);
        } else {
            // Left-aligned, so the picture starts at the paper's edge.
            write(out, 0x1B, 0x61, 0x00);
        }

        for (int top = 0; top < height; top += CHUNK_HEIGHT_PX) {
            int chunk = Math.min(CHUNK_HEIGHT_PX, height - top);

            Bitmap bitmap = Bitmap.createBitmap(widthPx, chunk, Bitmap.Config.ARGB_8888);
            byte[] rows;
            try {
                Canvas canvas = new Canvas(bitmap);
                canvas.drawColor(Color.WHITE);
                canvas.translate(0f, -top);
                view.draw(canvas);

                int[] pixels = new int[widthPx * chunk];
                bitmap.getPixels(pixels, 0, widthPx, 0, 0, widthPx, chunk);
                rows = packRasterRows(pixels, widthPx, chunk);
            } finally {
                bitmap.recycle();
            }

            if (!star) {
                // Each strip is its own picture on an ESC/POS printer.
                write(out, 0x1D, 0x76, 0x30, 0x00, widthBytes & 0xFF, (widthBytes >> 8) & 0xFF,
                        chunk & 0xFF, (chunk >> 8) & 0xFF);
            }
            out.write(rows, 0, rows.length);
        }

        if (star) {
            // Feed to the cutter and cut.
            write(out, 0x1B, 0x64, 0x02);
        } else {
            // Feed first, or the cutter takes the last lines with it.
            write(out, '\n', '\n', 0x1B, 0x64, CUT_FEED_LINES, 0x1D, 0x56, 0x42, 0x00);
        }

        return out.toByteArray();
    }

    /**
     * Pack pixels into printer dots: one bit each, eight to a byte, the
     * leftmost dot in the highest bit, 1 for black.
     *
     * A see-through pixel is paper, not ink.
     */
    @NonNull
    static byte[] packRasterRows(@NonNull int[] pixels, int width, int height) {
        int widthBytes = (width + 7) / 8;
        byte[] rows = new byte[widthBytes * height];

        int index = 0;
        for (int y = 0; y < height; y++) {
            for (int xByte = 0; xByte < widthBytes; xByte++) {
                int packed = 0;
                for (int bit = 0; bit < 8; bit++) {
                    int x = xByte * 8 + bit;
                    if (x >= width) {
                        break;
                    }

                    int color = pixels[y * width + x];
                    int alpha = (color >>> 24) & 0xFF;
                    int luminance = alpha < 16
                            ? 255
                            : (((color >> 16) & 0xFF) * 299 + ((color >> 8) & 0xFF) * 587 + (color & 0xFF) * 114) / 1000;
                    if (luminance < MONOCHROME_THRESHOLD) {
                        packed |= 1 << (7 - bit);
                    }
                }
                rows[index++] = (byte) packed;
            }
        }

        return rows;
    }

    private static void write(@NonNull ByteArrayOutputStream out, int... bytes) {
        for (int value : bytes) {
            out.write(value);
        }
    }
}
