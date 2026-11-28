import assert from 'node:assert/strict';
import { access, mkdir, readFile, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';
import { pages } from './pages.mjs';
import { resourcePages } from './resource-pages.mjs';
import { cardHtml } from './card-template.mjs';
import { preparePage } from './prepare-page.mjs';

// Usage: node tools/og/generate.mjs [base URL] [slug ...] [--reuse]
const args = process.argv.slice(2);
const baseUrl = (args.find(arg => /^https?:/.test(arg)) ?? 'http://127.0.0.1:8013').replace(/\/$/, '');
const selected = args.filter(arg => !arg.startsWith('--') && !/^https?:/.test(arg));
const illustratedSlugs = new Set(resourcePages.map(page => page.slug));
const capturePages = pages.filter(page => !illustratedSlugs.has(page.slug));
const allPages = [...capturePages, ...resourcePages];
const catalog = selected.length ? capturePages.filter(page => selected.includes(page.slug)) : capturePages;
assert(catalog.length && selected.every(slug => catalog.some(page => page.slug === slug)), 'Unknown page or illustrated card: Resources images are maintained separately with imagegen');
const output = 'public/images/og';
const review = 'storage/app/marketing-social-images';
await mkdir(output, { recursive: true });
await mkdir(`${review}/sources`, { recursive: true });
const logo = `data:image/png;base64,${(await readFile('public/images/logo-black.png')).toString('base64')}`;
const browser = await chromium.launch({ headless: true });
try {
    const source = await browser.newPage({ viewport: { width: 1440, height: 1050 }, reducedMotion: 'reduce', deviceScaleFactor: 1 });
    const canvas = await browser.newPage({ viewport: { width: 1200, height: 630 }, reducedMotion: 'reduce', deviceScaleFactor: 1 });
    for (const spec of catalog) {
        const sourcePath = `${review}/sources/${spec.slug}.png`;
        if (!args.includes('--reuse')) {
            assert.equal((await source.goto(`${baseUrl}/en${spec.path}`, { waitUntil: 'networkidle' })).status(), 200, spec.path);
            const root = source.locator(spec.ready ?? 'main [id^="marketing-"][id$="-root"]');
            await root.waitFor({ state: 'visible' });
            await source.locator('[data-theme-choice="light"]').first().evaluate(button => button.click());
            await source.addStyleTag({ content: `
                *, *::before, *::after { animation: none !important; transition: none !important; }
                body, main, .ig-page, .fx-page, .mm-page, .ba-page, .ac-page, .bp-page, .crm-page, .sm-page, .ml-page { background: transparent !important; }
                body::before, body::after, .mm-background, .fx-grid-motif { display: none !important; }
                .mk-nav, .mm-example-label, .ac-example-label, .ba-example-note, .crm-example-caption, figcaption { visibility: hidden !important; }
                .ig-photo-hero .ig-hero-photo { aspect-ratio: 1.7; }
            ` });
            // Keep the overview image evergreen, independent of trial prices or availability.
            if (spec.slug === 'features') await source.locator('.fx-trial-tile').evaluate(tile => {
                tile.replaceChildren();
                tile.textContent = 'One connected platform';
                tile.style.cssText = 'font-size:22px;line-height:1.3;padding:22px;font-weight:700;text-align:center';
            });
            await preparePage(source, spec);
            await source.evaluate(() => document.fonts.ready);
            const visual = source.locator(spec.selector ?? 'section:has(h1) > :last-child').first();
            await visual.scrollIntoViewIfNeeded();
            await visual.locator('img').evaluateAll(images => Promise.all(images.map(img => img.decode())));
            await visual.evaluate(element => {
                element.setAttribute('data-og-art', '');
                for (const child of element.querySelectorAll('*')) {
                    if (getComputedStyle(child).visibility === 'hidden') child.setAttribute('data-og-hide', '');
                }
            });
            // Isolate the artwork from page backgrounds and overlapping sibling callouts.
            // Include breathing room so floating phones and preview shadows are not cropped.
            await source.addStyleTag({ content: `
                body * { visibility: hidden !important; }
                [data-og-art], [data-og-art] * { visibility: visible !important; }
                [data-og-art] [data-og-hide] { visibility: hidden !important; }
            ` });
            const clip = await visual.evaluate(element => {
                const rect = element.getBoundingClientRect();
                const x = Math.max(0, rect.left + scrollX - 32);
                const y = Math.max(0, rect.top + scrollY - 28);
                return { x, y, width: Math.min(document.documentElement.scrollWidth - x, rect.width + 64), height: rect.height + 56 };
            });
            await source.screenshot({ path: sourcePath, clip, fullPage: true, omitBackground: true, animations: 'disabled' });
        }
        const artwork = `data:image/png;base64,${(await readFile(sourcePath)).toString('base64')}`;
        await canvas.setContent(cardHtml(spec, artwork, logo), { waitUntil: 'networkidle' });
        await canvas.evaluate(() => document.fonts.ready);
        assert(await canvas.evaluate(async () => {
            const faces = await document.fonts.load('800 51px "Plus Jakarta Sans"');
            return faces.length > 0 && faces.every(face => face.status === 'loaded');
        }), 'Share-card font did not load');
        await canvas.locator('img').evaluateAll(images => Promise.all(images.map(img => img.decode())));
        const layout = await canvas.evaluate(() => {
            const copy = document.querySelector('.copy').getBoundingClientRect();
            return { copyBottom: copy.bottom, clipped: [...document.querySelectorAll('h1, h1 span, .label, .description')].some(el => el.scrollWidth > el.clientWidth + 1) };
        });
        assert(!layout.clipped && layout.copyBottom < 544, `${spec.slug}: copy overflows card`);
        await canvas.screenshot({ path: `${output}/${spec.slug}.jpg`, type: 'jpeg', quality: 90 });
        console.log(`Rendered ${spec.slug}.jpg`);
    }
    const tiles = allPages.map(spec => `<figure><img src="${baseUrl}/images/og/${spec.slug}.jpg"><figcaption>${spec.slug}</figcaption></figure>`).join('');
    const sheet = `<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0;padding:24px;background:#dbe9f4;font:13px Arial;color:#24415f}main{display:grid;grid-template-columns:repeat(4,1fr);gap:18px}figure{margin:0}img{display:block;width:100%;border-radius:8px}figcaption{padding:8px 3px}</style></head><body><main>${tiles}</main></body></html>`;
    await writeFile(`${review}/contact-sheet.html`, sheet);
    const available = await Promise.all(allPages.map(spec => access(`${output}/${spec.slug}.jpg`).then(() => true, () => false)));
    if (available.every(Boolean)) {
        await canvas.setViewportSize({ width: 1680, height: 1300 });
        await canvas.setContent(sheet, { waitUntil: 'networkidle' });
        await canvas.locator('img').evaluateAll(images => Promise.all(images.map(img => img.decode())));
        await canvas.screenshot({ path: `${review}/contact-sheet.png`, fullPage: true });
    }
} finally {
    await browser.close();
}
