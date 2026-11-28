// @ts-check
import { useEffect, useState } from 'react';
import { readScannerStatus, subscribeScannerStatus } from '../util/scanner.js';

/**
 * Live state of the till's barcode reader.
 *
 * Reads once on mount and then follows the native shell's plug/unplug events.
 * On the web POS this stays `{supported:false}` — we cannot enumerate USB from
 * a browser, and a caller must render that as "we can't tell", never as a
 * fault: a wedge scanner works there exactly the same, unseen.
 *
 * @returns {{supported: boolean, connected: boolean, name: string|null}}
 */
export function useScannerStatus() {
    const [status, setStatus] = useState(() => readScannerStatus());

    useEffect(() => {
        setStatus(readScannerStatus());
        return subscribeScannerStatus(setStatus);
    }, []);

    return status;
}
