import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import * as nodeModule from 'node:module';
import test from 'node:test';
import vm from 'node:vm';

const kiosk = readFileSync(new URL('../../resources/js/kiosk/index.tsx', import.meta.url), 'utf8');

// Older Node 22 releases lack stripTypeScriptTypes; the helpers only use these
// few annotations, so dropping them by hand is enough there.
const stripTypeScriptTypes = nodeModule.stripTypeScriptTypes
    ?? ((code) => code
        .replace(/:\s*(?:string|void|AnyRecord(?:\s*\|\s*null)?)(?=\s*[,)=])/g, '')
        .replace(/\s+as AnyRecord/g, ''));

/*
 * The sign-out receipt hands the member to the feedback screen through
 * sessionStorage, and a kiosk tab never closes. A visitor who signed out after
 * a member used to be offered "Sending as <that member>", and could send a
 * complaint under a stranger's name.
 */
const helpers = () => {
    const start = kiosk.indexOf('const checkOutMemberKey');
    const end = kiosk.indexOf('const FEEDBACK_RETURN_MS');
    assert.ok(start !== -1 && end > start, 'the check-out member helpers moved');

    const source = stripTypeScriptTypes(kiosk.slice(start, end))
        + '\nglobalThis.api = { rememberCheckOutMember, readCheckOutMember, forgetCheckOutMember };';

    const store = new Map();
    let clock = 1_000_000;
    const context = vm.createContext({
        window: {
            sessionStorage: {
                getItem: (key) => (store.has(key) ? store.get(key) : null),
                setItem: (key, value) => store.set(key, String(value)),
                removeItem: (key) => store.delete(key),
            },
        },
        Date: { now: () => clock },
    });
    vm.runInContext(source, context);

    return { ...context.api, store, tick: (ms) => { clock += ms; } };
};

test('a sign-out with no member clears the member left by the last one', () => {
    const kioskTab = helpers();

    kioskTab.rememberCheckOutMember('tok', { id: 7, name: 'Alice Smith' });
    assert.equal(kioskTab.readCheckOutMember('tok')?.name, 'Alice Smith');

    // A visitor, or any sign-out that comes back without a member id.
    kioskTab.rememberCheckOutMember('tok', { id: null, name: 'Visitor' });
    assert.equal(kioskTab.readCheckOutMember('tok'), null);

    kioskTab.rememberCheckOutMember('tok', { id: 7, name: 'Alice Smith' });
    kioskTab.rememberCheckOutMember('tok', null);
    assert.equal(kioskTab.readCheckOutMember('tok'), null);
});

test('a remembered member expires once the receipt is long gone', () => {
    const kioskTab = helpers();

    kioskTab.rememberCheckOutMember('tok', { id: 7, name: 'Alice Smith' });
    kioskTab.tick(60 * 1000);
    assert.equal(kioskTab.readCheckOutMember('tok')?.id, 7);

    kioskTab.tick(10 * 60 * 1000);
    assert.equal(kioskTab.readCheckOutMember('tok'), null);

    // A value saved before this change has no time on it and is not trusted.
    kioskTab.store.set('kiosk:check-out:member:tok', JSON.stringify({ id: 7, name: 'Alice Smith' }));
    assert.equal(kioskTab.readCheckOutMember('tok'), null);
});

test('Done, a visitor sign-out and opening the feedback form all drop the member', () => {
    const doneStart = kiosk.indexOf('<CheckOutConfirmation\n                payload={payload}\n                result={checkOutResult}');
    assert.notEqual(doneStart, -1);
    const onDone = kiosk.slice(doneStart, kiosk.indexOf('/>', doneStart));
    assert.match(onDone, /forgetCheckOutMember\(String\(payload\.token \|\| ''\)\)/);

    const visitorStart = kiosk.indexOf('onVisitorSignedOut={(result) => {');
    assert.notEqual(visitorStart, -1);
    const onVisitor = kiosk.slice(visitorStart, kiosk.indexOf('}}', visitorStart));
    assert.match(onVisitor, /forgetCheckOutMember\(String\(payload\.token \|\| ''\)\)/);

    // The form reads the member once and forgets it straight away, so leaving
    // without sending does not pass the name to whoever opens it next.
    const screen = kiosk.slice(kiosk.indexOf('const FeedbackScreen = '), kiosk.indexOf('const checkOutUrl', kiosk.indexOf('const FeedbackScreen = ')));
    assert.match(screen, /const \[signedOutMember\] = useState\(\(\) => readCheckOutMember\(/);
    assert.match(screen, /useEffect\(\(\) => \{\s*forgetCheckOutMember\(String\(payload\.token \|\| ''\)\);\s*\}, \[payload\.token\]\);/);
});
