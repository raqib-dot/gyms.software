// @ts-check
//
// Member portal fixes that live in the browser:
// - support drafts are kept per member and dropped on logout, so the next
//   person on a shared device never gets someone else's case text;
// - Submit case stays disabled once the case exists, so a second tap on a
//   slow phone cannot open a duplicate;
// - a late cancel that still uses a class from the plan asks first;
// - the booking history's "Last 30 days" counts from the gym's date;
// - profile forms keep unsaved edits when another panel saves, and a
//   refused photo says why.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import {
    LEGACY_DRAFT_KEY,
    clearAllDrafts,
    clearDraft,
    draftKey,
    readDraft,
    writeDraft,
} from '../../resources/js/member-portal-support/draftStorage.js';
import { confirmLateCancel } from '../../resources/js/member-classes/lateCancel.js';
import { historyPeriodStart } from '../../resources/js/member-bookings/historyPeriod.js';

/** A small in-memory stand-in for window.localStorage. */
function memoryStorage(initial = {}) {
    const items = new Map(Object.entries(initial));

    return {
        get length() { return items.size; },
        key: (index) => [...items.keys()][index] ?? null,
        getItem: (key) => (items.has(key) ? items.get(key) : null),
        setItem: (key, value) => { items.set(key, String(value)); },
        removeItem: (key) => { items.delete(key); },
        keys: () => [...items.keys()],
    };
}

test('a support draft is only restored for the member who saved it', () => {
    const storage = memoryStorage();
    const amira = draftKey({ member_number: 'IP-0042' });
    const ben = draftKey({ member_number: 'IP-0043' });

    assert.equal(writeDraft(amira, { subject: 'Freeze', message: 'Medical reason' }, storage), true);

    assert.deepEqual(readDraft(amira, storage), { subject: 'Freeze', message: 'Medical reason' });
    assert.equal(readDraft(ben, storage), null);
});

test('the old shared draft is thrown away, not restored', () => {
    const storage = memoryStorage({ [LEGACY_DRAFT_KEY]: JSON.stringify({ subject: 'Someone else' }) });

    assert.equal(readDraft(draftKey({ member_number: 'IP-0042' }), storage), null);
    assert.equal(storage.getItem(LEGACY_DRAFT_KEY), null);
});

test('without a member number nothing is saved or restored', () => {
    const storage = memoryStorage();

    assert.equal(draftKey({}), null);
    assert.equal(writeDraft(null, { subject: 'x' }, storage), false);
    assert.equal(readDraft(null, storage), null);
});

test('drafts go on submit and all of them go on logout', () => {
    const storage = memoryStorage({ other: 'kept' });
    const amira = draftKey({ member_number: 'IP-0042' });
    writeDraft(amira, { subject: 'a' }, storage);
    clearDraft(amira, storage);
    assert.equal(storage.getItem(/** @type {string} */ (amira)), null);

    writeDraft(amira, { subject: 'a' }, storage);
    writeDraft(draftKey({ member_number: 'IP-0043' }), { subject: 'b' }, storage);
    storage.setItem(LEGACY_DRAFT_KEY, '{}');
    clearAllDrafts(storage);
    assert.deepEqual(storage.keys(), ['other']);
});

test('blocked storage never breaks the page', () => {
    const blocked = {
        get length() { throw new Error('blocked'); },
        key() { throw new Error('blocked'); },
        getItem() { throw new Error('blocked'); },
        setItem() { throw new Error('blocked'); },
        removeItem() { throw new Error('blocked'); },
    };

    assert.equal(readDraft('member-support-draft:1', blocked), null);
    assert.equal(writeDraft('member-support-draft:1', {}, blocked), false);
    assert.doesNotThrow(() => clearDraft('member-support-draft:1', blocked));
    assert.doesNotThrow(() => clearAllDrafts(blocked));
});

test('Submit case stays disabled after the case is created', () => {
    const page = readFileSync('resources/js/member-portal-support/components/CreatePage.jsx', 'utf8');

    assert.match(page, /sendingRef\.current = true;/);
    assert.match(page, /leaving = true;/);
    assert.match(page, /if \(!leaving\) \{\s*sendingRef\.current = false;\s*setSubmitting\(false\);/);
    assert.doesNotMatch(page, /'member-support-draft'/);
});

test('a late cancel asks first, only inside the late window', () => {
    const row = {
        late_cancel_from: '2026-09-27T14:00:00+01:00',
        late_cancel_warning: 'This class starts in less than 12 hours.',
    };
    const before = Date.parse('2026-09-27T13:59:00+01:00');
    const inside = Date.parse('2026-09-27T14:30:00+01:00');
    const asked = [];

    assert.equal(confirmLateCancel(row, before, (text) => { asked.push(text); return false; }), true);
    assert.deepEqual(asked, []);

    assert.equal(confirmLateCancel(row, inside, (text) => { asked.push(text); return false; }), false);
    assert.equal(confirmLateCancel(row, inside, () => true), true);
    assert.deepEqual(asked, ['This class starts in less than 12 hours.']);

    // Bookings that cost no class credit carry no warning.
    assert.equal(confirmLateCancel({ late_cancel_from: null, late_cancel_warning: null }, inside, () => false), true);
});

test('the history period starts from the gym date, not the UTC date', () => {
    // 00:30 on 1 August in London is still 31 July in UTC.
    const justAfterMidnightUtc = new Date(Date.UTC(2026, 6, 31, 23, 30));

    assert.equal(historyPeriodStart('30', '2026-08-01', justAfterMidnightUtc), '2026-07-02');
    assert.equal(historyPeriodStart('90', '2026-08-01', justAfterMidnightUtc), '2026-05-03');
    assert.equal(historyPeriodStart('year', '2027-01-01', justAfterMidnightUtc), '2027-01-01');
    assert.equal(historyPeriodStart('all', '2026-08-01', justAfterMidnightUtc), null);
});

test('profile panels keep unsaved edits and a refused photo says why', () => {
    const page = readFileSync('resources/js/member-profile/MemberProfileApp.jsx', 'utf8');

    assert.doesNotMatch(page, /setFields\(details\.fields\);\s*\}, \[details\.fields\]\)/);
    assert.doesNotMatch(page, /setFields\(contact\.fields\);\s*\}, \[contact\.fields\]\)/);
    assert.match(page, /const result = await api\(overview\.photo\.endpoint, 'POST', form\);/);
    assert.match(page, /data-testid="member-profile-photo-error"/);
});
