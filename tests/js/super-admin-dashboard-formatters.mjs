import assert from 'node:assert/strict';
import {
    formatEmptyMetricState,
    formatMetricValue,
    formatTrend,
    hasMeaningfulTrend,
} from '../../resources/js/admin-dashboard/components/super-admin/formatters.js';

const zeroMembers = { value: 0, trend: 0, trendDirection: 'up', trendLabel: 'vs previous period' };
assert.equal(hasMeaningfulTrend('totalMembers', zeroMembers), false);
assert.equal(formatEmptyMetricState('totalMembers', zeroMembers).trendLabel, 'Waiting for first member');
assert.equal(formatTrend('totalMembers', zeroMembers).label, 'Waiting for first member');

const firstGym = { value: 1, trend: 100, trendDirection: 'up', trendLabel: 'vs previous period' };
assert.equal(hasMeaningfulTrend('totalGyms', firstGym), false);
assert.equal(formatEmptyMetricState('totalGyms', firstGym).trendLabel, 'New platform account');

const zeroRevenue = { value: 0, currency: 'GBP', trend: 0, trendDirection: 'up', trendLabel: 'vs previous period' };
assert.equal(formatMetricValue(zeroRevenue), '\u00a30.00');
assert.equal(formatTrend('monthlyRevenue', zeroRevenue).label, 'Waiting for first payment');

const realRevenue = { value: 1200, currency: 'GBP', trend: 14.7, trendDirection: 'up', trendLabel: 'vs previous period' };
assert.equal(hasMeaningfulTrend('monthlyRevenue', realRevenue), true);
assert.equal(formatTrend('monthlyRevenue', realRevenue).value, '14.7%');

const remoteMembersWithoutTrend = {
    value: 17,
    subtitle: 'All registered members',
    trend: 0,
    trendDirection: 'up',
    trendLabel: 'vs previous period',
};
assert.equal(formatEmptyMetricState('totalMembers', remoteMembersWithoutTrend).subtitle, 'All registered members');
assert.equal(formatTrend('totalMembers', remoteMembersWithoutTrend).label, 'No comparison available');

const packageRevenueWithoutTrend = {
    value: 149,
    currency: 'GBP',
    subtitle: 'From active package assignments',
    trend: 0,
    trendDirection: 'up',
    trendLabel: 'vs previous period',
};
assert.equal(formatEmptyMetricState('monthlyRevenue', packageRevenueWithoutTrend).subtitle, 'From active package assignments');
assert.equal(formatTrend('monthlyRevenue', packageRevenueWithoutTrend).label, 'No comparison available');
