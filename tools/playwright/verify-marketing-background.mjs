// Check the painted document, not just the viewport or CSS theme class.
// Run after npm run build, with an optional route for a focused reproduction:
// node tools/playwright/verify-marketing-background.mjs http://127.0.0.1:8010 en/pricing
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { chromium } from 'playwright';

// Reuse the PNG decoder shipped with the existing qrcode dependency.
const { PNG } = createRequire(import.meta.resolve('qrcode'))('pngjs');
const baseUrl = process.argv[2] ?? 'http://127.0.0.1:8010';
const routes = process.argv.slice(3);
if (!routes.length) routes.push('en', 'en/solutions', 'en/features', 'en/pricing', 'en/customers', 'en/resources', 'en/contact', 'en/privacy', 'en/terms', 'en/acceptable-use');
const output = 'storage/app/marketing-layout-review/background';
await mkdir(output, { recursive: true });
const browser = await chromium.launch();
const report = [];
const pixel = (png, x, y) => [...png.data.subarray((y * png.width + x) * 4, (y * png.width + x) * 4 + 4)];
// A saturated blue highlight can have a high blue channel and still be dark.
// Check perceived brightness so the assertion follows the painted theme.
const matchesTheme = (rgba, theme) => {
  const brightness = rgba[0] * .2126 + rgba[1] * .7152 + rgba[2] * .0722;
  return rgba[3] === 255 && (theme === 'light' ? brightness > 160 : brightness < 140);
};

try {
  const page = await browser.newPage({ reducedMotion: 'reduce' });
  for (const route of routes) {
    for (const theme of ['light', 'dark']) {
      for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        const response = await page.goto(`${baseUrl}/${route}`, { waitUntil: 'networkidle' });
        assert.equal(response.status(), 200, route);
        await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(el => el.click());
        await page.evaluate(() => document.fonts.ready);
        const name = `${route.replaceAll('/', '-')}-${theme}-${width}`;
        // Capture from the top without visiting lower content: this reproduces
        // native full-page screenshots that reveal viewport-only backgrounds.
        const png = PNG.sync.read(await page.screenshot({
          path: `${output}/${name}.png`, fullPage: true, animations: 'disabled',
        }));
        const samples = [];
        for (let y = 916; y < png.height - 12; y += 233) {
          samples.push({ y, left: pixel(png, 2, y), right: pixel(png, png.width - 3, y) });
        }
        const canvas = await page.locator('body').evaluate(el => ({
          background: getComputedStyle(el).backgroundColor,
          height: el.getBoundingClientRect().height,
          backdropHeight: parseFloat(getComputedStyle(el, '::before').height),
          artwork: getComputedStyle(el, '::before').backgroundImage,
        }));
        const failures = samples.filter(sample => !matchesTheme(sample.left, theme) || !matchesTheme(sample.right, theme));
        report.push({ route, theme, width, canvas, failures });
        await writeFile(`${output}/report.json`, JSON.stringify(report, null, 2));
        assert.deepEqual(failures, [], `${name}: the full-page background must retain its theme below the viewport.`);
        assert.equal(canvas.background, theme === 'light' ? 'rgb(248, 250, 252)' : 'rgb(3, 7, 18)', `${name}: opaque themed canvas`);
        assert(canvas.backdropHeight >= canvas.height - 1, `${name}: the backdrop must cover the document height.`);
        assert(canvas.artwork.includes(`ribbons-${theme}-`), `${name}: use the matching scalable ribbon artwork.`);

        // The same background must stay correct during ordinary scrolling.
        await page.evaluate(() => window.scrollTo({ top: document.body.scrollHeight, behavior: 'instant' }));
        const bottom = PNG.sync.read(await page.screenshot({ animations: 'disabled' }));
        assert(matchesTheme(pixel(bottom, 2, bottom.height - 12), theme), `${name}: scrolled footer background`);
      }
    }
    console.log(`PASS: ${route} full-page and scrolled backgrounds in both themes, desktop and mobile.`);
  }
  // Tenant templates share data-marketing="true", but their own palette must
  // win. Exercise the real Boutique and Strength body utility classes against
  // the compiled stylesheet without creating tenant records in the database.
  const stylesheets = await page.locator('link[rel="stylesheet"]').evaluateAll(links => links.map(link => link.href).filter(href => href.includes('/build/assets/')));
  assert(stylesheets.length > 0, 'Expected a compiled app stylesheet for the tenant fixture.');
  const tenant = await browser.newPage();
  await tenant.setContent(`<!doctype html><html><head>${stylesheets.map(href => `<link rel="stylesheet" href="${href}">`).join('')}</head><body data-marketing="true" data-public-shell="tenant-website" class="min-h-screen bg-white font-[var(--tenant-font-body)] text-[#1C2B33] antialiased"><main>Tenant website</main></body></html>`, { waitUntil: 'networkidle' });
  const palette = () => tenant.locator('body').evaluate(el => ({ background: getComputedStyle(el).backgroundColor, color: getComputedStyle(el).color }));
  assert.deepEqual(await palette(), { background: 'rgb(255, 255, 255)', color: 'rgb(28, 43, 51)' }, 'Boutique tenant palette must remain independent.');
  await tenant.locator('body').evaluate(el => { el.className = 'min-h-screen bg-black text-white antialiased'; });
  assert.deepEqual(await palette(), { background: 'rgb(0, 0, 0)', color: 'rgb(255, 255, 255)' }, 'Strength tenant palette must remain independent.');
  await tenant.close();
  console.log(`PASS: ${report.length} full-page captures with below-viewport pixel checks.`);
  console.log('PASS: Boutique and Strength tenant palettes remain independent.');
} finally {
  await browser.close();
}
