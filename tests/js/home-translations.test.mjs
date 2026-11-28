import assert from 'node:assert/strict';
import test from 'node:test';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { readFileSync, existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { parse } from '@babel/parser';
import { transformSync } from 'esbuild';
import { execFileSync } from 'node:child_process';

// Transpile representative JSX fixtures in memory; no application bundle or files are produced.
const modules = new Map();
function previewModule(url) {
    if (modules.has(url.href)) return modules.get(url.href);
    let source = readFileSync(url, 'utf8');
    const imports = parse(source, { sourceType: 'module', plugins: ['jsx'] }).program.body.filter(node => node.type === 'ImportDeclaration');
    for (const node of imports.reverse()) {
        const specifier = node.source.value;
        let target;
        if (specifier.startsWith('.')) {
            const base = fileURLToPath(new URL(specifier, url));
            const filename = [base, `${base}.js`, `${base}.jsx`].find(existsSync);
            assert(filename, `Resolve ${specifier} from ${url}`);
            const resolved = pathToFileURL(filename);
            target = filename.endsWith('.jsx') ? previewModule(resolved) : resolved.href;
        } else {
            target = pathToFileURL(createRequire(url).resolve(specifier)).href;
        }
        source = source.slice(0, node.source.start) + JSON.stringify(target) + source.slice(node.source.end);
    }
    const code = transformSync(source, { loader: 'jsx', format: 'esm', jsx: 'transform' }).code;
    const result = `data:text/javascript;base64,${Buffer.from(code).toString('base64')}`;
    modules.set(url.href, result);
    return result;
}

const payload = {
    hero: { title: 'Localized hero', highlight: 'Localized highlight' },
    urls: { home: '/fr', signup: '/register', contact: '/fr/contact', features: '/fr/features', pricing: '/fr/plans' },
    images: { logo: '/logo.png', dashboard: '/dashboard.png', owner: '/owner.jpg' },
    signup: { open: true }, footerGroups: [], partners: [{ name: 'Stripe', src: '/stripe.svg' }],
    trialDescription: 'Localized trial terms', year: 2026,
    packages: [{ id: 'gym', name: 'Owner plan', description: 'Custom owner description', price: '49', priceLabel: '£49', symbol: '£', signupUrl: '/register?package=gym', ctaLabel: 'Localized plan CTA', featured: true, yearly: { price: '39.20', priceLabel: '£39.20', totalLabel: '£470.40', savingsPercent: 20 }, features: [{ label: 'Localized members', value: 'Localized limit' }] }],
};

test('home renders translated headings, preview copy and accessibility labels without changing identifiers or prices', async () => {
    const text = ['All-in-one gym management software', 'Everything in one system', 'Owner Dashboard', 'Monthly', 'Most popular', 'Feature breakdown', 'New Members', 'Active', 'View', 'Today’s Schedule', 'Strength', 'Members', 'View full-size dashboard', 'Illustrative revenue growth chart', 'All rights reserved.'];
    const catalog = Object.fromEntries(text.map(key => [key, `LOCALIZED ${key}`]));
    catalog['Save :percent%'] = 'LOCALIZED :percent% SAVED';
    catalog[':price per month'] = 'LOCALIZED :price MONTHLY';
    catalog[':count Check-ins today'] = 'LOCALIZED CHECKINS :count';
    const node = { textContent: JSON.stringify(catalog) };
    globalThis.document = { getElementById: id => id === 'marketing-ui-translations' ? node : null };
    try {
        const { default: HomePage } = await import(previewModule(new URL('../../resources/js/marketing-home/HomePage.jsx', import.meta.url)));
        const html = renderToStaticMarkup(createElement(HomePage, { payload }));
        for (const key of text) assert(html.includes(`LOCALIZED ${key}`), `Untranslated home text: ${key}`);
        assert.match(html, /LOCALIZED 20% SAVED/);
        assert.match(html, /aria-label="LOCALIZED £49 MONTHLY"/);
        assert.match(html, /LOCALIZED CHECKINS 70/);
        for (const value of ['id="pricing-preview"', 'value="monthly"', 'value="yearly"', 'href="\/register\?package=gym"', 'Owner plan', 'Custom owner description', '£68,420', 'Stripe']) assert(html.includes(value.replaceAll('\\', '')), value);
        assert.match(html, /hp-status hp-status-green/);
        // A demo is booked through the contact page, never the paid signup.
        assert.match(html, /<a class="hp-button hp-button-white" href="\/fr\/contact">Book live demo<\/a>/);
        assert(!html.includes('href="/register"'), 'Nothing links to the bare signup page');
    } finally {
        delete globalThis.document;
    }
});

test('all rendered home copy and accessibility labels come from catalogs or preserved application values', async () => {
    const source = JSON.parse(execFileSync('php', ['-r', 'echo json_encode(array_replace((require "lang/en/marketing-shell.php")["text"], (require "lang/en/marketing-waitlist.php")["text"], (require "lang/en/home-page.php")["text"]), JSON_THROW_ON_ERROR);'], { encoding: 'utf8' }));
    const node = { textContent: JSON.stringify(Object.fromEntries(Object.keys(source).map(key => [key, `LOCALIZED ${key}`]))) };
    globalThis.document = { getElementById: id => id === 'marketing-ui-translations' ? node : null };
    try {
        const { default: HomePage } = await import(previewModule(new URL('../../resources/js/marketing-home/HomePage.jsx', import.meta.url)));
        const html = renderToStaticMarkup(createElement(HomePage, { payload: {
            ...payload,
            footerGroups: [{ title: 'Company', links: [{ label: 'Privacy Policy', href: '/fr/privacy' }] }],
        } }));
        const preserved = new Set(['gym', 'JD', 'Hyrox', 'Owner plan', 'Custom owner description', 'Gyms Software', 'Stripe']);
        for (const [, raw] of html.matchAll(/>([^<>]+)</g)) {
            const text = raw.trim();
            if (!text || /^(?:LOCALIZED |Localized )/.test(text) || preserved.has(text) || /^© 2026 Gyms Software$/.test(text)) continue;
            assert.match(text, /^[\d\s.,£$€%↑·›⌄/]+$/u, `Untranslated visible home copy: ${text}`);
        }
        for (const [, label] of html.matchAll(/(?:aria-label|alt)="([^"]*)"/g)) {
            assert(label.startsWith('LOCALIZED ') || preserved.has(label), `Untranslated accessible home copy: ${label}`);
        }
        assert.match(html, /href="\/fr\/privacy">LOCALIZED Privacy Policy/);
        assert.doesNotMatch(html, />LOCALIZED (?:Owner plan|Custom owner description|Stripe|Hyrox)</);
    } finally {
        delete globalThis.document;
    }
});
