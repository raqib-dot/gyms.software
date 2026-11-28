// Three shared dialogs could only be closed with their X or Cancel button:
// the Schedule Report dialog on all five report pages, the ticket and member
// case Reply dialogs, and the admin Add/Edit User dialog. Each now listens for
// Escape while it is open, the way admin-gym-reports/components/Modal.jsx does.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const modals = [
    'resources/js/reports-overview/components/ScheduleModal.jsx',
    'resources/js/support-tickets/components/ReplyModal.jsx',
    'resources/js/member-support/components/ReplyModal.jsx',
    'resources/js/admin-users/components/UserFormModal.jsx',
];

for (const path of modals) {
    test(`${path} closes on Escape`, () => {
        const source = readFileSync(resolve(path), 'utf8');

        assert.match(source, /document\.addEventListener\('keydown', onKeyDown\)/, 'listens for keys while open');
        assert.match(source, /document\.removeEventListener\('keydown', onKeyDown\)/, 'stops listening when closed');
        assert.match(source, /if \(event\.key === 'Escape'\) \{\s*onClose\(\);/, 'Escape calls onClose');

        // The listener is a hook, so it has to sit above the early
        // "return null" that hides a closed dialog.
        const hook = source.indexOf("document.addEventListener('keydown'");
        const earlyReturn = source.search(/\n    if \(![^\n]*\) \{\n        return null;/);
        assert.ok(earlyReturn > hook, 'the Escape hook runs before the closed-dialog early return');
    });
}

test('the shared Schedule Report dialog is the one all five report pages use', () => {
    for (const app of [
        'resources/js/reports-overview/ReportsOverviewApp.jsx',
        'resources/js/revenue-report/RevenueReportApp.jsx',
        'resources/js/attendance-report/AttendanceReportApp.jsx',
        'resources/js/membership-report/MembershipReportApp.jsx',
        'resources/js/classes-report/ClassesReportApp.jsx',
    ]) {
        assert.match(readFileSync(resolve(app), 'utf8'), /import ScheduleModal from '(\.\/|\.\.\/reports-overview\/)components\/ScheduleModal'/);
    }
});
