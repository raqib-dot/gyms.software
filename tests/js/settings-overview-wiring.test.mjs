import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const pagePath = 'resources/js/settings-overview/index.jsx';
const cssPath = 'resources/css/settings-overview.css';
const componentsDir = 'resources/js/settings-overview/components';

assert.equal(existsSync(pagePath), true, 'Settings overview page module should exist');
assert.equal(existsSync(cssPath), true, 'Settings overview stylesheet should exist');

const page = read(pagePath);
const css = read(cssPath);
const api = read('resources/js/settings-overview/services/settingsOverviewApi.js');
const appJs = read('resources/js/app.js');
const blade = read('resources/views/settings/index.blade.php');
const routes = read('routes/web.php');
const health = read(`${componentsDir}/SystemHealthCard.jsx`);
const activity = read(`${componentsDir}/RecentActivityCard.jsx`);

// Mount wiring
assert.match(appJs, /settings-overview-root/, 'app.js should mount the settings overview page');
assert.match(appJs, /initSettingsOverview\(\)/, 'app.js should initialise the settings overview page');
assert.match(blade, /settings-overview-root/, 'Blade view should render the React mount node');
assert.match(blade, /settings-overview-props/, 'Blade view should embed the JSON payload');
assert.match(page, /settings-overview-props/, 'Page module should read the embedded payload');

// Real backend wiring — no invented endpoints.
assert.match(routes, /overviewHealthCheck/, 'Health check route should be registered');
assert.match(routes, /overviewRefreshCache/, 'Cache refresh route should be registered');
assert.match(routes, /overviewActivity/, 'Activity route should be registered');
assert.match(api, /X-CSRF-TOKEN/, 'Write requests should carry the CSRF token');
assert.match(page, /routes\.healthCheck/, 'Health check should use the payload route');
assert.match(page, /routes\.refreshCache/, 'Cache refresh should use the payload route');

// The cards render server data rather than hard-coded figures.
assert.doesNotMatch(health, /Healthy['"]\s*\}\s*\)/, 'Health statuses should come from the payload');
assert.match(health, /health\?\.checks/, 'Health card should read checks from the payload');
assert.match(activity, /rows\.length === 0/, 'Activity card should handle an empty log');

// Styling stays scoped and theme-aware.
assert.match(css, /\.settings-overview-react/, 'Stylesheet should scope styles to the page root');
assert.match(css, /html\.dark \.settings-overview-react/, 'Stylesheet should cover dark mode');
assert.match(css, /@container sov/, 'Layout should size against the page container, not the viewport');
