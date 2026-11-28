// @ts-check
//
// A big member file is imported in turns: the page sends the file with
// `start`, then again from each turn's `next_start` until it is null
// (MemberController::import). A turn that fails keeps what is done so far,
// so Import Members carries on from that row, except when trying again
// cannot help (session expired, or something wrong with the file).

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import {
    addResults,
    failureNotice,
    runImportTurns,
    summaryMessage,
} from '../../resources/js/members-import/importTurns.js';

const page = readFileSync('resources/js/members-import/MemberImportApp.jsx', 'utf8');

const turn = (overrides = {}) => ({
    created: 0,
    updated: 0,
    restored: 0,
    failed: 0,
    errors: [],
    new_pins: [],
    total_rows: 6,
    next_start: null,
    ...overrides,
});

/** A server that answers each start with the reply queued for it. */
const server = (replies) => {
    const starts = [];
    const sendTurn = async (start) => {
        starts.push(start);
        const reply = replies.shift();
        if (reply instanceof Error) {
            throw reply;
        }
        return reply;
    };
    return { sendTurn, starts };
};

const noWait = async () => {};

test('the page sends every turn from where the last one stopped, and adds up the results', async () => {
    const { sendTurn, starts } = server([
        { status: 200, body: { message: 'Import not finished', results: turn({ created: 2, next_start: 2, errors: [{ row: 3, error: 'bad' }] }) } },
        { status: 200, body: { message: 'Import not finished', results: turn({ updated: 2, restored: 1, next_start: 4, new_pins: [5] }) } },
        { status: 200, body: { message: 'Import complete', results: turn({ created: 1, failed: 1, next_start: null }) } },
    ]);
    const progress = [];

    const run = await runImportTurns({ sendTurn, onProgress: (p) => progress.push(p), wait: noWait });

    assert.deepEqual(starts, [0, 2, 4]);
    assert.equal(run.finished, true);
    assert.equal(run.results.created, 3);
    assert.equal(run.results.updated, 2);
    assert.equal(run.results.restored, 1);
    assert.equal(run.results.failed, 1);
    assert.deepEqual(run.results.errors, [{ row: 3, error: 'bad' }]);
    assert.deepEqual(run.results.new_pins, [5]);
    assert.deepEqual(progress.map((p) => p.done), [2, 4]);
    assert.match(run.message, /^Import complete: 3 created, 2 updated, 1 restored, 1 failed\./);
    assert.match(run.message, /restored on row 5 has a new PIN/);
});

test('a file done in one turn shows the server\'s own words', async () => {
    const { sendTurn } = server([
        { status: 200, body: { message: 'Import complete: 1 created, 0 updated.', results: turn({ created: 1 }) } },
    ]);

    const run = await runImportTurns({ sendTurn, wait: noWait });

    assert.equal(run.finished, true);
    assert.equal(run.message, 'Import complete: 1 created, 0 updated.');
});

test('a turn that fails keeps the counts so far and where to carry on', async () => {
    const { sendTurn } = server([
        { status: 200, body: { results: turn({ created: 2, next_start: 2 }) } },
        { status: 504, body: null },
    ]);

    const run = await runImportTurns({ sendTurn, wait: noWait });

    assert.equal(run.finished, false);
    assert.equal(run.resumable, true);
    assert.equal(run.start, 2);
    assert.equal(run.results.created, 2);
    // Row 4 of the file: the headers are row 1 and start counts from 0.
    assert.match(run.message, /stopped at row 4\. The rows before it are imported\. Press Import Members to carry on from row 4\./);
    assert.match(run.message, /If it keeps stopping there/);
});

test('pressing Import Members again carries on from that row with the counts so far', async () => {
    const { sendTurn, starts } = server([
        { status: 200, body: { results: turn({ updated: 1, next_start: null }) } },
    ]);

    const run = await runImportTurns({
        sendTurn,
        start: 2,
        results: addResults(null, turn({ created: 2 })),
        wait: noWait,
    });

    assert.deepEqual(starts, [2]);
    assert.equal(run.finished, true);
    assert.equal(run.results.created, 2);
    assert.equal(run.results.updated, 1);
    // Carried on, so the server's words cover only the last part.
    assert.match(run.message, /^Import complete: 2 created, 1 updated\./);
});

test('an expired session says to reload, and does not offer to carry on', async () => {
    const first = await runImportTurns({ sendTurn: server([{ status: 419, body: { message: 'CSRF token mismatch.' } }]).sendTurn, wait: noWait });
    assert.equal(first.resumable, false);
    assert.equal(first.results, null);
    assert.match(first.message, /session has expired\. Reload the page/);

    const later = await runImportTurns({
        sendTurn: server([
            { status: 200, body: { results: turn({ created: 2, next_start: 2 }) } },
            { status: 419, body: null },
        ]).sendTurn,
        wait: noWait,
    });
    assert.equal(later.resumable, false);
    assert.equal(later.results.created, 2);
    assert.match(later.message, /stopped at row 4 because your session has expired/);
    assert.doesNotMatch(later.message, /carry on/);
});

test('a problem with the file shows the server\'s words and does not offer to carry on', async () => {
    const run = await runImportTurns({
        sendTurn: server([
            { status: 200, body: { results: turn({ created: 2, next_start: 2 }) } },
            { status: 422, body: { message: 'Invalid', errors: { csv_file: ['The csv file must be a file of type: csv, txt.'] } } },
        ]).sendTurn,
        wait: noWait,
    });

    assert.equal(run.resumable, false);
    assert.match(run.message, /^The csv file must be a file of type: csv, txt\. The import stopped at row 4\./);
});

test('while another turn for the gym is running, the page waits and asks again', async () => {
    const waits = [];
    const progress = [];
    const { sendTurn, starts } = server([
        { status: 409, body: { busy: true } },
        { status: 409, body: { busy: true } },
        { status: 200, body: { results: turn({ created: 1 }) } },
    ]);

    const run = await runImportTurns({
        sendTurn,
        start: 3,
        results: addResults(null, turn({ created: 3 })),
        onProgress: (p) => progress.push(p),
        wait: async (ms) => { waits.push(ms); },
        busyRetryMs: 10,
    });

    assert.deepEqual(starts, [3, 3, 3]);
    assert.deepEqual(waits, [10, 10]);
    assert.equal(progress[0].waiting, true);
    assert.equal(run.finished, true);
    assert.equal(run.results.created, 4);
});

test('if the other turn is still running after the retries, staff can carry on later', async () => {
    const { sendTurn, starts } = server([
        { status: 409, body: null },
        { status: 409, body: null },
        { status: 409, body: null },
    ]);

    const run = await runImportTurns({ sendTurn, wait: noWait, busyRetries: 2 });

    assert.deepEqual(starts, [0, 0, 0]);
    assert.equal(run.resumable, true);
    assert.equal(run.start, 0);
    assert.match(run.message, /Another import for this gym is still running/);
});

test('a server that cannot be reached keeps where to carry on', async () => {
    const run = await runImportTurns({
        sendTurn: server([
            { status: 200, body: { results: turn({ created: 1, next_start: 1 }) } },
            new TypeError('Failed to fetch'),
        ]).sendTurn,
        wait: noWait,
    });

    assert.equal(run.resumable, true);
    assert.equal(run.start, 1);
    assert.match(run.message, /stopped at row 3 because the server could not be reached/);
});

test('messages before any row went in do not mention rows', () => {
    for (const reason of ['failed', 'offline', 'busy', 'expired']) {
        assert.doesNotMatch(failureNotice(reason, null).message, /row/, reason);
    }
    assert.equal(summaryMessage(addResults(null, turn({ created: 1 })), false), 'Import not finished: 1 created, 0 updated.');
});

test('each turn sends the file with the row to start from', () => {
    const start = page.indexOf('const sendImportTurn = async (url, file, start) => {');
    assert.notEqual(start, -1, 'sendImportTurn should exist');
    const send = page.slice(start, page.indexOf('};', start));

    assert.match(send, /data\.append\('csv_file', file\)/);
    assert.match(send, /data\.append\('start', String\(start\)\)/);
    assert.match(send, /Accept: 'application\/json'/);
});

test('the page runs the turns and remembers where a failed import stopped', () => {
    const start = page.indexOf('const submit = useCallback(async () => {');
    assert.notEqual(start, -1, 'submit should exist');
    const submit = page.slice(start, page.indexOf('}, [file, importing, urls.import]);', start));

    assert.match(submit, /runImportTurns\(\{/);
    assert.match(submit, /start: resume\?\.start \?\? 0/);
    assert.match(submit, /results: resume\?\.results \?\? null/);
    assert.match(submit, /resumeRef\.current = run\.resumable \? \{ start: run\.start, results: run\.results \} : null;/);
    assert.match(submit, /if \(run\.finished\) \{\s*resumeRef\.current = null;/);
});

test('picking or clearing a file forgets where the last file stopped', () => {
    for (const handler of ['const acceptFile = useCallback(', 'const clearFile = useCallback(']) {
        const start = page.indexOf(handler);
        assert.notEqual(start, -1, `${handler} should exist`);
        const body = page.slice(start, page.indexOf('}, [', start));
        assert.match(body, /resumeRef\.current = null;/, handler);
    }
});
