import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import * as nodeModule from 'node:module';
import test from 'node:test';
import vm from 'node:vm';

const kiosk = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

// Older Node 22 releases lack stripTypeScriptTypes; the helper only uses these
// two annotations, so dropping them by hand is enough there.
const stripTypeScriptTypes = nodeModule.stripTypeScriptTypes
    ?? ((code) => code.replace(/:\s*(?:string|boolean)(?=\s*[,)=])/g, ''));

/*
 * The year list on the date-of-birth picker stops at this year minus 16, so a
 * 15-year-old who turns 16 later in the year could pick their real birthday,
 * pay by card, and only then be refused by the server.
 */
const dobIsOldEnoughOn = (year, month, day) => {
    const start = kiosk.indexOf('const DOB_MINIMUM_AGE');
    const end = kiosk.indexOf('const DobPicker');
    assert.ok(start !== -1 && end > start, 'the date-of-birth helpers moved');

    const source = stripTypeScriptTypes(kiosk.slice(start, end)) + '\nglobalThis.api = { dobIsOldEnough };';
    const context = vm.createContext({
        Date: class {
            getFullYear() { return year; }
            getMonth() { return month - 1; }
            getDate() { return day; }
        },
    });
    vm.runInContext(source, context);

    return context.api.dobIsOldEnough;
};

test('a date of birth is checked against today, not just its year', () => {
    const oldEnough = dobIsOldEnoughOn(2026, 10, 3);

    assert.equal(oldEnough('2010-12-01'), false, 'turns 16 in December');
    assert.equal(oldEnough('2010-10-04'), false, 'turns 16 tomorrow');
    assert.equal(oldEnough('2010-10-03'), true, 'turns 16 today');
    assert.equal(oldEnough('2010-01-15'), true);
    assert.equal(oldEnough('1985-12-31'), true);
    assert.equal(oldEnough(''), false);

    // Single-digit months and days still compare as dates.
    assert.equal(dobIsOldEnoughOn(2027, 2, 5)('2011-02-06'), false);
    assert.equal(dobIsOldEnoughOn(2027, 2, 5)('2011-02-05'), true);
});

test('step 1 will not continue for someone under 16 and says why', () => {
    assert.match(kiosk, /const dobTooYoung = !!form\.date_of_birth && !dobIsOldEnough\(form\.date_of_birth\);/);
    assert.match(kiosk, /const step1Valid = [^;]*&& !dobTooYoung[^;]*;/);
    assert.match(kiosk, /\{dobTooYoung \? \(\s*<p className="kreg-status is-error" role="status">Minimum age to use the gym is \{DOB_MINIMUM_AGE\}\.<\/p>/);
});

test('both card payments send the member details for the server to check first', () => {
    assert.match(kiosk, /'\/register\/member\/payment-session', \{\s*\.\.\.detailsCheckedBeforePayment\(\),\s*provider: 'card_present',/);
    assert.match(kiosk, /cardReader\.start\(\{\s*\.\.\.detailsCheckedBeforePayment\(\),\s*purpose: 'registration',/);

    const start = kiosk.indexOf('const detailsCheckedBeforePayment = () => ({');
    assert.notEqual(start, -1);
    const sent = kiosk.slice(start, kiosk.indexOf('});', start));
    for (const field of ['first_name', 'last_name', 'phone', 'date_of_birth', 'postcode', 'emergency_contact_name', 'emergency_contact_phone']) {
        assert.match(sent, new RegExp(`${field}: form\\.${field},`));
    }
});

test('the phone fields stop at the 20 characters the server will save', () => {
    assert.equal(kiosk.match(/type="tel" keyboard="phone" maxLength=\{20\}/g).length, 2);
});
