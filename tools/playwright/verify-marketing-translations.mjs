import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';
import { pages as allPages } from '../og/pages.mjs';

const baseUrl = (process.argv[2] ?? 'http://127.0.0.1:8013').replace(/\/$/, '');
const supported = ['en', 'es', 'pt_BR', 'fr', 'de', 'it', 'nl', 'ja', 'ko', 'zh_CN', 'zh_TW', 'hi', 'th', 'vi', 'id', 'ms'];
const locales = process.argv[3]?.split(',') ?? supported;
const pages = allPages.filter(page => !['home', 'resources'].includes(page.slug));
const output = 'storage/app/marketing-translations/verification';
const catalogs = JSON.parse(execFileSync('php', ['-r', '$out=[];foreach(glob("lang/*/*.php") as $f){$n=basename($f,".php");if(str_ends_with($n,"-feature")||str_ends_with($n,"-solutions")||in_array($n,["features-index","marketing-ui","marketing-shell","pricing-page","marketing-waitlist"]))$out[basename(dirname($f))][$n]=require $f;}echo json_encode($out,JSON_THROW_ON_ERROR);'], { encoding: 'utf8', maxBuffer: 30 * 1024 * 1024 }));
const namespaces = {
    'solutions-gyms': 'gym-solutions', 'solutions-fitness': 'fitness-solutions',
    'solutions-personal-training': 'personal-training-solutions',
};
const namespace = page => namespaces[page.slug] ?? (page.slug.startsWith('features-')
    ? `${page.slug.slice(9)}-feature` : `${page.slug.slice(10)}-solutions`);
const normalize = text => text.replace(/\s+/g, ' ').trim();
const descriptionMatches = (actual, expected) => {
    const parts = expected.split(':price');
    return parts.length === 1 ? actual === expected
        : actual.startsWith(parts[0]) && actual.endsWith(parts[1]) && !actual.includes(':price');
};
const browser = await chromium.launch({ headless: true });
const report = { pages: [], mobile: [], noScript: [], errors: [] };

try {
    await mkdir(output, { recursive: true });
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await context.newPage();
    let runtimeErrors = [];
    page.on('pageerror', error => runtimeErrors.push(error.message));
    for (const locale of locales) {
        assert(supported.includes(locale), `Unsupported locale: ${locale}`);
        const catalog = catalogs[locale];
        assert.equal(Object.keys(catalog ?? {}).length, 23, `${locale}: install all catalogs before verification`);
        const englishUi = Object.entries(catalogs.en['marketing-ui']).filter(([key]) => key.length >= 20 && catalog['marketing-ui'][key] !== key).map(([key]) => normalize(key));
        for (const spec of pages) {
            runtimeErrors = [];
            const path = `/${locale.replace('_', '-').toLowerCase()}${spec.path}`;
            try {
                const response = await page.goto(`${baseUrl}${path}`, { waitUntil: 'domcontentloaded' });
                assert.equal(response.status(), 200, path);
                const contentSelector = spec.slug === 'pricing' ? 'main' : '[id^="marketing-"][id$="-root"]:not([hidden])';
                await page.locator(`${contentSelector} h1`).waitFor({ state: 'visible', timeout: 15000 });
                const actual = await page.evaluate(({ contentSelector, englishUi }) => {
                    const root = document.querySelector(contentSelector);
                    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
                    const leaks = [];
                    while (walker.nextNode()) {
                        const value = walker.currentNode.textContent.replace(/\s+/g, ' ').trim();
                        if (englishUi.includes(value)) leaks.push(value);
                    }
                    return {
                        heading: root.querySelector('h1').textContent,
                        text: root.textContent,
                        lang: document.documentElement.lang,
                        description: document.querySelector('meta[name="description"]')?.content,
                        canonical: document.querySelector('link[rel="canonical"]')?.href,
                        image: document.querySelector('meta[property="og:image"]')?.content,
                        ogDescription: document.querySelector('meta[property="og:description"]')?.content,
                        navigation: [...document.querySelectorAll('.mk-nav-links > a, .mk-nav-links > details > summary')].map(node => node.textContent.trim()),
                        footer: document.querySelector('.mk-footer-tagline')?.textContent,
                        catalog: JSON.parse(document.getElementById('marketing-ui-translations').textContent),
                        leaks: [...new Set(leaks)],
                        anchors: [...root.querySelectorAll('.sp-pill')].map(link => [link.hash, !!document.getElementById(link.hash.slice(1))]),
                    };
                }, { contentSelector, englishUi });
                let heading, description;
                if (spec.slug === 'pricing') {
                    heading = catalog['pricing-page'].hero_heading;
                    description = catalog['pricing-page'].meta.description;
                } else if (spec.slug === 'solutions') {
                    heading = `${catalog['marketing-ui']['Software solutions for']} ${catalog['marketing-ui']['every fitness business.']}`;
                    description = catalog['marketing-shell'].text['Tailored gyms.software solutions for gyms, fitness studios, yoga, Pilates, PT studios, cycling, boxing, martial arts and wellness businesses.'];
                }
                else {
                    const copy = catalog[spec.slug === 'features' ? 'features-index' : namespace(spec)];
                    heading = `${copy.hero.title} ${copy.hero.highlight}`;
                    description = spec.slug === 'features' ? copy.meta.description : copy.description;
                    assert(normalize(actual.text).includes(normalize(copy.hero.body)), `${path}: hero body`);
                    for (const section of copy.sections ?? []) {
                        assert(normalize(actual.text).includes(normalize(section.title)), `${path}: section ${section.id}`);
                    }
                }
                // Explicit line breaks can join adjacent heading fragments without a space.
                const compact = text => normalize(text).replace(/\s/g, '');
                assert.equal(compact(actual.heading), compact(heading), `${path}: translated heading`);
                assert.equal(actual.lang, locale.replace('_', '-'), path);
                assert.equal(new URL(actual.canonical).pathname, path);
                assert.equal(new URL(actual.image).pathname, `/images/og/${spec.slug}.jpg`);
                assert.equal(actual.catalog.Close, catalog['marketing-waitlist'].text.Close, `${path}: dialog catalog`);
                assert(descriptionMatches(actual.description, description), `${path}: translated SEO description`);
                assert.equal(actual.ogDescription, actual.description, `${path}: OG description`);
                assert.deepEqual(actual.navigation, ['HOME', 'SOLUTIONS', 'PLATFORM', 'PRICING', 'RESOURCES'].map(key => catalog['marketing-shell'].text[key]), `${path}: translated navigation`);
                assert.equal(actual.footer, catalog['marketing-shell'].text['All-in-one gym management software.'], `${path}: translated footer`);
                assert.deepEqual(actual.leaks, [], `${path}: untranslated preview text`);
                assert(actual.anchors.every(([, exists]) => exists), `${path}: solution anchors`);
                assert.deepEqual(runtimeErrors, [], `${path}: runtime errors`);
                report.pages.push({ path, heading: actual.heading });
            } catch (error) {
                report.errors.push({ path, error: error.message });
                console.error(`${path}: ${error.message}`);
            }
        }
        console.log(`${locale}: ${pages.length} rendered pages checked.`);
    }
    for (const locale of locales) {
        await page.setViewportSize({ width: 390, height: 844 });
        for (const path of ['/features', '/solutions', '/pricing', '/features/multi-location']) {
            await page.goto(`${baseUrl}/${locale.replace('_', '-').toLowerCase()}${path}`, { waitUntil: 'networkidle' });
            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
            if (overflow > 1) report.errors.push({ path: `${locale}${path}`, error: `Mobile overflow ${overflow}px` });
            report.mobile.push(`${locale}${path}`);
        }
    }
    const noScriptContext = await browser.newContext({ javaScriptEnabled: false });
    const noScriptPage = await noScriptContext.newPage();
    for (const locale of locales.filter(locale => ['de', 'ja', 'ms'].includes(locale))) {
        for (const spec of pages.filter(spec => ['features', 'features-multi-location', 'solutions-gyms'].includes(spec.slug))) {
            const path = `/${locale}${spec.path}`;
            await noScriptPage.goto(`${baseUrl}${path}`, { waitUntil: 'domcontentloaded' });
            const copy = catalogs[locale][spec.slug === 'features' ? 'features-index' : namespace(spec)];
            const text = normalize(await noScriptPage.locator('main').innerText());
            assert(text.includes(normalize(copy.hero.title)), `${path}: no-JavaScript heading`);
            assert(text.includes(normalize(copy.hero.body)), `${path}: no-JavaScript body`);
            report.noScript.push(path);
        }
    }
    await noScriptContext.close();
    assert.deepEqual(report.errors, [], `${report.errors.length} localization failures`);
    console.log(`PASS: ${report.pages.length} rendered pages, ${report.mobile.length} mobile layouts and ${report.noScript.length} no-JavaScript fallbacks.`);
} catch (error) {
    if (report.errors.length === 0) report.errors.push({ error: error.message });
    throw error;
} finally {
    await writeFile(`${output}/report-${locales.join('-')}.json`, JSON.stringify(report, null, 2));
    await browser.close();
}
