import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8017';
const all = JSON.parse(execFileSync('php', ['-r', '$r=[];foreach((require "config/localization.php")["supported_locales"] as $l){foreach(["home-page","resources-page","customers-page","marketing-shell"] as $g){$r[$l][$g]=(require "lang/$l/$g.php")["text"];}}echo json_encode($r,JSON_THROW_ON_ERROR);'], { encoding: 'utf8', maxBuffer: 10 * 1024 * 1024 }));
const locales = process.argv[3]?.split(',') ?? Object.keys(all);
const paths = process.argv[4]?.split(',') ?? ['', '/resources', '/customers', '/resources/about', '/resources/help-center', '/resources/downloads', '/resources/blog', '/resources/blog/uk-fitness-market-2026', '/resources/blog/member-retention-benchmark-2026', '/resources/blog/uk-gym-membership-prices-2026'];
const stripTokens = text => text.replace(/:(?:open|close)_\d+:/g, '');
const normalize = text => stripTokens(text).replace(/\s+/g, '').replace(/[’']/g, "'");
const output = 'storage/app/home-resources-translations-review';
await mkdir(output, { recursive: true });
const browser = await chromium.launch();
const errors = [];
const report = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    page.on('pageerror', error => errors.push(error.message));
    const visit = async (locale, path) => {
        const segment = locale.toLowerCase().replace('_', '-');
        const response = await page.goto(`${base}/${segment}${path}`, { waitUntil: 'domcontentloaded' });
        assert.equal(response.status(), 200, `${locale}${path}`);
        await page.locator(path ? 'main h1' : '.hp-home .hp-hero-copy').waitFor();
        if (!path) await page.waitForFunction(() => document.querySelector('.hp-benefits'));
        return page.evaluate(() => ({
            text: document.querySelector('main').innerText,
            title: document.querySelector('main h1').innerText,
            description: document.querySelector('meta[name="description"]').content,
            lang: document.documentElement.lang,
            dir: document.documentElement.dir,
            overflow: document.documentElement.scrollWidth > innerWidth + 1,
            footer: document.querySelector('.mk-footer-tagline')?.textContent,
        }));
    };
    const english = {};
    for (const path of paths) english[path] = await visit('en', path);
    for (const locale of locales) {
        for (const path of paths) {
            const actual = await visit(locale, path);
            assert.equal(actual.lang.toLowerCase(), locale.toLowerCase().replace('_', '-'));
            assert.equal(actual.dir, locale === 'ar' ? 'rtl' : 'ltr');
            assert.equal(actual.overflow, false, `${locale}${path}: desktop overflow`);
            const group = path === '/customers' ? 'customers-page' : path ? 'resources-page' : 'home-page';
            const source = all.en[group];
            const copy = all[locale][group];
            const candidates = Object.keys(source).filter(key => stripTokens(key).length > 25 && !/:[a-z]/i.test(stripTokens(key)) && normalize(english[path].text).includes(normalize(key)));
            const matched = candidates.filter(key => !candidates.some(other => other !== key && normalize(other).length > normalize(key).length && normalize(other).includes(normalize(key))));
            assert(matched.length >= (path.endsWith('/downloads') ? 2 : 4), `${path}: meaningful source coverage`);
            for (const key of matched) assert(normalize(actual.text).includes(normalize(copy[key])), `${locale}${path}: missing translated copy: ${key}`);
            if (locale !== 'en') {
                assert.notEqual(normalize(actual.title), normalize(english[path].title), `${locale}${path}: English heading`);
                assert.notEqual(actual.description, english[path].description, `${locale}${path}: English metadata`);
            }
            assert.equal(actual.footer, all[locale]['marketing-shell']['All-in-one gym management software.']);
            assert(!/:(?:open|close)_\d+:|ZX[QW]\d/i.test(actual.text), `${locale}${path}: leaked translation token`);
            report.push({ locale, path, checkedPhrases: matched.length });
        }
        console.log(`PASS ${locale}: ${paths.length} localized pages`);
    }
    let mobileCount = 0;
    for (const locale of ['ar', 'de', 'ja']) {
        await page.setViewportSize({ width: 390, height: 900 });
        for (const path of locale === 'ar' ? paths : ['','/resources/help-center']) {
            const actual = await visit(locale,path);
            assert.equal(actual.overflow,false,`${locale}${path}: mobile overflow`);
            mobileCount++;
            if (locale === 'ar') {
                await page.screenshot({ path: `${output}/ar-${path.replaceAll('/','-') || 'home'}-390.png`, fullPage:true });
                if (!path) await page.screenshot({ path: `${output}/ar-home-hero-390.png` });
            }
        }
    }
    await page.setViewportSize({ width:1440,height:1000 });
    for (const path of ['', '/resources/blog/uk-fitness-market-2026']) {
        await visit('ar',path);
        await page.screenshot({path:`${output}/ar-${path.replaceAll('/','-') || 'home'}-1440.png`,fullPage:true});
        if (!path) await page.screenshot({path:`${output}/ar-home-hero-1440.png`});
    }
    await visit('en','/resources/blog/uk-fitness-market-2026');
    const selector = page.locator('[data-language-navigation]').first();
    await Promise.all([page.waitForURL('**/ar/resources/blog/uk-fitness-market-2026'),selector.selectOption('ar')]);
    assert.equal(await page.locator('html').getAttribute('dir'),'rtl');
    const noJs = await browser.newPage({javaScriptEnabled:false});
    for (const path of ['', '/resources/blog/uk-fitness-market-2026']) {
        await noJs.goto(`${base}/ar${path}`,{waitUntil:'domcontentloaded'});
        assert.match(await noJs.locator('main').innerText(), /[\u0600-\u06ff]/);
        assert.equal(await noJs.locator('html').getAttribute('dir'),'rtl');
    }
    assert.deepEqual(errors,[]);
    await writeFile(`${output}/report.json`,JSON.stringify(report,null,2));
    console.log(`PASS ${report.length} localized pages, ${mobileCount} mobile layouts, Arabic language switch and no-JavaScript pages`);
} finally {
    await browser.close();
}
