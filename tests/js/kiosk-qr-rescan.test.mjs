import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const kiosk = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

const overlayStart = kiosk.indexOf('const QrEntryOverlay = (');
const overlay = kiosk.slice(overlayStart, kiosk.indexOf('const FingerprintEntryOverlay = (', overlayStart));

/*
 * The scan loop used to end on the first code it read. A wrong code, a dropped
 * connection or a timeout left the overlay open with a live camera that no
 * longer scanned, and the member's second code was ignored.
 */
test('the QR camera keeps scanning after a code that was not accepted', () => {
    assert.notEqual(overlayStart, -1, 'QrEntryOverlay is gone');

    const scanStart = overlay.indexOf('const scan = async () => {');
    const scan = overlay.slice(scanStart, overlay.indexOf('scanTimerRef.current = window.setTimeout(scan, 300);', scanStart));

    // A detected code no longer ends the loop: nothing returns between
    // onDetected and the next tick being scheduled.
    assert.doesNotMatch(scan, /onDetected\(rawValue\);\s*return;/);
    assert.doesNotMatch(scan, /if \(cancelled \|\| detectedRef\.current \|\| !videoRef\.current\) return;/);

    // While the submit is in flight nothing is decoded. Once it has settled
    // with the overlay still open, the loop arms itself again.
    assert.match(scan, /if \(detectedRef\.current\) \{[\s\S]*?!busyRef\.current[\s\S]*?detectedRef\.current = false;[\s\S]*?Camera live\. Hold the member QR code in frame\.[\s\S]*?scanTimerRef\.current = window\.setTimeout\(scan, 260\);\s*return;\s*\}/);
    assert.match(overlay, /busyRef\.current = busy;/);
});

test('a refused code still in frame is not sent again', () => {
    assert.match(kiosk, /const QR_REFUSED_CODE_IGNORE_MS = \d[\d_]*;/);
    // Seeing the refused code again pushes the window on, so it is only read
    // again after it has been taken away and shown a second time.
    assert.match(overlay, /lastScan\.code === rawValue && Date\.now\(\) < lastScan\.ignoreUntil[\s\S]{0,200}lastScan\.ignoreUntil = Date\.now\(\) \+ QR_REFUSED_CODE_IGNORE_MS;/);
    // Reopening the overlay starts clean.
    assert.equal(overlay.match(/lastScanRef\.current = \{ code: '', at: 0, ignoreUntil: 0 \};/g).length, 2);
});
