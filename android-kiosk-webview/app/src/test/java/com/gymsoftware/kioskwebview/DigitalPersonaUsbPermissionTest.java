package com.gymsoftware.kioskwebview;

import org.junit.Test;

import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;

public class DigitalPersonaUsbPermissionTest {

    @Test
    public void uareu4500NeedsPermissionWhenNotGranted() {
        assertTrue(DigitalPersonaUsbPermission.needsPermissionRequest(1466, 10, false));
    }

    @Test
    public void uareu4500DoesNotNeedPermissionWhenAlreadyGranted() {
        assertFalse(DigitalPersonaUsbPermission.needsPermissionRequest(1466, 10, true));
    }

    @Test
    public void unrelatedUsbDeviceDoesNotNeedFingerprintPermission() {
        assertFalse(DigitalPersonaUsbPermission.needsPermissionRequest(8746, 1, false));
    }
}
