package com.gymsoftware.kioskwebview;

import android.Manifest;
import android.annotation.SuppressLint;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothManager;
import android.bluetooth.BluetoothSocket;
import android.content.Context;
import android.content.pm.PackageManager;
import android.os.Build;

import androidx.annotation.NonNull;
import androidx.core.content.ContextCompat;

import java.io.IOException;
import java.io.OutputStream;
import java.util.Set;

/**
 * A Bluetooth printer already paired with this tablet in Android's settings,
 * written to over the serial port profile.
 */
final class BluetoothPrinterTransport implements PrinterTransport {

    /**
     * A printer cuts the end off a job when the connection closes the moment
     * the last byte is written. This is the shortest wait that reliably lets
     * it finish.
     */
    private static final long SETTLE_AFTER_FLUSH_MS = 150L;

    private final Context context;

    BluetoothPrinterTransport(@NonNull Context context) {
        this.context = context.getApplicationContext();
    }

    // The permission is checked by hand below, and the send fails with a
    // reason when it has not been granted.
    @SuppressLint("MissingPermission")
    @Override
    public void send(@NonNull PrinterTarget target, @NonNull byte[] bytes) throws IOException {
        if (target.mac == null) {
            throw new IOException("Not a Bluetooth printer");
        }
        if (!hasConnectPermission()) {
            throw new IOException("This tablet has not been allowed to use Bluetooth");
        }

        BluetoothAdapter adapter = adapter();
        if (adapter == null) {
            throw new IOException("This tablet has no Bluetooth");
        }
        if (!adapter.isEnabled()) {
            throw new IOException("Bluetooth is switched off");
        }

        BluetoothDevice device;
        try {
            device = adapter.getRemoteDevice(target.mac);
        } catch (IllegalArgumentException e) {
            throw new IOException("Not a Bluetooth address: " + target.mac);
        }

        // A scan in progress slows a serial connection to a crawl.
        adapter.cancelDiscovery();

        try (BluetoothSocket socket = device.createRfcommSocketToServiceRecord(PrinterTarget.SPP_UUID)) {
            socket.connect();

            try (OutputStream out = socket.getOutputStream()) {
                out.write(bytes);
                out.flush();
                try {
                    Thread.sleep(SETTLE_AFTER_FLUSH_MS);
                } catch (InterruptedException e) {
                    Thread.currentThread().interrupt();
                }
            }
        } catch (SecurityException e) {
            throw new IOException("This tablet has not been allowed to use Bluetooth");
        }
    }

    // Opening a connection here would put a pairing prompt on screen, so this
    // only looks at whether the printer is paired.
    @SuppressLint("MissingPermission")
    @Override
    public boolean probe(@NonNull PrinterTarget target, int timeoutMs) {
        if (target.mac == null || !hasConnectPermission()) {
            return false;
        }

        try {
            BluetoothAdapter adapter = adapter();
            if (adapter == null || !adapter.isEnabled()) {
                return false;
            }

            Set<BluetoothDevice> paired = adapter.getBondedDevices();
            if (paired == null) {
                return false;
            }
            for (BluetoothDevice device : paired) {
                if (target.mac.equalsIgnoreCase(device.getAddress())) {
                    return true;
                }
            }

            return false;
        } catch (RuntimeException e) {
            return false;
        }
    }

    private BluetoothAdapter adapter() {
        BluetoothManager manager = (BluetoothManager) context.getSystemService(Context.BLUETOOTH_SERVICE);

        return manager == null ? null : manager.getAdapter();
    }

    /** Android 12 made connecting its own permission. Before that, install was enough. */
    private boolean hasConnectPermission() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.S) {
            return true;
        }

        return ContextCompat.checkSelfPermission(context, Manifest.permission.BLUETOOTH_CONNECT)
                == PackageManager.PERMISSION_GRANTED;
    }
}
