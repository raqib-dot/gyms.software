import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const modal = readFileSync('resources/js/admin-shared/MagicSsoModal.jsx', 'utf8');
const gymsPage = readFileSync('resources/js/admin-gyms/index.jsx', 'utf8');
const viewPage = readFileSync('resources/js/admin-gym-view/index.jsx', 'utf8');
const modalCss = readFileSync('resources/css/admin-magic-sso-modal.css', 'utf8');
const newGymsPage = readFileSync('resources/js/admin-new-gyms/index.jsx', 'utf8');
const api = readFileSync('resources/js/admin-gyms/services/adminGymsApi.js', 'utf8');

assert.match(modal, /function MagicSsoModal/, 'Shared MagicSsoModal component should exist');
assert.match(modal, /role="dialog"/, 'Magic SSO modal should render as an accessible dialog');
assert.match(modal, /aria-modal="true"/, 'Magic SSO modal should mark the background inert for assistive tech');
assert.match(modal, /Continue to Gym/, 'Modal should include the primary continue action');
assert.match(modal, /Open in New Tab/, 'Modal should include a secondary new-tab action');
assert.match(modal, /Copy URL/, 'Modal should expose a copy URL action');
assert.match(modal, /Security Check/, 'Modal should include the security assurance block from the mockup');
assert.match(modal, /window\.location\.assign/, 'Primary continue action should use the signed SSO URL');
assert.match(modal, /window\.open/, 'Secondary action should open the signed SSO URL in a new tab');
assert.match(modal, /navigator\.clipboard\.writeText/, 'Copy action should use the Clipboard API when available');

assert.match(gymsPage, /MagicSsoModal/, 'All Gyms page should mount the shared Magic SSO modal');
assert.match(gymsPage, /preventDefault\(\)/, 'All Gyms SSO click should be intercepted before navigation');
assert.match(gymsPage, /openMagicSso\(gym/, 'All Gyms row SSO action should open the modal for that gym');
assert.match(viewPage, /MagicSsoModal/, 'View Gym page should mount the shared Magic SSO modal');
assert.match(viewPage, /openMagicSso/, 'View Gym page Magic Login buttons should open the modal');

// The signed links in the page payloads last ten minutes; the modal must not depend on them.
assert.match(api, /magicSsoGenerationUrl = \(url\) => String\(url \|\| ''\)\.split\('\?'\)\[0\]/, 'Magic SSO generation should drop the page-load signature from the URL');
assert.match(api, /requestJson\(generationUrl, \{ method: 'POST' \}\)/, 'Magic SSO generation should POST so it works after the signed link expires');
assert.match(newGymsPage, /MagicSsoModal/, 'New Gyms page should mount the shared Magic SSO modal');
assert.equal((newGymsPage.match(/onClick=\{\(event\) => openMagicSso\(event, gym\)\}/g) || []).length, 2, 'Both New Gyms Magic SSO links should open the modal instead of following the signed link');

assert.match(modalCss, /\.amsso-backdrop/, 'Modal stylesheet should include the blurred overlay backdrop');
assert.match(modalCss, /\.amsso-modal/, 'Modal stylesheet should style the dialog panel');
assert.match(modalCss, /html\.dark\s+\.amsso-modal/, 'Modal stylesheet should include dark mode dialog styling');
