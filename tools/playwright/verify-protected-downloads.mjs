// Requires published APKs and KIOSK_DOWNLOAD_PASSWORD in the environment.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { createReadStream } from 'node:fs';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8017';
const password = process.env.KIOSK_DOWNLOAD_PASSWORD;
assert(password, 'Set KIOSK_DOWNLOAD_PASSWORD before running this check.');
const sha256 = async path => {
    const hash = createHash('sha256');
    for await (const chunk of createReadStream(path)) hash.update(chunk);
    return hash.digest('hex');
};
const browser = await chromium.launch();
try {
    const page = await browser.newPage();
    await page.goto(`${base}/en/resources/downloads`, { waitUntil: 'networkidle' });
    assert.equal(await page.locator('[data-apk-download]').count(), 0);
    const denied = await page.request.get(`${base}/resources/downloads/kiosks/check_in/download`, { maxRedirects: 0 });
    assert.equal(denied.status(), 302);
    const csrf = await page.request.post(`${base}/en/resources/downloads/unlock`, { form: { password } });
    assert.equal(csrf.status(), 419, 'Password POST requires CSRF protection');

    await page.locator('#kiosk-download-password').fill('deliberately-incorrect');
    await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Unlock downloads', exact: true }).click()]);
    assert(await page.locator('#download-password-error').isVisible());
    assert.equal(await page.locator('#kiosk-download-password').inputValue(), '', 'Password is never repopulated');
    await page.locator('#kiosk-download-password').fill(password);
    await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Unlock downloads', exact: true }).click()]);
    assert.equal(await page.locator('[data-apk-download]').count(), 5);

    for (const type of ['check_in', 'check_out', 'registration', 'classes', 'pos']) {
        const flavor = type.replaceAll('_', '');
        const directory = `android-kiosk-webview/app/build/outputs/apk/${flavor}/release`;
        const metadata = JSON.parse(await readFile(`${directory}/output-metadata.json`, 'utf8')).elements[0];
        const [download] = await Promise.all([
            page.waitForEvent('download'),
            page.locator(`[data-apk-download][href$="/kiosks/${type}/download"]`).click(),
        ]);
        assert.equal(download.suggestedFilename(), `gym-kiosk-${flavor}-${metadata.versionName.replace(`-${flavor}`, '')}.apk`);
        assert.equal(await sha256(await download.path()), await sha256(`${directory}/${metadata.outputFile}`), `${type} APK matches the compiled release`);
        await download.delete();
    }
    await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Lock downloads', exact: true }).click()]);
    assert.equal(await page.locator('[data-apk-download]').count(), 0);
    assert.equal((await page.request.get(`${base}/resources/downloads/kiosks/check_in/download`, { maxRedirects: 0 })).status(), 302);

    const noJs = await browser.newPage({ javaScriptEnabled: false });
    await noJs.goto(`${base}/en/resources/downloads`);
    await noJs.locator('#kiosk-download-password').fill(password);
    await Promise.all([noJs.waitForNavigation(), noJs.getByRole('button', { name: 'Unlock downloads', exact: true }).click()]);
    assert.equal(await noJs.locator('[data-apk-download]').count(), 5, 'Unlocking and downloads work without JavaScript');
    console.log('Passed: CSRF, wrong password, unlock, all 5 APK hashes, lock, direct-link blocking and no-JavaScript access.');
} finally {
    await browser.close();
}
