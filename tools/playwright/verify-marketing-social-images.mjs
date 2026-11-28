import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdir, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';
import { pages } from '../og/pages.mjs';
import { resourcePages } from '../og/resource-pages.mjs';

const baseUrl = (process.argv[2] ?? 'http://127.0.0.1:8013').replace(/\/$/, '');
const output = 'storage/app/marketing-social-images';
const resourceSlugs = new Set(resourcePages.map(page => page.slug));
const catalog = [...pages.filter(page => !resourceSlugs.has(page.slug)), ...resourcePages];
const browser = await chromium.launch({ headless: true });
const report = [];
try {
    const page = await browser.newPage();
    const imageHashes = new Set();
    for (const spec of catalog) {
        for (const locale of ['', '/en', '/fr']) {
            const response = await page.request.get(`${baseUrl}${locale}${spec.path}`);
            assert.equal(response.status(), 200, `${locale}${spec.path}`);
            const metadata = await page.evaluate(html => {
                const document = new DOMParser().parseFromString(html, 'text/html');
                const content = selector => document.querySelector(selector)?.getAttribute('content');
                return {
                    image: content('meta[property="og:image"]'),
                    twitter: content('meta[name="twitter:image"]'),
                    secure: content('meta[property="og:image:secure_url"]'),
                    type: content('meta[property="og:image:type"]'),
                    width: content('meta[property="og:image:width"]'),
                    height: content('meta[property="og:image:height"]'),
                    alt: content('meta[property="og:image:alt"]'),
                    twitterAlt: content('meta[name="twitter:image:alt"]'),
                    count: document.querySelectorAll('meta[property="og:image"]').length,
                };
            }, await response.text());
            const url = new URL(metadata.image);
            assert.equal(url.pathname, `/images/og/${spec.slug}.jpg`);
            assert(url.searchParams.get('v'), 'Missing asset version');
            assert.equal(metadata.image, metadata.twitter);
            assert.equal(metadata.secure, metadata.image.replace(/^http:/, 'https:'));
            assert.equal(metadata.type, 'image/jpeg');
            assert.equal(metadata.width, '1200');
            assert.equal(metadata.height, '630');
            assert(metadata.alt?.trim());
            if (spec.alt) assert.equal(metadata.alt, spec.alt, `${locale}${spec.path}: image description`);
            assert.equal(metadata.alt, metadata.twitterAlt);
            assert.equal(metadata.count, 1);
            report.push({ path: `${locale}${spec.path}`, image: metadata.image });
        }
        const image = await page.request.get(report.at(-1).image);
        assert.equal(image.status(), 200, spec.slug);
        assert(image.headers()['content-type'].startsWith('image/jpeg'));
        const buffer = await image.body();
        assert(buffer.length < 500_000, `${spec.slug}: oversized image`);
        imageHashes.add(createHash('sha256').update(buffer).digest('hex'));
        const dimensions = await page.evaluate(async data => {
            const image = new Image();
            image.src = data;
            await image.decode();
            return [image.naturalWidth, image.naturalHeight];
        }, `data:image/jpeg;base64,${buffer.toString('base64')}`);
        assert.deepEqual(dimensions, [1200, 630], spec.slug);
    }
    assert.equal(imageHashes.size, catalog.length, 'Pages should have distinct artwork');
    await mkdir(output, { recursive: true });
    await writeFile(`${output}/verification.json`, JSON.stringify(report, null, 2));
    console.log(`Verified ${report.length} server-rendered pages, ${imageHashes.size} distinct 1200×630 JPEGs, matching OG/Twitter metadata, alt text, cache versions and image responses.`);
} finally {
    await browser.close();
}
