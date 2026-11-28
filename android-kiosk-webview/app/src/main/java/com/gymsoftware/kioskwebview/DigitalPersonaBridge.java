package com.gymsoftware.kioskwebview;

import android.content.Context;
import android.hardware.usb.UsbDevice;
import android.hardware.usb.UsbManager;
import android.util.Base64;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;

import com.digitalpersona.uareu.Engine;
import com.digitalpersona.uareu.Fid;
import com.digitalpersona.uareu.Fmd;
import com.digitalpersona.uareu.Reader;
import com.digitalpersona.uareu.ReaderCollection;
import com.digitalpersona.uareu.UareUException;
import com.digitalpersona.uareu.UareUGlobal;

import org.json.JSONObject;

import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;

/**
 * Exposed to WebView as: window.DigitalPersona
 *
 * The kiosk web pages call:
 *  - window.DigitalPersona.captureAsync(callbackId)
 *  - window.DigitalPersona.cancelCapture(callbackId)
 *  - window.DigitalPersona.capture()
 *  - window.DigitalPersona.getLastError()
 */
public class DigitalPersonaBridge {

    private final Context appContext;
    private final WebView webView;
    private final ExecutorService captureExecutor = Executors.newSingleThreadExecutor();
    private final Object captureLock = new Object();

    private Reader activeReader = null;
    private Future<?> activeCapture = null;
    private String activeCallbackId = null;
    private String lastError = "";

    public DigitalPersonaBridge(Context appContext, WebView webView) {
        this.appContext = appContext;
        this.webView = webView;
    }

    @JavascriptInterface
    public String getLastError() {
        return lastError;
    }

    private void setLastError(String err) {
        lastError = err == null ? "" : err;
    }

    @JavascriptInterface
    public void captureAsync(String callbackId) {
        String safeCallbackId = callbackId == null ? "" : callbackId.trim();
        if (safeCallbackId.isEmpty()) {
            return;
        }

        synchronized (captureLock) {
            if (activeCapture != null && !activeCapture.isDone()) {
                dispatchCaptureResult(safeCallbackId, CaptureOutcome.error("Fingerprint reader is already scanning."));
                return;
            }

            activeCallbackId = safeCallbackId;
            activeCapture = captureExecutor.submit(() -> {
                CaptureOutcome outcome = captureBlocking(safeCallbackId);
                boolean shouldDispatch;
                synchronized (captureLock) {
                    shouldDispatch = safeCallbackId.equals(activeCallbackId);
                    if (shouldDispatch) {
                        activeCallbackId = null;
                    }
                    activeCapture = null;
                }

                if (shouldDispatch) {
                    dispatchCaptureResult(safeCallbackId, outcome);
                }
            });
        }
    }

    @JavascriptInterface
    public void cancelCapture(String callbackId) {
        Reader readerToCancel;
        synchronized (captureLock) {
            if (callbackId != null && !callbackId.trim().isEmpty() && !callbackId.equals(activeCallbackId)) {
                return;
            }

            activeCallbackId = null;
            readerToCancel = activeReader;
        }

        if (readerToCancel != null) {
            try {
                activeReader.CancelCapture();
            } catch (Exception ignored) {
            }
        }
        setLastError("Fingerprint capture cancelled.");
    }

    /**
     * Capture a fingerprint and return a base64 ANSI 378 template.
     *
     * Returns empty string on failure; call getLastError() for details.
     * Kept for older web bundles; the kiosk now prefers captureAsync().
     */
    @JavascriptInterface
    public String capture() {
        CaptureOutcome outcome = captureBlocking(null);
        return outcome.success ? outcome.template : "";
    }

    private CaptureOutcome captureBlocking(String callbackId) {
        setLastError("");

        Reader reader = null;
        try {
            UsbManager usbManager = (UsbManager) appContext.getSystemService(Context.USB_SERVICE);
            UsbDevice usbReader = DigitalPersonaUsbPermission.findSupportedReader(usbManager);
            if (usbReader != null && !usbManager.hasPermission(usbReader)) {
                return fail("Fingerprint reader detected, but Android USB permission is not granted yet. Allow the USB permission popup and try again.");
            }

            ReaderCollection readers = UareUGlobal.GetReaderCollection(appContext);
            readers.GetReaders();

            if (readers.size() <= 0) {
                return fail("No fingerprint reader detected.");
            }

            reader = readers.get(0);
            reader.Open(Reader.Priority.EXCLUSIVE);
            synchronized (captureLock) {
                activeReader = reader;
            }
            dispatchReaderReady(callbackId);

            int dpi = 500;
            try {
                Reader.Capabilities caps = reader.GetCapabilities();
                if (caps != null && caps.resolutions != null && caps.resolutions.length > 0) {
                    dpi = caps.resolutions[0];
                }
            } catch (Exception ignored) {
                // keep fallback dpi
            }

            Reader.CaptureResult cap = reader.Capture(
                    Fid.Format.ANSI_381_2004,
                    Reader.ImageProcessing.IMG_PROC_DEFAULT,
                    dpi,
                    15000
            );

            if (cap == null || cap.image == null) {
                return fail("Capture failed (no image).");
            }
            if (cap.quality != Reader.CaptureQuality.GOOD) {
                return fail("Fingerprint image was not clear. Lift your finger and place it flat on the scanner again.");
            }

            Engine engine = UareUGlobal.GetEngine();
            Fmd fmd = engine.CreateFmd(cap.image, Fmd.Format.ANSI_378_2004);
            if (fmd == null || fmd.getData() == null || fmd.getData().length == 0) {
                return fail("Capture failed (no template).");
            }

            return CaptureOutcome.success(Base64.encodeToString(fmd.getData(), Base64.NO_WRAP));

        } catch (UareUException e) {
            return fail("UareU error: " + (e.getCode() & 0xffff));
        } catch (Exception e) {
            return fail("Capture error: " + e.getMessage());
        } finally {
            if (reader != null) {
                try {
                    try {
                        reader.CancelCapture();
                    } catch (Exception ignored) {
                    }
                    reader.Close();
                } catch (Exception ignored) {
                }
            }
            synchronized (captureLock) {
                if (activeReader == reader) {
                    activeReader = null;
                }
            }
        }
    }

    private CaptureOutcome fail(String message) {
        setLastError(message);
        return CaptureOutcome.error(message);
    }

    private void dispatchReaderReady(String callbackId) {
        if (callbackId == null || callbackId.trim().isEmpty()) {
            return;
        }

        dispatchCaptureResult(callbackId, CaptureOutcome.ready());
    }

    private void dispatchCaptureResult(String callbackId, CaptureOutcome outcome) {
        if (webView == null) {
            return;
        }

        String js = "(function(){var callbacks=window.__kioskDigitalPersonaCaptureCallbacks;"
                + "var callback=callbacks&&callbacks[" + JSONObject.quote(callbackId) + "];"
                + "if(callback){callback(" + outcome.toJson() + ");}})();";
        webView.post(() -> webView.evaluateJavascript(js, null));
    }

    private static final class CaptureOutcome {
        final boolean success;
        final String template;
        final String message;
        final String type;

        private CaptureOutcome(boolean success, String template, String message, String type) {
            this.success = success;
            this.template = template == null ? "" : template;
            this.message = message == null ? "" : message;
            this.type = type == null ? "" : type;
        }

        static CaptureOutcome success(String template) {
            return new CaptureOutcome(true, template, "", "capture_result");
        }

        static CaptureOutcome error(String message) {
            return new CaptureOutcome(false, "", message, "capture_error");
        }

        static CaptureOutcome ready() {
            return new CaptureOutcome(true, "", "", "reader_ready");
        }

        String toJson() {
            return "{\"success\":" + success
                    + ",\"type\":" + JSONObject.quote(type)
                    + ",\"template\":" + JSONObject.quote(template)
                    + ",\"message\":" + JSONObject.quote(message)
                    + "}";
        }
    }
}
