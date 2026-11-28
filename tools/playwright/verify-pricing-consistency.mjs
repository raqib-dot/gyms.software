// Run after npm run build. Checks rendered styles and the existing pricing controls.
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { mkdir, writeFile } from 'node:fs/promises';

const base = process.argv[2] ?? 'http://127.0.0.1:8000';
const quick = process.argv.includes('--quick');
const output = 'storage/app/pricing-consistency-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch();
const failures = [];
const report = [];
try {
    const page = await browser.newPage({ reducedMotion: 'reduce' });
    page.on('pageerror', error => failures.push(error.message));
    for (const width of quick ? [1440] : [320, 390, 820, 1440, 1920]) {
        await page.setViewportSize({ width, height: 1000 });
        await page.goto(`${base}/en/features/billing-and-payments`, { waitUntil: 'networkidle' });
        const reference = await page.locator('.bp-container').evaluate(e => e.getBoundingClientRect().width);
        for (const locale of quick ? ['en'] : ['en', 'fr']) {
            await page.goto(`${base}/${locale}/pricing`, { waitUntil: 'networkidle' });
            await page.locator('#marketing-pricing-root:not([hidden])').waitFor();
            await page.evaluate(() => document.fonts.ready);
            const count = await page.locator('.mp-plan').count();
            assert(count > 0, 'live plans are present');
            const toggle = page.locator('.mp-billing-toggle button');
            await toggle.nth(1).click();
            assert.equal(await toggle.nth(1).getAttribute('aria-pressed'), 'true');
            assert.equal(await page.locator('.mp-plan').count(), count);
            await toggle.nth(0).click();
            assert.equal(await toggle.nth(0).getAttribute('aria-pressed'), 'true');
            const question = page.locator('.mp-question').first();
            await question.locator('summary').click();
            assert(await question.locator('p').isVisible());
            for (const theme of quick ? ['light'] : ['light', 'dark']) {
                await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(e => e.click());
                const result = await page.evaluate(() => {
                    const visible = selector => [...document.querySelectorAll(selector)].filter(e => e.getBoundingClientRect().width > 0);
                    const styles = selector => visible(selector).map(e => {
                        const c = getComputedStyle(e);
                        return { text: e.textContent.trim().slice(0, 45), size: c.fontSize, line: c.lineHeight, padding: c.padding, width: e.getBoundingClientRect().width };
                    });
                    return {
                        containers: styles('.mp-container, .mk-nav > .mk-container, .mk-footer > .mk-container'),
                        titles: styles('.mp-plan h2'),
                        controls: styles('.mp-billing-toggle button, .mp-contact-link, .mp-waitlist'),
                        body: styles('.mp-table, .mp-table thead th, .mp-plan-features li, .mp-question > p, .mp-unavailable'),
                        meta: styles('.mp-price > span, .mp-currencies'),
                        cells: styles('.mp-table th, .mp-table td'),
                        overflow: document.documentElement.scrollWidth > innerWidth + 1,
                        heroClearsHeader: document.querySelector('.mp-hero .mp-eyebrow').getBoundingClientRect().top + scrollY >= document.querySelector('.mk-nav').getBoundingClientRect().height + 16,
                        clipped: visible('.mp-plan h2, .mp-plan p, .mp-plan li, .mp-question summary, .mp-question p, .mp-trial p').filter(e => e.scrollWidth > e.clientWidth + 2).map(e => e.textContent.slice(0, 60)),
                        tableScrollable: document.querySelector('.mp-table-scroll').scrollWidth > document.querySelector('.mp-table-scroll').clientWidth,
                    };
                });
                const check = (ok, message) => { if (!ok) failures.push(`${locale} ${width} ${theme}: ${message}`); };
                for (const c of result.containers) check(Math.abs(c.width - reference) < 1, `container ${c.width} != ${reference}`);
                for (const t of result.titles) check(t.size === '20px', `plan title ${t.size}`);
                for (const c of result.controls) check(c.size === '16px', `control ${c.size}`);
                for (const c of result.body) check(c.size === '16px', `reading ${c.size}: ${c.text}`);
                for (const c of result.meta) check(c.size === '14px', `supporting label ${c.size}`);
                for (const c of result.cells) check(c.padding === '12px 16px', `table padding ${c.padding}`);
                check(!result.overflow, 'document overflow');
                check(result.heroClearsHeader, 'hero content overlaps the fixed header');
                check(result.clipped.length === 0, `clipped text ${result.clipped.join('; ')}`);
                if (width < 640) check(result.tableScrollable, 'comparison must scroll at phone widths');
                report.push({ locale, width, theme, ...result });
                if (locale === 'en' && [390, 1440].includes(width) && theme === 'light') {
                    await page.screenshot({ path: `${output}/pricing-${width}.png`, fullPage: true });
                }
            }
        }
    }
} finally {
    await browser.close();
    await writeFile(`${output}/report.json`, JSON.stringify({ report, failures }, null, 2));
}
console.log(JSON.stringify({ checks: report.length, failures: failures.slice(0, 15), totalFailures: failures.length }, null, 2));
assert.equal(failures.length, 0, `See ${output}/report.json`);
