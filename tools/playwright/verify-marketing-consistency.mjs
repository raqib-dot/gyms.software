// Run after npm run build. --quick checks only the two originally reported pages.
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8000';
const quick = process.argv.includes('--quick');
const output = 'storage/app/marketing-consistency-review';
const features = ['billing-and-payments', 'cloud-access-control', 'membership-management-software', 'branded-mobile-app', 'class-scheduling', 'member-crm', 'staff-management', 'multi-location', 'reports'];
const solutions = ['gyms', 'yoga-studio-management', 'personal-trainer-software', 'cycling-studio-software', 'wellness-studio-management-software', 'pilates-management-software', 'boxing-gym-management-software', 'mixed-martial-arts-mma-gym-software', 'fitness-studio-management-software'];
const routes = quick ? features.slice(0, 2).map(s => `en/features/${s}`) : [
    'en', 'en/features', 'en/solutions', 'en/pricing', 'en/customers', 'en/resources', 'en/contact', 'en/privacy', 'en/terms', 'en/acceptable-use',
    ...features.map(s => `en/features/${s}`), ...solutions.map(s => `en/solutions/${s}`),
    'de/features/cloud-access-control', 'fr/features/billing-and-payments', 'fr/pricing',
];
const prefixes = ['ac', 'bp', 'mm', 'ba', 'cs', 'crm', 'sm', 'ml', 'ig'];
const reading = prefixes.flatMap(p => [`.${p}-section-copy > p`, `.${p}-checklist li`, `.${p}-feature p`, `.${p}-shortcut p`, `.${p}-benefit p`, `.${p}-benefit-grid p`, `.${p}-benefits-grid p`, `.${p}-workflow-grid p`, `.${p}-steps p`]).concat('.hp-feature-heading p', '.mp-plan-heading p', '.mp-question > p', '.mp-trial p');
const cards = prefixes.flatMap(p => [`.${p}-feature`, `.${p}-shortcut`]);
const panels = ['.ac-card', '.bp-section', '.mm-section', '.ba-section', '.cs-section', '.crm-section', '.ml-section', '.ig-section', '.fx-card', '.mp-plan', '.mp-panel'];
reading.push('.fx-card-copy > p', '.fx-checklist li', '.fx-closing p', '.sp-card-content p', '.sp-feature p', '.sp-demo-list li', '.cust-workflow-lead', '.cust-workflow-bullets span', '.re-cat p', '.re-article p', '.cp-channel p', '.cp-card-lede');
reading.push('.mk-legal-copy p', '.mk-legal-copy li');
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const report = [];
const failures = [];
try {
    const page = await browser.newPage({ reducedMotion: 'reduce' });
    page.on('pageerror', error => failures.push(`JavaScript: ${error.message}`));
    const footerReferences = new Map();
    for (const route of routes) {
        const response = await page.goto(`${base}/${route}`, { waitUntil: 'networkidle' });
        assert.equal(response.status(), 200, route);
        await page.evaluate(() => document.fonts.ready);
        for (const width of quick ? [1440] : [390, 820, 1440]) {
            await page.setViewportSize({ width, height: 1000 });
            for (const theme of quick ? ['light'] : ['light', 'dark']) {
                await page.evaluate(theme => {
                    document.body.classList.toggle('gs-light', theme === 'light');
                    document.body.dataset.theme = theme;
                    document.documentElement.dataset.theme = theme;
                }, theme);
                await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
                const result = await page.evaluate(({ reading, cards, panels }) => {
                    const visible = selector => [...document.querySelectorAll(selector)].filter(e => e.getBoundingClientRect().width > 0 && e.getBoundingClientRect().height > 0);
                    const type = e => { const s = getComputedStyle(e); return { fontFamily: s.fontFamily, fontSize: s.fontSize, lineHeight: s.lineHeight, letterSpacing: s.letterSpacing, wordSpacing: s.wordSpacing }; };
                    const box = e => { const s = getComputedStyle(e); return { padding: s.padding, gap: s.gap, marginTop: s.marginTop, marginBottom: s.marginBottom, width: Math.round(e.getBoundingClientRect().width), ...type(e) }; };
                    const footer = Object.fromEntries(['.mk-footer', '.mk-footer-grid', '.mk-footer-col h4', '.mk-footer-col a', '.mk-footer-tagline', '.mk-footer-bottom'].map(s => [s, box(document.querySelector(s))]));
                    return {
                        footer, overflow: document.documentElement.scrollWidth > innerWidth + 1,
                        clippedCopy: visible(reading.join(',')).filter(e => e.scrollWidth > e.clientWidth + 2 && !['auto', 'scroll'].includes(getComputedStyle(e).overflowX)).map(e => e.textContent.trim().slice(0, 60)),
                        reading: visible(reading.join(',')).map(e => ({ text: e.textContent.trim().slice(0, 50), ...type(e) })),
                        cards: visible(cards.join(',')).map(e => ({ selector: e.className, padding: getComputedStyle(e).padding })),
                        panels: visible(panels.join(',')).map(e => ({ selector: e.className, padding: getComputedStyle(e).padding })),
                        tiles: visible('.re-cat, .re-article, .cp-channel, .cust-workflow, .sp-card-content').map(e => ({ selector: e.className, padding: getComputedStyle(e).padding })),
                        solutionRows: visible('.ig-feature-grid').filter(e => getComputedStyle(e).display === 'flex').map(e => [...e.children].filter(c => c.getBoundingClientRect().width).map(c => Math.round(c.getBoundingClientRect().top))),
                    };
                }, { reading, cards, panels });
                const label = `${route} ${width} ${theme}`;
                const check = (ok, message) => { if (!ok) failures.push(`${label}: ${message}`); };
                const referenceKey = `${width}-${theme}`;
                if (!footerReferences.has(referenceKey)) footerReferences.set(referenceKey, result.footer);
                const referenceFooter = footerReferences.get(referenceKey);
                // Link widths depend on translated labels; compare the common geometry and type.
                for (const [selector, style] of Object.entries(result.footer)) {
                    for (const key of Object.keys(style).filter(k => k !== 'width')) check(style[key] === referenceFooter[selector][key], `${selector} ${key}: ${style[key]} != ${referenceFooter[selector][key]}`);
                }
                check(!result.overflow, 'horizontal document overflow');
                check(!result.clippedCopy.length, `clipped reading copy: ${result.clippedCopy.join('; ')}`);
                for (const copy of result.reading) {
                    check(copy.fontSize === '16px' && copy.lineHeight === '26.4px', `reading ${copy.fontSize}/${copy.lineHeight}: ${copy.text}`);
                    check(copy.fontFamily.includes('Inter'), `body font: ${copy.fontFamily}`);
                }
                for (const card of result.cards) check(card.padding === (width < 640 ? '20px' : '24px'), `${card.selector} padding: ${card.padding}`);
                for (const panel of result.panels) check(panel.padding === (width < 640 ? '24px' : '32px'), `${panel.selector} padding: ${panel.padding}`);
                for (const tile of result.tiles) check(tile.padding === (width < 640 ? '24px' : '28px'), `${tile.selector} padding: ${tile.padding}`);
                for (const rows of result.solutionRows) {
                    const columns = width < 640 ? 1 : width < 960 ? 2 : 3;
                    check(rows.slice(0, columns).every(y => y === rows[0]), 'solution cards wrap before filling their row');
                }
                report.push({ route, width, theme, ...result });
                console.log(`${label}: checked`);
                if (features.slice(0, 2).some(s => route === `en/features/${s}`) && (width === 1440 || width === 390)) {
                    await page.screenshot({ path: `${output}/${route.split('/').at(-1)}-${width}-${theme}.png`, fullPage: true });
                }
            }
        }
    }
} finally {
    await browser.close();
    await writeFile(`${output}/report.json`, JSON.stringify({ report, failures }, null, 2));
}
console.log(JSON.stringify({ pagesChecked: report.length, failures: failures.slice(0, 35), totalFailures: failures.length }, null, 2));
assert.equal(failures.length, 0, `See ${output}/report.json`);
