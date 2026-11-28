import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const kiosk = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

const panelStart = kiosk.indexOf('const PhotoCapturePanel = (');
const panel = kiosk.slice(panelStart, kiosk.indexOf('const RenewalPanel = (', panelStart));
const takeStart = panel.indexOf('const takePhoto = async () => {');
const takePhoto = panel.slice(takeStart, panel.indexOf('const submitPhoto = async () => {', takeStart));

/*
 * "Take photo" used to draw whatever the video element held. With no camera,
 * or a camera that had not produced a frame yet, that was a 640x480 black
 * image, and "Save photo" stored it as the member's profile photo.
 */
test('the photo-required panel does not capture without a live camera frame', () => {
    assert.notEqual(panelStart, -1, 'PhotoCapturePanel is gone');
    assert.notEqual(takeStart, -1, 'takePhoto is gone');

    const guard = takePhoto.indexOf('if (!video.srcObject || !video.videoWidth || !video.videoHeight) {');
    const draw = takePhoto.indexOf('drawRotatedFrame(video, canvas, cameraRotationFor(payload));');
    assert.notEqual(guard, -1, 'takePhoto must check for a stream and a frame');
    assert.ok(guard < draw, 'the check must come before the frame is drawn');
    assert.match(takePhoto.slice(guard, draw), /await startCamera\(\);\s*return;/);
});

test('a black frame is turned down instead of being offered for saving', () => {
    const blank = takePhoto.indexOf('frameLooksBlank(ctx, canvas.width, canvas.height)');
    const keep = takePhoto.indexOf("setPhotoData(canvas.toDataURL('image/jpeg', 0.86));");
    assert.notEqual(blank, -1, 'takePhoto must reject blank frames');
    assert.ok(blank < keep, 'the blank check must come before the photo is kept');
    assert.match(takePhoto.slice(blank, keep), /setStatus\(\{ tone: 'error', message: '[^']+' \}\);\s*return;/);
});
