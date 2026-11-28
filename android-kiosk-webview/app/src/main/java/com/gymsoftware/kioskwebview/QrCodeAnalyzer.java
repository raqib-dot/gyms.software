package com.gymsoftware.kioskwebview;

import android.annotation.SuppressLint;

import androidx.annotation.NonNull;
import androidx.camera.core.ImageAnalysis;
import androidx.camera.core.ImageProxy;

import com.google.mlkit.vision.barcode.BarcodeScanner;
import com.google.mlkit.vision.barcode.BarcodeScannerOptions;
import com.google.mlkit.vision.barcode.BarcodeScanning;
import com.google.mlkit.vision.barcode.common.Barcode;
import com.google.mlkit.vision.common.InputImage;

import java.util.List;

public class QrCodeAnalyzer implements ImageAnalysis.Analyzer {

    public interface Listener {
        void onQrText(@NonNull String text);
    }

    private final BarcodeScanner scanner;
    private final Listener listener;
    private boolean delivered = false;

    public QrCodeAnalyzer(@NonNull Listener listener) {
        this.listener = listener;
        BarcodeScannerOptions options = new BarcodeScannerOptions.Builder()
                .setBarcodeFormats(Barcode.FORMAT_QR_CODE)
                .build();
        this.scanner = BarcodeScanning.getClient(options);
    }

    @SuppressLint("UnsafeOptInUsageError")
    @Override
    public void analyze(@NonNull ImageProxy imageProxy) {
        if (delivered) {
            imageProxy.close();
            return;
        }

        if (imageProxy.getImage() == null) {
            imageProxy.close();
            return;
        }

        InputImage image = InputImage.fromMediaImage(
                imageProxy.getImage(),
                imageProxy.getImageInfo().getRotationDegrees()
        );

        scanner.process(image)
                .addOnSuccessListener(this::handleBarcodes)
                .addOnFailureListener(e -> {
                    // ignore
                })
                .addOnCompleteListener(t -> imageProxy.close());
    }

    private void handleBarcodes(List<Barcode> barcodes) {
        if (delivered) {
            return;
        }

        for (Barcode b : barcodes) {
            String raw = b.getRawValue();
            if (raw == null) {
                continue;
            }

            raw = raw.trim();
            if (raw.isEmpty()) {
                continue;
            }

            delivered = true;
            listener.onQrText(raw);
            return;
        }
    }
}
