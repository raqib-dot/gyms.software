import assert from 'node:assert/strict';
import { buildBillingSnapshotModel } from '../../resources/js/admin-dashboard/components/super-admin/billingSnapshotModel.js';

const lowData = buildBillingSnapshotModel({
    outstandingInvoices: {
        amount: 0,
        count: 0,
        route: '/super-admin/billing/invoices?status=open',
    },
    successfulPayments: {
        percentage: 0,
        route: '/super-admin/billing/payments?status=paid',
    },
    failedPayments: {
        percentage: 0,
        count: 0,
        route: '/super-admin/billing/payments?status=failed',
    },
    planDistribution: [
        { name: 'Pro', count: 1 },
        { name: 'Unassigned', count: 1 },
    ],
});

assert.equal(lowData.totalGyms, 2);
assert.equal(lowData.unassignedCount, 1);
assert.equal(lowData.hasPayments, false);
assert.equal(lowData.hasFailedPayments, false);
assert.equal(lowData.paymentMeta, 'No successful payments yet');
assert.equal(lowData.failedMeta, 'No failed transactions');
assert.deepEqual(
    lowData.planGroups.map((group) => [group.name, group.count, group.percentage]),
    [
        ['Pro', 1, 50],
        ['Unassigned', 1, 50],
    ],
);

const mergedPlans = buildBillingSnapshotModel({
    successfulPayments: {
        amount: 1250,
        count: 4,
    },
    failedPayments: {
        count: 2,
    },
    planDistribution: [
        { name: null, count: 2 },
        { plan: '', count: 1 },
        { name: 'Scale', count: 7 },
    ],
});

assert.equal(mergedPlans.totalGyms, 10);
assert.equal(mergedPlans.unassignedCount, 3);
assert.equal(mergedPlans.hasPayments, true);
assert.equal(mergedPlans.paymentMeta, '4 successful payments');
assert.equal(mergedPlans.failedMeta, '2 failed transactions');
assert.deepEqual(
    mergedPlans.planGroups.map((group) => [group.name, group.count, group.percentage]),
    [
        ['Unassigned', 3, 30],
        ['Scale', 7, 70],
    ],
);
