/**
 * Which plans fit the member on the staff form.
 *
 * A gym that charges women and men differently sells a plan for each. Plans
 * open to anyone always show. A gendered plan shows once staff have picked a
 * gender it is for. Until a gender is picked the whole list shows, so staff are
 * never left with nothing to choose.
 *
 * This mirrors MembershipPlan::audienceForGender() and matchesGender() on the
 * server. Staff can change the gender field without a reload, so the same rule
 * has to run here.
 */

/** The audience a gender puts a member in, or null where we cannot tell. */
export function audienceForGender(gender) {
    switch (String(gender ?? '').trim().toLowerCase()) {
        case 'female':
        case 'woman':
        case 'women':
        case 'f':
            return 'women';
        case 'male':
        case 'man':
        case 'men':
        case 'm':
            return 'men';
        default:
            return null;
    }
}

/** Whether this plan may be sold to someone of this gender. */
export function planMatchesGender(plan, gender) {
    const audience = String(plan?.audience ?? '').trim().toLowerCase();
    if (audience === '' || audience === 'anyone') {
        return true;
    }

    const wanted = audienceForGender(gender);

    return wanted === null || wanted === audience;
}

/** The plans to offer for this gender. */
export function plansForGender(plans, gender) {
    return (plans ?? []).filter((plan) => planMatchesGender(plan, gender));
}
