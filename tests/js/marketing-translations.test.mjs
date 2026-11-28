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
import { t } from '../../resources/js/marketing-i18n/translate.js';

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

test('marketing translations load only when the catalog becomes available', () => {
    let script = null;
    globalThis.document = { getElementById: id => id === 'marketing-ui-translations' ? script : null };
    assert.equal(t('Book a demo'), 'Book a demo');
    script = { textContent: JSON.stringify({ 'Book a demo': 'Réserver une démo', Active: 'Actif', 'Draft message to :name': 'Écrire à :name' }) };
    assert.equal(t('Book a demo'), 'Réserver une démo');
    assert.equal(t('Unknown text'), 'Unknown text');
    assert.equal(t(' Active '), ' Actif ');
    assert.equal(t('Draft message to :name', { name: 'Emma Wilson' }), 'Écrire à Emma Wilson');
    const icon = createElement('svg');
    const handler = () => {};
    assert.deepEqual(t(['Active', 14, null, false, icon, handler, ['Book a demo']]), ['Actif', 14, null, false, icon, handler, ['Réserver une démo']]);
    assert.equal(t(icon), icon);
    delete globalThis.document;
});

test('preview labels translate while filter values, prices and names remain intact', async () => {
    const catalog = {
        Active: 'Actif', Inactive: 'Inactif', 'All plans': 'Tous les forfaits',
        'Membership plans': 'Forfaits d’adhésion', Standard: 'Standard FR', Premium: 'Premium FR',
        'No visit in 30+ days': 'Aucune visite depuis 30 jours',
    };
    globalThis.document = { getElementById: () => ({ textContent: JSON.stringify(catalog) }) };
    const { PlansPreview } = await import(previewModule(new URL('../../resources/js/marketing-feature-membership-management/MembershipPreviews.jsx', import.meta.url)));
    const { InactiveMembersPreview } = await import(previewModule(new URL('../../resources/js/marketing-feature-member-crm/CrmEngagementPreviews.jsx', import.meta.url)));
    const plans = renderToStaticMarkup(createElement(PlansPreview, { contactUrl: '/contact' }));
    assert.match(plans, /Forfaits d’adhésion/);
    assert.match(plans, /aria-pressed="true"[^>]*>Tous les forfaits/);
    assert.match(plans, /Actif/);
    assert.match(plans, /£79\.00/);
    assert.equal((plans.match(/<tr>/g) ?? []).length, 8);
    const members = renderToStaticMarkup(createElement(InactiveMembersPreview));
    assert.match(members, /value="Standard">Standard FR<\/option>/);
    assert.match(members, /value="Premium">Premium FR<\/option>/);
    assert.match(members, /value="30" selected="">Aucune visite depuis 30 jours/);
    assert.match(members, /Mark Stevens/);
    delete globalThis.document;
});

test('message previews translate complete templates before editing', async () => {
    const source = 'Hi :name,\n\nJust checking in! We haven’t seen you at the gym for a little while and we’d love to welcome you back. Let us know if you need anything.\n\n– The IronWorks Team';
    const node = { textContent: JSON.stringify({ [source]: 'Bonjour :name, nous espérons vous revoir bientôt.' }) };
    globalThis.document = { getElementById: () => node };
    const { MessagePreview } = await import(previewModule(new URL('../../resources/js/marketing-feature-member-crm/CrmEngagementPreviews.jsx', import.meta.url)));
    const html = renderToStaticMarkup(createElement(MessagePreview, { recipient: 'Emma Wilson' }));
    assert.match(html, /<textarea[^>]*>Bonjour Emma, nous espérons vous revoir bientôt\.<\/textarea>/);
    assert.match(html, /value="checkin" selected=""/);
    delete globalThis.document;
});

test('solution headings use complete phrases while anchors retain their identifiers', async () => {
    globalThis.document = { getElementById: () => ({ textContent: JSON.stringify({
        gym: 'Studio', 'solution-:id': 'loesung-:id',
        'Software solutions for': 'ソフトウェアソリューションで支える',
        'every fitness business.': 'あらゆるフィットネス事業。',
    }) }) };
    const { default: SolutionsPage } = await import(previewModule(new URL('../../resources/js/marketing-solutions-index/SolutionsPage.jsx', import.meta.url)));
    const html = renderToStaticMarkup(createElement(SolutionsPage, { payload: {
        signup: { open: true, url: '/register' }, contactUrl: '/contact',
        solutions: [{ id: 'gym', title: 'Fitnessstudio', tagline: 'Mitglieder verwalten', url: '/de/solutions/gyms', image: '/gym.jpg', imageAlt: 'Fitnessstudio' }],
    } }));
    assert.match(html, /href="#solution-gym"/);
    assert.match(html, /id="solution-gym"/);
    assert.doesNotMatch(html, /loesung-|solution-Studio/);
    assert.match(html, /<h1[^>]*>ソフトウェアソリューションで支える<br\/><span>あらゆるフィットネス事業。<\/span><\/h1>/);
    delete globalThis.document;
});

test('missing or malformed catalogs preserve readable text and interpolate safely', () => {
    globalThis.document = { getElementById: () => ({ textContent: '{' }) };
    assert.equal(t('Draft message to :name', { name: '<Emma>' }), 'Draft message to <Emma>');
    delete globalThis.document;
    assert.equal(t('Draft message to :name', { name: 'Emma' }), 'Draft message to Emma');
});

test('contact page renders translated text and labels with stable topic identifiers and user data', async () => {
    const source = JSON.parse(execFileSync('php', ['-r', 'echo json_encode((require "lang/en/contact-page.php")["text"], JSON_THROW_ON_ERROR);'], { encoding: 'utf8' }));
    const catalog = Object.fromEntries(Object.keys(source).map(key => [key, `TRANSLATED ${key}`]));
    const node = { textContent: JSON.stringify(catalog) };
    globalThis.document = { getElementById: () => node };
    const { default: ContactPage } = await import(previewModule(new URL('../../resources/js/contact-page/ContactPage.jsx', import.meta.url)));
    const html = renderToStaticMarkup(createElement(ContactPage, { payload: {
        contactEmail: 'hello@example.test',
        officeLines: ['London, United Kingdom', 'Remote-first team'],
        topics: [{ value: 'sales', label: 'Sales enquiries' }, { value: 'partnerships', label: 'Partnerships' }],
        urls: { support: '/gym/login', resources: '/fr/resources' },
    } }));
    for (const text of ['Contact us', 'We’re here', 'to help.', 'Straight answers', 'First name', 'Your first name', 'Subject', 'Send message', 'Your enquiry', 'Sales enquiries', 'Office', 'Explore the platform', 'London, UK']) {
        assert(html.includes(`TRANSLATED ${text}`), `Contact translation: ${text}`);
    }
    assert.match(html, /value="sales">TRANSLATED Sales enquiries<\/option>/);
    assert.match(html, /value="partnerships">TRANSLATED Partnerships<\/option>/);
    assert.match(html, /href="mailto:hello@example.test"/);
    assert.match(html, /href="\/fr\/resources"/);
    assert.doesNotMatch(html, /TRANSLATED hello@example.test/);
    delete globalThis.document;
});
