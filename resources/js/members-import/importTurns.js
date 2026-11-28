/**
 * The server imports a big member file in turns of about 20 seconds, because
 * a request left running for minutes is cut off by the web server. The page
 * sends the file with `start`, and sends it again from `results.next_start`
 * until that is null. MemberController::import only stops part way for a
 * request that sends `start`.
 */

/** How long to wait before asking again while another turn for the gym is still running. */
export const BUSY_RETRY_MS = 5000;

/** How many times to ask again (about two minutes) before handing back to staff. */
export const BUSY_RETRIES = 24;

const FAILED_FIRST = 'The import failed. Try again, and if it keeps failing check the file against the example CSV.';
const OFFLINE_FIRST = 'The import failed because the server could not be reached. Check your connection and try again.';
const BUSY = 'Another import for this gym is still running. Wait a minute, then press Import Members again.';
const EXPIRED = 'Your session has expired. Reload the page, then import the file again.';

/** Adds one turn's counts to the counts so far. */
export const addResults = (sum, turn) => ({
    created: (sum?.created ?? 0) + (turn?.created ?? 0),
    updated: (sum?.updated ?? 0) + (turn?.updated ?? 0),
    restored: (sum?.restored ?? 0) + (turn?.restored ?? 0),
    failed: (sum?.failed ?? 0) + (turn?.failed ?? 0),
    errors: [...(sum?.errors ?? []), ...(turn?.errors ?? [])],
    new_pins: [...(sum?.new_pins ?? []), ...(turn?.new_pins ?? [])],
    total_rows: turn?.total_rows ?? sum?.total_rows ?? 0,
});

/** Same words as MemberController::import, for a file that took several turns. */
export const summaryMessage = (results, finished) => {
    let message = `${finished ? 'Import complete' : 'Import not finished'}: ${results.created} created, ${results.updated} updated`;
    if (results.restored > 0) {
        message += `, ${results.restored} restored`;
    }
    if (results.failed > 0) {
        message += `, ${results.failed} failed`;
    }
    message += '.';

    const newPins = results.new_pins ?? [];
    if (newPins.length === 1) {
        message += ` The member restored on row ${newPins[0]} has a new PIN, because another member now has their old one. Their profile shows the new PIN.`;
    } else if (newPins.length > 1) {
        message += ` The members restored on rows ${newPins.join(', ')} have new PINs, because other members now have their old ones. Their profiles show the new PINs.`;
    }

    return message;
};

const firstValidationError = (body) => Object.values(body?.errors ?? {}).flat()[0]
    ?? body?.message
    ?? 'The file could not be imported.';

/**
 * What staff are told when a turn fails, and whether pressing Import Members
 * again can carry on from where it stopped. `row` is the file's own row
 * number (headers are row 1), or null when nothing had been imported yet.
 */
export const failureNotice = (reason, row, detail = null) => {
    switch (reason) {
        // Every try fails the same way until the page is reloaded, and a
        // reload forgets where the import got to.
        case 'expired':
            return {
                resumable: false,
                message: row === null
                    ? EXPIRED
                    : `The import stopped at row ${row} because your session has expired. The rows before it are imported. Reload the page, then import the file again. Members already imported are updated, not added twice.`,
            };
        // Something wrong with the file itself: sending it again changes nothing.
        case 'invalid':
            return {
                resumable: false,
                message: row === null ? detail : `${detail} The import stopped at row ${row}. The rows before it are imported.`,
            };
        case 'busy':
            return {
                resumable: true,
                message: row === null
                    ? BUSY
                    : `The import stopped at row ${row}, because another import for this gym is still running. The rows before it are imported. Wait a minute, then press Import Members to carry on from row ${row}.`,
            };
        case 'offline':
            return {
                resumable: true,
                message: row === null
                    ? OFFLINE_FIRST
                    : `The import stopped at row ${row} because the server could not be reached. The rows before it are imported. Check your connection, then press Import Members to carry on from row ${row}.`,
            };
        default:
            return {
                resumable: true,
                message: row === null
                    ? FAILED_FIRST
                    : `The import stopped at row ${row}. The rows before it are imported. Press Import Members to carry on from row ${row}. If it keeps stopping there, check the rows from row ${row} on against the example CSV, and take out any row that is not right.`,
            };
    }
};

const sleep = (ms) => new Promise((resolve) => {
    setTimeout(resolve, ms);
});

/**
 * Sends the file turn by turn until the server says the last row is done.
 *
 * sendTurn(start) resolves to { status, body }, and rejects when the server
 * cannot be reached. `start` and `results` carry on from an earlier try.
 *
 * Resolves to { finished: true, results, message } once every row is done,
 * or { finished: false, results, start, resumable, message } when a turn
 * failed. `results` is null if no turn got through.
 */
export async function runImportTurns({
    sendTurn,
    start = 0,
    results = null,
    onProgress = () => {},
    wait = sleep,
    busyRetries = BUSY_RETRIES,
    busyRetryMs = BUSY_RETRY_MS,
}) {
    const fromTheTop = results === null;
    let sum = results;
    let next = start;
    let lastMessage = null;
    let turns = 0;
    let busyTries = 0;

    const stop = (reason, detail = null) => ({
        finished: false,
        results: sum,
        start: next,
        ...failureNotice(reason, sum === null ? null : next + 2, detail),
    });

    while (next !== null) {
        let response;
        try {
            response = await sendTurn(next);
        } catch {
            return stop('offline');
        }

        const status = response?.status ?? 0;
        const body = response?.body ?? null;

        // A turn the web server gave up on can still be running. The server
        // lets one turn run per gym at a time, so wait for it to finish.
        if (status === 409) {
            if (busyTries >= busyRetries) {
                return stop('busy');
            }
            busyTries += 1;
            onProgress({ waiting: true, done: next, total: sum?.total_rows ?? 0 });
            await wait(busyRetryMs);
            continue;
        }
        busyTries = 0;

        if (status === 419) {
            return stop('expired');
        }
        if (status === 422) {
            return stop('invalid', firstValidationError(body));
        }
        if (status < 200 || status >= 300 || !body || typeof body !== 'object' || !body.results) {
            return stop('failed');
        }

        sum = addResults(sum, body.results);
        lastMessage = body.message ?? null;
        turns += 1;
        next = body.results.next_start ?? null;

        if (next !== null) {
            onProgress({ waiting: false, done: next, total: body.results.total_rows ?? 0 });
        }
    }

    return {
        finished: true,
        results: sum,
        // A file done in one turn gets the server's own words.
        message: turns === 1 && fromTheTop && lastMessage ? lastMessage : summaryMessage(sum, true),
    };
}
