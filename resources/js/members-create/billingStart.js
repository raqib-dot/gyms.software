/**
 * The add-member form's Billing Start: the day a plan that renews by itself
 * takes its first automatic payment (MemberController::store and
 * MembershipService::firstAutomaticPaymentDate). Dates are YYYY-MM-DD, so
 * they compare as strings.
 */

export const formatDisplayDate = (iso) => {
    if (!iso) {
        return null;
    }
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
};

/**
 * The form after staff change the membership start date. Billing Start
 * follows the start while the two were the same, both ways. Left behind
 * when staff backdated the start, it asked for the first automatic payment
 * today. It never sits before the start either.
 */
export function applyStartDateChange(current, value) {
    const next = { ...current, membership_start_date: value };
    if (!value) {
        return next;
    }

    const wereTogether = current.billing_start_date === current.membership_start_date;
    const nowBefore = Boolean(next.billing_start_date) && next.billing_start_date < value;
    if (wereTogether || nowBefore) {
        next.billing_start_date = value;
    }

    return next;
}

/**
 * When the first automatic payment is taken, worked out the way the server
 * does: Billing Start counts only when it is after the start and after
 * today, and the first payment is never today or earlier.
 */
export function firstPaymentHint(form, today) {
    const start = form.membership_start_date || today;
    const billing = form.billing_start_date || start;

    if (billing > start && billing > today) {
        return `The first automatic payment is taken on ${formatDisplayDate(billing)}. Nothing is charged before then.`;
    }

    if (start < today) {
        return 'The first automatic payment is taken on the first renewal date after today, counted from the start date.';
    }

    return 'The first automatic payment is taken one billing period after the start date.';
}
