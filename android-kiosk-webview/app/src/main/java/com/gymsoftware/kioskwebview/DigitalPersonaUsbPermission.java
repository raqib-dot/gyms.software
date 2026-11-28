package com.gymsoftware.kioskwebview;

import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.hardware.usb.UsbDevice;
import android.hardware.usb.UsbManager;
import android.os.Build;

import java.util.HashMap;

final class DigitalPersonaUsbPermission {

    static final int VENDOR_DIGITAL_PERSONA = 1466; // 0x05BA
    static final int PRODUCT_UAREU_4500 = 10;       // 0x000A

    private DigitalPersonaUsbPermission() {
    }

    static boolean needsPermissionRequest(int vendorId, int productId, boolean hasPermission) {
        return isSupportedReader(vendorId, productId) && !hasPermission;
    }

    static boolean isSupportedReader(int vendorId, int productId) {
        return vendorId == VENDOR_DIGITAL_PERSONA && productId == PRODUCT_UAREU_4500;
    }

    static UsbDevice findSupportedReader(UsbManager usbManager) {
        if (usbManager == null) {
            return null;
        }

        HashMap<String, UsbDevice> devices = usbManager.getDeviceList();
        if (devices == null || devices.isEmpty()) {
            return null;
        }

        for (UsbDevice device : devices.values()) {
            if (device != null && isSupportedReader(device.getVendorId(), device.getProductId())) {
                return device;
            }
        }

        return null;
    }

    static String describeDevices(UsbManager usbManager) {
        if (usbManager == null) {
            return "usbManager=null";
        }

        HashMap<String, UsbDevice> devices = usbManager.getDeviceList();
        if (devices == null || devices.isEmpty()) {
            return "devices=0";
        }

        StringBuilder out = new StringBuilder("devices=").append(devices.size());
        for (UsbDevice device : devices.values()) {
            if (device == null) {
                continue;
            }
            out.append(" [")
                    .append(device.getDeviceName())
                    .append(" vid=")
                    .append(device.getVendorId())
                    .append(" pid=")
                    .append(device.getProductId())
                    .append(" permission=")
                    .append(usbManager.hasPermission(device))
                    .append("]");
        }
        return out.toString();
    }

    static boolean hasPermissionForSupportedReader(UsbManager usbManager) {
        UsbDevice device = findSupportedReader(usbManager);
        return device != null && usbManager.hasPermission(device);
    }

    static boolean requestPermissionIfNeeded(Context context, UsbManager usbManager, String action) {
        UsbDevice device = findSupportedReader(usbManager);
        if (context == null || usbManager == null || device == null) {
            return false;
        }

        if (!needsPermissionRequest(device.getVendorId(), device.getProductId(), usbManager.hasPermission(device))) {
            return false;
        }

        Intent intent = new Intent(action).setPackage(context.getPackageName());
        PendingIntent pendingIntent = PendingIntent.getBroadcast(
                context,
                0,
                intent,
                pendingIntentFlags()
        );

        usbManager.requestPermission(device, pendingIntent);
        return true;
    }

    private static int pendingIntentFlags() {
        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            return flags | PendingIntent.FLAG_MUTABLE;
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            return flags | PendingIntent.FLAG_IMMUTABLE;
        }
        return flags;
    }
}
