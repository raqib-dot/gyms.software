// Run after npm run build. Exercises every resource page in both themes.
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { mkdir, writeFile } from 'node:fs/promises';

const base = process.argv[2] ?? 'http://127.0.0.1:8000';
const downloadsOnly = process.argv.includes('--downloads-only');
const output = downloadsOnly ? 'storage/app/downloads-review' : 'storage/app/resources-review';
const routes = downloadsOnly ? ['resources/downloads'] : ['resources', 'resources/help-center', 'resources/downloads', 'resources/about', 'resources/blog',
    'resources/blog/uk-fitness-market-2026', 'resources/blog/member-retention-benchmark-2026',
    'resources/blog/uk-gym-membership-prices-2026'];
const quick = process.argv.includes('--quick');
await mkdir(output, { recursive: true });
const browser = await chromium.launch();
const failures = [];
const report = [];
try {
    const page = await browser.newPage({ reducedMotion: 'reduce' });
    page.on('pageerror', error => failures.push(error.message));
    for (const width of quick ? [1440] : [390, 820, 1440]) {
        await page.setViewportSize({ width, height: 1000 });
        for (const route of routes) {
            const response = await page.goto(`${base}/en/${route}`, { waitUntil: 'networkidle' });
            assert.equal(response.status(), 200, route);
            if (route === 'resources/downloads') {
                if (process.env.KIOSK_DOWNLOAD_PASSWORD && await page.locator('#kiosk-download-password').count()) {
                    await page.locator('#kiosk-download-password').fill(process.env.KIOSK_DOWNLOAD_PASSWORD);
                    await Promise.all([
                        page.waitForNavigation({ waitUntil: 'networkidle' }),
                        page.getByRole('button', { name: 'Unlock downloads', exact: true }).click(),
                    ]);
                    assert.equal(await page.locator('.download-card').count(), 5, 'All five kiosk types are listed');
                }
                for (const selector of ['[data-mk-desktop-menu="resources"]', '[data-mk-mobile-menu="resources"]']) {
                    const labels = await page.locator(`${selector} [data-mk-page-link]`).evaluateAll(es => es.map(e => e.dataset.mkPageLink));
                    assert.equal(labels[labels.indexOf('FAQs') + 1], 'Downloads', 'Downloads immediately follows FAQs');
                }
                assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), `${base}/en/resources/downloads`);
            }
            if (route === 'resources/help-center') {
                const summary = page.locator('.hc-faq summary').first();
                await summary.focus();
                const focus = await summary.evaluate(e => ({
                    offset: parseFloat(getComputedStyle(e).outlineOffset),
                    width: parseFloat(getComputedStyle(e).outlineWidth),
                    clips: getComputedStyle(e.parentElement).overflow === 'hidden',
                }));
                assert(!focus.clips || focus.offset <= -focus.width, 'FAQ focus outline remains inside its clipped panel');
                await page.keyboard.press('Enter');
                assert(await page.locator('.hc-faq-body').first().isVisible(), 'FAQ opens with the keyboard');
                await page.keyboard.press('Enter');
                assert(!(await page.locator('.hc-faq-body').first().isVisible()), 'FAQ closes with the keyboard');
                await page.evaluate(() => scrollTo(0, 0));
            }
            for (const href of await page.locator('main a[href*="/pricing"], main a[href*="/register"]').evaluateAll(es => es.map(e => e.href))) {
                assert.equal(new URL(href).searchParams.get('currency'), 'USD', href);
            }
            for (const theme of ['light', 'dark']) {
                await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(e => e.click());
                await page.waitForFunction(t => document.body.classList.contains('gs-light') === (t === 'light'), theme);
                await page.evaluate(() => {
                    for (const detail of document.querySelectorAll('main details')) detail.open = true;
                });
                // Wait for the actual theme transitions, including under a busy test runner.
                await page.waitForFunction(() => !document.getAnimations().some(animation =>
                    animation instanceof CSSTransition && animation.playState === 'running'));
                const result = await page.evaluate(() => {
                    const rgba = s => {
                        const match = s.match(/^rgba?\(([^)]+)\)/);
                        if (!match) return [0, 0, 0, 0];
                        const values = match[1].split(',').map(Number);
                        return [...values.slice(0, 3), values[3] ?? 1];
                    };
                    const blend = (front, back) => front.slice(0, 3).map((v, i) => v * front[3] + back[i] * (1 - front[3])).concat(1);
                    const luminance = c => c.slice(0, 3).map(v => {
                        v /= 255;
                        return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
                    }).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
                    const background = element => {
                        if (!element) return [255, 255, 255, 1];
                        const c = getComputedStyle(element);
                        let color = rgba(c.backgroundColor);
                        // Use the final opaque gradient stop as the panel's base.
                        const stops = [...c.backgroundImage.matchAll(/rgba?\([^)]+\)/g)].map(m => rgba(m[0]));
                        const opaque = stops.filter(s => s[3] === 1).at(-1);
                        if (opaque) color = opaque;
                        return color[3] === 1 ? color : blend(color, background(element.parentElement));
                    };
                    const lowContrast = [];
                    const clipped = [];
                    for (const element of document.querySelectorAll('main *')) {
                        if (!element.getBoundingClientRect().width || ![...element.childNodes].some(n => n.nodeType === 3 && n.textContent.trim())) continue;
                        const c = getComputedStyle(element);
                        if (c.visibility === 'hidden' || c.backgroundClip === 'text' || element.closest('svg')) continue;
                        const text = element.textContent.trim().slice(0, 75);
                        const bg = background(element);
                        const fg = blend(rgba(c.color), bg);
                        const [lighter, darker] = [luminance(fg), luminance(bg)].sort((a, b) => b - a);
                        const ratio = (lighter + 0.05) / (darker + 0.05);
                        const large = parseFloat(c.fontSize) >= 24 || (parseFloat(c.fontSize) >= 18.66 && parseInt(c.fontWeight) >= 700);
                        if (ratio < (large ? 3 : 4.5)) lowContrast.push({ text, class: element.className, ratio: +ratio.toFixed(2), color: c.color });
                        if (element.clientWidth && element.scrollWidth > element.clientWidth + 2) clipped.push(text);
                    }
                    const hero = document.querySelector('main h1').getBoundingClientRect();
                    return {
                        lowContrast, clipped,
                        overflow: document.documentElement.scrollWidth > innerWidth + 1,
                        heroClearsHeader: hero.top + scrollY > document.querySelector('.mk-nav').getBoundingClientRect().height,
                        text: document.querySelector('main').innerText,
                    };
                });
                const check = (ok, message) => { if (!ok) failures.push(`${width} ${route} ${theme}: ${message}`); };
                check(!result.overflow, 'horizontal overflow');
                check(result.heroClearsHeader, 'hero overlaps header');
                check(!result.clipped.length, `clipped: ${result.clipped.join('; ')}`);
                check(!result.lowContrast.length, `low contrast: ${JSON.stringify(result.lowContrast)}`);
                check(!/£9\.99|£49\/month|Six plans/.test(result.text), 'stale product pricing');
                if (route !== 'resources/downloads') check(result.text.includes('$9.99 USD'), 'missing USD trial');
                report.push({ width, route, theme, ...result, text: undefined });
                if (width !== 820) await page.screenshot({ path: `${output}/${route.replaceAll('/', '-')}-${width}-${theme}.png`, fullPage: true });
            }
        }
    }
    await page.goto(`${base}/fr/resources/help-center`, { waitUntil: 'networkidle' });
    assert(await page.locator('body').evaluate(e => !e.classList.contains('gs-light')), 'theme persists on localized navigation');
    assert((await page.locator('main').innerText()).includes('$9.99 USD'), 'localized resources retain USD prices');
} finally {
    await browser.close();
    await writeFile(`${output}/report.json`, JSON.stringify({ report, failures }, null, 2));
}
console.log(JSON.stringify({ checks: report.length, failures: failures.slice(0, 6), totalFailures: failures.length }, null, 2));
assert.equal(failures.length, 0, `See ${output}/report.json`);
