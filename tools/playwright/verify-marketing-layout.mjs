// Run against a local preview after `npm run build`:
// node tools/playwright/verify-marketing-layout.mjs http://127.0.0.1:8010
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const baseUrl = process.argv[2] ?? 'http://127.0.0.1:8010';
const output = 'storage/app/marketing-layout-review';
const routes = ['en', 'en/solutions', 'en/features', 'en/pricing', 'en/customers', 'en/resources', 'en/contact', 'en/privacy', 'en/terms', 'en/acceptable-use', 'fr/pricing',
  ...['gyms', 'yoga-studio-management', 'personal-trainer-software', 'cycling-studio-software', 'wellness-studio-management-software'].map(slug => `en/solutions/${slug}`)];
const widths = [320, 390, 600, 639, 640, 768, 940, 1024, 1180, 1280, 1440, 1920];
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true });
const report = [];
try {
  const page = await browser.newPage({ reducedMotion: 'reduce' });
  // Compare every public page with the real homepage at each breakpoint.
  // This catches drift between entrypoint CSS, Blade fallbacks and the shell.
  const homepage = new Map();
  for (const width of widths) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto(`${baseUrl}/en`, { waitUntil: 'networkidle' });
    await page.evaluate(() => document.fonts.ready);
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    homepage.set(width, await page.evaluate(() => {
      const container = document.querySelector('.hp-hero.hp-container').getBoundingClientRect();
      const title = getComputedStyle(document.querySelector('.hp-hero h1'));
      return { width: container.width, x: container.x, fontSize: title.fontSize, fontFamily: title.fontFamily, lineHeight: title.lineHeight };
    }));
  }
  for (const theme of ['dark', 'light']) {
    for (const route of routes) {
      const response = await page.goto(`${baseUrl}/${route}`, { waitUntil: 'networkidle' });
      assert.equal(response.status(), 200, route);
      await page.locator(`[data-theme-choice="${theme}"]`).first().evaluate(button => button.click());
      assert.equal(await page.locator('body').evaluate(el => el.classList.contains('gs-light')), theme === 'light');
      await page.evaluate(() => document.fonts.ready);
      await page.locator('main img[loading="lazy"]').evaluateAll(images => Promise.all(images.map(async img => {
        img.loading = 'eager';
        await img.decode().catch(() => {});
      })));
      for (const width of widths) {
        await page.setViewportSize({ width, height: 900 });
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        const reference = homepage.get(width);
        // Media queries and inherited custom properties can settle after the
        // viewport event under parallel browser load. Await the rendered shell.
        await page.waitForFunction(reference => {
          const shell = document.querySelector('.mk-container').getBoundingClientRect();
          const title = getComputedStyle(document.querySelector('main h1'));
          return Math.abs(shell.width - reference.width) < 1 && title.fontSize === reference.fontSize;
        }, reference, { timeout: 5000 });
        const result = await page.evaluate(() => {
          // Check nested content too: section overflow masks can conceal broken
          // grids even when the document itself has no horizontal scrollbar.
          const clipped = [...document.querySelectorAll('main div, main article, main p, main h1, main h2, main h3, main a, main span, main strong, .mk-footer div, .mk-footer p, .mk-footer a')]
            // The React homepage has transformed device frames and clipped
            // decorative ribbons. Check their reading content, not the art's
            // wrapper scrollWidth; its own suite checks the full page as well.
            .filter(el => !el.closest('.sr-only') && !(el.tagName === 'DIV' && el.closest('.hp-home')))
            .filter(el => el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 2)
            .filter(el => !['auto', 'scroll'].includes(getComputedStyle(el).overflowX))
            .map(el => ({ element: `${el.tagName.toLowerCase()}.${el.className}`, width: el.clientWidth, contentWidth: el.scrollWidth }));
          const splitWords = [];
          for (const el of document.querySelectorAll('.gs-module-row-title, .gs-module-stat strong, .gs-billing-stats strong, .gs-marketing-stats strong')) {
            for (const node of el.childNodes) {
              if (node.nodeType !== Node.TEXT_NODE) continue;
              for (const match of node.textContent.matchAll(/\S+/g)) {
                const range = document.createRange();
                range.setStart(node, match.index);
                range.setEnd(node, match.index + match[0].length);
                if (range.getClientRects().length > 1) splitWords.push(match[0]);
              }
            }
          }
          const containers = [...document.querySelectorAll('.mk-container, .gs-container, .hp-container, .ig-container, .mk-legal-container')]
            .filter(el => el.getBoundingClientRect().width > 0)
            .map(el => ({ className: el.className, width: el.getBoundingClientRect().width, x: el.getBoundingClientRect().x }));
          const title = getComputedStyle(document.querySelector('main h1'));
          const readingCopy = [...document.querySelectorAll('.ig-feature p, .ig-section-copy > p, .ig-checklist li, .ig-benefit p, .ig-workflow p, .ig-closing p')]
            .filter(el => el.getBoundingClientRect().width > 0)
            .map(el => ({ text: el.textContent.slice(0, 45), fontSize: parseFloat(getComputedStyle(el).fontSize) }));
          return { documentWidth: document.documentElement.scrollWidth, viewport: innerWidth, clipped, splitWords, containers,
            title: { fontSize: title.fontSize, fontFamily: title.fontFamily, lineHeight: title.lineHeight }, readingCopy };
        });
        assert(result.containers.length > 0, `${route}: expected public containers`);
        for (const container of result.containers) {
          assert(Math.abs(container.width - reference.width) < 1 && Math.abs(container.x - reference.x) < 1,
            `${route} ${width}: ${container.className} must align with the homepage (${JSON.stringify(container)} vs ${JSON.stringify(reference)})`);
        }
        for (const key of ['fontSize', 'fontFamily', 'lineHeight']) assert.equal(result.title[key], reference[key], `${route} ${width}: hero ${key} must match homepage`);
        assert(result.readingCopy.every(copy => copy.fontSize >= 16), `${route} ${width}: solution reading text must be at least 16px`);
        report.push({ route, theme, width, ...result });
        if (result.documentWidth > width + 1 || result.clipped.length || result.splitWords.length) console.log(JSON.stringify({ route, theme, width, clipped: result.clipped, splitWords: result.splitWords }));
      }
      console.log(`PASS: ${route} ${theme} widths, typography and layout at ${widths.length} viewport sizes.`);
    }
  }
  await writeFile(`${output}/layout-report.json`, JSON.stringify(report, null, 2));
  assert.deepEqual(report.filter(r => r.documentWidth > r.width + 1 || r.clipped.length || r.splitWords.length), [], 'Marketing content must fit without clipping or splitting preview labels and numbers.');

  // Exercise public controls without sending contact messages.
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`${baseUrl}/en`, { waitUntil: 'networkidle' });
  await page.locator('[data-mk-nav-toggle]').click();
  assert.equal(await page.locator('[data-mk-nav-toggle]').getAttribute('aria-expanded'), 'true');
  await page.keyboard.press('Escape');
  assert.equal(await page.locator('[data-mk-nav-toggle]').getAttribute('aria-expanded'), 'false');
  await page.goto(`${baseUrl}/en/pricing`, { waitUntil: 'networkidle' });
  await page.locator('[data-period="annual"]').click();
  assert(await page.locator('[data-period="annual"]').evaluate(el => el.classList.contains('is-active')));
  await page.locator('[data-period="monthly"]').click();
  assert(await page.locator('[data-period="monthly"]').evaluate(el => el.classList.contains('is-active')));
  const comparison = page.getByRole('region', { name: /in each tier/ });
  const featureLabel = page.locator('.pr-table tbody th[scope="row"]').first();
  const labelStart = (await featureLabel.boundingBox()).x;
  await comparison.focus();
  await page.keyboard.press('End');
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  // End can animate native scrolling; explicitly scroll to the last column and
  // verify it is reachable without changing the page width.
  assert(await comparison.evaluate(el => { el.scrollLeft = el.scrollWidth; return el.scrollLeft > 0; }));
  assert(Math.abs((await featureLabel.boundingBox()).x - labelStart) < 2, 'Feature labels must remain visible while comparing the last pricing column.');
  for (const width of [320, 390, 600]) {
    await page.setViewportSize({ width, height: 900 });
    assert(await comparison.evaluate(el => {
      el.scrollLeft = el.scrollWidth;
      const first = el.querySelector('thead th:first-child').getBoundingClientRect();
      const last = el.querySelector('thead th:last-child').getBoundingClientRect();
      const group = el.querySelector('.pr-group-row span').getBoundingClientRect();
      return last.left >= first.right - 2 && last.right <= el.getBoundingClientRect().right + 2 && group.left >= el.getBoundingClientRect().left;
    }), 'The entire final plan column must remain visible beside the sticky feature labels.');
  }
  await page.setViewportSize({ width: 390, height: 900 });
  await page.locator('.pr-faq summary').first().click();
  assert(await page.locator('.pr-faq details').first().getAttribute('open') !== null);

  for (const [route, selector] of [['features', '.feat-hero-tile'], ['customers', '.cust-filter']]) {
    await page.goto(`${baseUrl}/en/${route}`, { waitUntil: 'networkidle' });
    const links = page.locator(selector);
    for (let i = 0; i < await links.count(); i++) {
      const target = await links.nth(i).getAttribute('href');
      await links.nth(i).click();
      await page.waitForFunction(id => Math.abs(document.querySelector(id).getBoundingClientRect().top - 108) < 4, target);
      assert((await page.locator(target).boundingBox()).y >= (await page.locator('.mk-nav').boundingBox()).height, 'Anchor content must clear the fixed header.');
    }
  }
  await page.goto(`${baseUrl}/en/contact`, { waitUntil: 'networkidle' });
  let contactPosts = 0;
  await page.route('**/*', async route => {
    if (route.request().method() === 'POST') { contactPosts++; await route.abort(); }
    else await route.continue();
  });
  await page.locator('.cp-type').first().click();
  assert.notEqual(await page.locator('#cp_topic').inputValue(), '', 'A contact topic should preselect the form subject.');
  await page.locator('.cp-submit[type="submit"]').click();
  await page.locator('.cp-error').first().waitFor();
  assert.equal(contactPosts, 0, 'An empty form must fail validation locally.');
  for (const width of [320, 390, 768]) {
    await page.setViewportSize({ width, height: 900 });
    assert(await page.locator('.cp-form').evaluate(el => [...el.querySelectorAll('div, p, span')].every(child => !child.clientWidth || child.scrollWidth <= child.clientWidth + 2)), 'Validation messages and counters must stay within the form.');
  }
  await page.unroute('**/*');

  for (const [route, width, selector, name] of [
    ['en', 1440, '.hp-hero', 'home-desktop'],
    ['en', 390, '.hp-hero', 'home-mobile'],
    ['en', 1024, '#platform', 'platform-tablet'],
    ['en', 1440, '#platform', 'platform-desktop'],
    ['en/solutions', 390, '.sp-hero', 'solutions-mobile'],
    ['en/pricing', 390, '.pr-tier-grid', 'pricing-mobile'],
  ]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto(`${baseUrl}/${route}`, { waitUntil: 'networkidle' });
    await page.evaluate(() => { document.querySelector('[data-theme-choice="dark"]').click(); });
    await page.locator(selector).screenshot({ path: `${output}/${name}.png`, style: selector.includes('hero') ? '' : '.mk-nav, .mk-nav * { visibility: hidden !important; }' });
  }
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`${baseUrl}/en`, { waitUntil: 'networkidle' });
  await page.locator('[data-theme-choice="light"]').first().click();
  await page.locator('.hp-hero').screenshot({ path: `${output}/home-light.png` });
  console.log(`PASS: ${report.length} route/theme/viewport checks; menu, pricing controls and sticky labels, FAQ, feature/customer anchors and local contact validation.`);
} finally {
  await browser.close();
}
