/** Fields the server validates as a nullable number, so "" has to become null. */
const NUMERIC_FIELDS = [
    'joining_fee',
    'billing_interval',
    'duration_days',
    'minimum_contract_months',
    'class_bookings_per_period',
    'visit_limit_per_period',
    'max_access_per_day',
    'epos_discount_percentage',
];

export const BLANK_PLAN = {
    name: '',
    description: '',
    price: '',
    joining_fee: '',
    audience: 'anyone',
    billing_period: 'monthly',
    billing_interval: '1',
    duration_days: '',
    auto_renew: true,
    commitment_type: 'rolling',
    minimum_contract_months: '',
    contract_end_behaviour: 'roll_monthly',
    renewal_collection: 'member_choice',
    allows_linked_gym_access: false,
    linked_gym_access_gym_ids: [],
    has_class_access: false,
    class_bookings_per_period: '',
    visit_limit_per_period: '',
    max_access_per_day: '',
    has_epos_discount: false,
    epos_discount_percentage: '',
    has_24_7_access: false,
    is_featured: false,
    is_active: true,
    is_visible: true,
};

/**
 * A one-off plan is paid once and never renews, so the contract and renewal
 * fields do not apply to it. The server enforces the same rule; keeping the
 * form in step means it never sends a combination that gets rejected.
 */
export const isOneOff = (form) => form.billing_period === 'per_session';

export const normalizeForm = (form) => {
    const next = { ...form };

    if (isOneOff(next)) {
        next.commitment_type = 'one_off';
        next.minimum_contract_months = '';
        next.billing_interval = '1';
        next.duration_days = '';
        next.auto_renew = false;
    } else if (next.commitment_type === 'one_off') {
        next.commitment_type = 'rolling';
    }

    if (next.commitment_type !== 'contract') {
        next.minimum_contract_months = '';
        next.contract_end_behaviour = 'roll_monthly';
    }

    // Contracts always renew by themselves until the term is up; a rolling
    // plan set to "always at the gym" never does. The server applies the same
    // rules, so the toggle only ever shows a value that will stick.
    if (next.commitment_type === 'contract') {
        next.renewal_collection = 'automatic';
        next.auto_renew = true;
    } else if (next.commitment_type === 'rolling') {
        if (next.renewal_collection === 'automatic') {
            next.auto_renew = true;
        } else if (next.renewal_collection === 'at_gym') {
            next.auto_renew = false;
        }
    }

    if (!next.has_class_access) {
        next.class_bookings_per_period = '';
    }

    if (!next.has_epos_discount) {
        next.epos_discount_percentage = '';
    }

    if (!next.allows_linked_gym_access) {
        next.linked_gym_access_gym_ids = [];
    }

    return next;
};

/** The form as the plan endpoints want it. */
export const toRequestBody = (form) => {
    const body = { ...normalizeForm(form) };

    NUMERIC_FIELDS.forEach((field) => {
        if (body[field] === '' || body[field] === null || body[field] === undefined) {
            body[field] = null;
        }
    });

    body.description = body.description?.trim() ? body.description.trim() : null;
    body.name = (body.name ?? '').trim();
    body.price = body.price === '' ? '' : Number(body.price);
    // Trainer access is not on this form, so it stays out of the body: the
    // server keeps its stored value for any field it is not sent. Sending
    // false here switched trainer access off on every save and on every
    // Activate/Deactivate click.
    delete body.has_trainer_access;
    delete body.trainer_sessions_per_period;

    return body;
};
