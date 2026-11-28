// A cancellation inside the class's late window keeps using one of the
// plan's classes (ClassBooking::cancel marks it late, and late cancellations
// still count against the plan). Cancel used to go through on one tap with
// no word about it, so the member lost the class without knowing.
//
// The server sends late_cancel_from (when the window starts) and the warning
// text, only for bookings where it costs the member a class. The clock is
// checked when Cancel is pressed, so a page left open past the cut-off still
// asks.

/**
 * True when the cancel should go ahead: outside the late window, or the
 * member said yes to the warning.
 */
export function confirmLateCancel(row, now = Date.now(), ask = (text) => window.confirm(text)) {
    if (!row?.late_cancel_from || !row?.late_cancel_warning) {
        return true;
    }

    const from = Date.parse(row.late_cancel_from);
    if (Number.isNaN(from) || now < from) {
        return true;
    }

    return Boolean(ask(row.late_cancel_warning));
}
