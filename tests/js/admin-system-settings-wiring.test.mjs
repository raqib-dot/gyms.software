import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const pagePath = 'resources/js/admin-system-settings/index.jsx';
const cssPath = 'resources/css/admin-system-settings.css';
const componentsDir = 'resources/js/admin-system-settings/components';

assert.equal(existsSync(pagePath), true, 'System settings page module should exist');
assert.equal(existsSync(cssPath), true, 'System settings stylesheet should exist');

const page = read(pagePath);
const css = read(cssPath);
const api = read('resources/js/admin-system-settings/services/systemSettingsApi.js');
const appJs = read('resources/js/app.js');
const blade = read('resources/views/admin/settings/index.blade.php');
const routes = read('routes/web.php');
const runtimeCard = read(`${componentsDir}/RuntimeBehaviorCard.jsx`);
const dangerCard = read(`${componentsDir}/DangerZoneCard.jsx`);
const healthCard = read(`${componentsDir}/HealthStatusCard.jsx`);
const tabs = read(`${componentsDir}/SettingsTabs.jsx`);
const modal = read(`${componentsDir}/ConfirmationModal.jsx`);

// Mount wiring
assert.match(appJs, /admin-system-settings-root/, 'app.js should mount the system settings page');
assert.match(appJs, /initAdminSystemSettings\(\)/, 'app.js should initialise the system settings page');
assert.match(blade, /admin-system-settings-root/, 'Blade view should render the React mount node');
assert.match(blade, /admin-system-settings-props/, 'Blade view should embed the JSON payload');

// Real backend wiring — no invented endpoints, session/CSRF via the shared helper.
assert.match(api, /from '\.\.\/\.\.\/admin-gyms\/services\/adminGymsApi\.js'/, 'API service should reuse the shared admin request helper');
assert.match(routes, /settings\.system\.update|system\.update/, 'System settings save route should be registered');
assert.match(routes, /system\/maintenance/, 'Maintenance mode route should be registered');
assert.match(routes, /system\/health-check/, 'Health check route should be registered');
assert.match(routes, /system\/cache\/clear/, 'Cache clear route should be registered');
assert.match(routes, /system\/migrations\/run/, 'Migrations route should be registered');
assert.match(routes, /system\/queue-status/, 'Queue status route should be registered');
assert.match(routes, /system\/events/, 'System events route should be registered');

// Backend field names preserved
for (const backendKey of [
    'app_name',
    'debug_mode',
    'localization_ip_country_enabled',
    'localization_accept_language_enabled',
    'localization_country_locale_map_json',
    'confirm_text',
]) {
    assert.match(page + api, new RegExp(backendKey), `Page should keep the backend field name ${backendKey}`);
}

// Form behaviour
assert.match(page, /const isDirty/, 'Page should track dirty state');
assert.match(page, /beforeunload/, 'Page should warn before leaving with unsaved changes');
assert.match(page, /validateSettingsForm/, 'Page should validate the settings form before submitting');
assert.match(page, /must be valid JSON/, 'Country map JSON should be validated client-side');
assert.doesNotMatch(page, /window\.confirm\(/, 'Page should not use window.confirm for destructive actions');
assert.doesNotMatch(page, /console\.log|console\.debug/, 'Page should not ship debug logging');
assert.doesNotMatch(page, /alert\(/, 'Quick actions must call real endpoints, not alert placeholders');

// Maintenance mode confirmation flow
assert.match(page, /maintenance-on/, 'Enabling maintenance mode should go through a confirmation modal');
assert.match(page, /maintenance-off/, 'Disabling maintenance mode should also confirm');
assert.match(runtimeCard, /Maintenance Mode/, 'Runtime card should include the Maintenance Mode toggle');
assert.match(runtimeCard, /Debug Mode/, 'Runtime card should keep the Debug Mode toggle');
assert.match(runtimeCard, /Visitor Locale Detection/, 'Runtime card should keep locale detection');
assert.match(runtimeCard, /Accept-Language Fallback/, 'Runtime card should keep the Accept-Language fallback');
assert.match(runtimeCard, /Country to Locale Map/, 'Runtime card should keep the country-to-locale JSON editor');

// Danger zone
assert.match(dangerCard, /purgeText === 'PURGE'/, 'Purge button must stay disabled until PURGE is typed');
assert.match(page, /type: 'purge'/, 'Purge must open a second confirmation modal');

// Health checks are real, not faked
assert.match(healthCard, /Run Health Check/, 'Health card should expose the run button');
assert.match(page, /runHealthCheck\(routes\.healthCheck\)/, 'Health check must call the real backend endpoint');
assert.doesNotMatch(page, /setTimeout\([^)]*healthy/i, 'Health results must not come from fake timers');

// Tabs are real navigation
assert.match(tabs, /aria-current/, 'Active tab should be announced with aria-current');
assert.match(tabs, /routes\.settingsIndex/, 'Tabs should navigate through the real settings index route');

// Accessible modal
assert.match(modal, /aria-modal="true"/, 'Confirmation modal should be a real dialog');
assert.match(modal, /Escape/, 'Confirmation modal should close on Escape');
assert.match(modal, /restoreFocusRef/, 'Confirmation modal should restore focus on close');

// --- Security tab ---
const securityDir = 'resources/js/admin-system-settings/components/security';
const securityTab = read(`${securityDir}/SecurityTab.jsx`);
const securityApi = read('resources/js/admin-system-settings/services/securityApi.js');
const securityCards = read(`${securityDir}/SecuritySettingsCards.jsx`);
const securityActions = read(`${securityDir}/SecurityActions.jsx`);
const securityRail = read(`${securityDir}/SecurityRail.jsx`);
const securityPrimitives = read(`${securityDir}/securityPrimitives.jsx`);

assert.match(routes, /security\/lockdown/, 'Lockdown route should be registered');
assert.match(routes, /security\/revoke-sessions/, 'Revoke sessions route should be registered');
assert.match(routes, /security\/scan/, 'Security scan route should be registered');
assert.match(securityApi, /from '\.\.\/\.\.\/admin-gyms\/services\/adminGymsApi\.js'/, 'Security API should reuse the shared request helper');

// Real backend field names survive in the security form
for (const key of [
    'two_factor_enforce',
    'recovery_codes_enabled',
    'single_session',
    'idle_timeout_minutes',
    'login_max_attempts',
    'login_lockout_minutes',
    'password_min_length',
    'password_uncompromised',
    'api_rate_limit_per_minute',
    'audit_retention_days',
    'alerts_webhook_url',
    'ip_allowlist',
]) {
    assert.match(securityTab, new RegExp(key), `Security tab should keep the backend field name ${key}`);
}

// Dirty state + save bar + validation
assert.match(securityTab, /const isDirty/, 'Security tab should track dirty state');
assert.match(securityTab, /beforeunload/, 'Security tab should warn before leaving with unsaved changes');
assert.match(securityTab, /Save Security Settings/, 'Save bar should use the expected label');
assert.match(securityTab, /Discard Changes/, 'Save bar should include discard');
assert.match(securityTab, /validateSecurityForm/, 'Security tab should validate before submitting');
assert.match(securityTab, /not a valid IP address or CIDR range/, 'Allowlist should be validated client-side');
assert.doesNotMatch(securityTab, /window\.confirm\(/, 'Security tab should not use window.confirm');
assert.doesNotMatch(securityTab + securityActions + securityRail, /console\.log|console\.debug/, 'Security tab should not ship debug logging');
assert.doesNotMatch(securityTab, /setTimeout\([^)]*scan/i, 'Scan results must not come from fake timers');

// Confirmation flows
assert.match(securityTab, /lockdownPhrase/, 'Lockdown must require the typed phrase');
assert.match(securityTab, /confirmDisabled=\{modal\?\.type === 'lockdown-on'/, 'Lockdown confirm stays disabled until the phrase matches');
assert.match(securityTab, /revoke-sessions/, 'Revoke sessions must go through a modal');
assert.match(securityTab, /maintenance-on/, 'Maintenance mode must confirm before enabling');
assert.match(securityTab, /read-only-on/, 'Read-only mode must confirm before enabling');

// Honest states — locked/env-managed/unavailable primitives exist and are used
assert.match(securityPrimitives, /function LockedRow/, 'LockedRow primitive should exist');
assert.match(securityPrimitives, /function UnavailableRow/, 'UnavailableRow primitive should exist');
assert.match(securityCards, /UnavailableRow[\s\S]*password_expiry/, 'Password expiry should render as unavailable, not a fake input');
assert.match(read(`${securityDir}/NetworkProtectionCard.jsx`), /LockedRow[\s\S]*csrf/, 'CSRF should render as a locked state');

// Rail: gauge + empty states
assert.match(securityRail, /Not yet assessed/, 'Health card needs the no-scan empty state');
assert.match(securityRail, /strokeDasharray/, 'Health card should render an SVG gauge');
assert.match(securityRail, /not_assessed/, 'Compliance must support the not-assessed state');
assert.doesNotMatch(securityRail, /['"]Compliant['"]\s*:\s*true/, 'Compliance must not hard-code compliant');

// Security layout contract
assert.match(css, /\.sys-layout\.is-security\s*\{[^}]*240px/, 'Security layout should use a narrow right rail');
assert.match(css, /\.sys-sec-metrics\s*\{[^}]*repeat\(5,/, 'Overview should show five metrics on large desktop');
assert.match(css, /\.sys-sec-quick-grid\s*\{[^}]*repeat\(4,/, 'Quick actions should show four cards on desktop');
assert.match(css, /\.sys-sec-danger-grid\s*\{[^}]*repeat\(3,/, 'Danger zone should show three panels on desktop');

// Layout contract
assert.match(css, /grid-template-columns:\s*minmax\(0,\s*1fr\)\s*300px/, 'Desktop layout should use a 300px status column');
assert.match(css, /@media \(max-width: 1180px\)/, 'Status column should stack below content on smaller screens');
assert.match(css, /\.sys-tabs\s*\{[^}]*overflow-x:\s*auto/, 'Tabs should scroll horizontally on small screens');
assert.match(css, /font-family:\s*var\(--font-sans/, 'Page should inherit the app font stack');
assert.match(css, /textarea\.sys-json-textarea\s*\{[^}]*ui-monospace/, 'Only the JSON textarea should use a monospace font');

// --- Advanced tab ---
const advancedDir = 'resources/js/admin-system-settings/components/advanced';
const advancedTab = read(`${advancedDir}/AdvancedTab.jsx`);
const advancedApi = read('resources/js/admin-system-settings/services/advancedApi.js');
const advancedCards = read(`${advancedDir}/AdvancedCards.jsx`);
const advancedOpsCards = read(`${advancedDir}/AdvancedOpsCards.jsx`);
const advancedDanger = read(`${advancedDir}/AdvancedDangerZone.jsx`);

assert.match(page, /activeTab === 'advanced' && payload\.advancedTab/, 'Advanced tab should render from the real payload');
assert.match(advancedApi, /from '\.\.\/\.\.\/admin-gyms\/services\/adminGymsApi\.js'/, 'Advanced API should reuse the shared request helper');

// Real backend wiring for the advanced endpoints
assert.match(routes, /advanced\/runtime/, 'Advanced runtime route should be registered');
assert.match(routes, /advanced\/flags/, 'Feature flag toggle route should be registered');
assert.match(routes, /advanced\/scheduler\/run/, 'Run-scheduler route should be registered');
assert.match(routes, /advanced\/failed-jobs/, 'Failed jobs route should be registered');
assert.match(routes, /advanced\/backups\/run/, 'Run-backup route should be registered');
assert.match(routes, /advanced\/danger\/safe-mode/, 'Safe mode route should be registered');

// Typed confirmation phrases gate the danger zone
assert.match(advancedTab, /confirmPhrases\.reset/, 'Reset must compare against the server-provided phrase');
assert.match(advancedTab, /confirmPhrases\.disableFlags/, 'Disable-all-flags must require its typed phrase');
assert.match(advancedTab, /confirmPhrases\.purgeFailed/, 'Purge failed jobs must require its typed phrase');
assert.match(advancedTab, /confirmPhrases\.safeMode/, 'Safe mode must require its typed phrase');
assert.doesNotMatch(advancedTab, /setTimeout\([^)]*health/i, 'Advanced health must not come from fake timers');

// Honest managed/unavailable states instead of fake controls
assert.match(advancedCards, /Managed by server environment/, 'Environment-managed drivers must render read-only');
assert.match(advancedOpsCards, /UnavailableRow/, 'Unsupported controls must render as unavailable');
assert.match(advancedDanger, /typed confirmation/, 'Danger zone copy should state the typed confirmation');

// Advanced layout contract
assert.match(css, /\.sys-layout\.is-advanced\s*\{[^}]*280px/, 'Advanced layout should use a 280px right rail');
assert.match(css, /\.sys-adv-grid\s*\{[^}]*repeat\(3,/, 'Advanced settings grid should show three columns on desktop');
assert.match(css, /\.sys-adv-danger-grid\s*\{[^}]*repeat\(4,/, 'Advanced danger zone should show four panels on desktop');
