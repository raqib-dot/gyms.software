// The staff dashboard leaves a link's url out (null) when the viewer cannot
// open the page behind it: the till for a coach, the class schedule for front
// desk staff. The React page must then show the item without a link, not fall
// back to href="#" or to a link that answers 403.
// Server half: tests/Feature/DashboardLinksFollowStaffAbilitiesTest.php.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const source = readFileSync(resolve('resources/js/dashboard-modern.jsx'), 'utf8');

test('pulse and attention items only link when they have a url', () => {
    assert.doesNotMatch(source, /href=\{item\.url \|\| '#'\}/);
    assert.match(source, /if \(!item\.url\) \{/);
});

test('the class schedule links only render when the route is present', () => {
    assert.doesNotMatch(source, /classesSchedule \|\| '#'/);
    assert.match(source, /payload\?\.routes\?\.classesSchedule \? \(/);
});

// A coach has no finance access: the server sends canViewFinance false and no
// revenue figures, so the revenue tile and chart must be left out rather than
// shown as 0, and the chart must not ask the server for revenue data.
test('the revenue tile and chart only render for staff with finance access', () => {
    assert.match(source, /const canViewFinance = payload\?\.canViewFinance !== false;/);
    assert.match(source, /\{canViewFinance \? \(\s*<DashboardMetricCard\s+href=\{payload\?\.routes\?\.revenue\}/);
    assert.match(source, /\{canViewFinance \? \(\s*<DashboardCard className="od-card-chart">/);
    assert.match(source, /if \(!canViewFinance\) \{\s*return undefined;\s*\}/);
});
