const fallbackRoutes = {
    gyms_index: '/admin/gyms',
    gyms_create: '/admin/gyms/create',
    reports_index: '/admin/reports',
    users_index: '/admin/users',
    settings_index: '/admin/settings',
    billing_index: '/admin/billing/payments',
    servers_index: '/admin/servers',
    support_tickets_index: '/admin/support/tickets',
    reach_send_email_index: '/admin/reach/send-email',
};

const fallbackPayload = {
    meta: {
        title: 'Super Admin Dashboard',
        subtitle: 'Real-time overview of your entire gym network and platform health.',
        date_range: 'Last 30 days',
    },
    routes: fallbackRoutes,
    metrics: [],
    growth: [],
    recent_gyms: [],
    platform_health: [],
    billing: {
        outstanding_invoices: '$0',
        successful_payments: '0%',
        failed_payments: '0%',
        plan_distribution: [],
        total_gyms: 0,
    },
    activity: [],
    top_gyms: [],
    support_tickets: [],
    quick_actions: [],
};

const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);

const ensureArray = (value) => (Array.isArray(value) ? value : []);

export const normalizeDashboardPayload = (payload) => {
    const source = isObject(payload) ? payload : {};
    const meta = isObject(source.meta) ? source.meta : {};
    const routes = isObject(source.routes) ? source.routes : {};
    const billing = isObject(source.billing) ? source.billing : {};

    return {
        ...fallbackPayload,
        ...source,
        meta: {
            ...fallbackPayload.meta,
            ...meta,
        },
        routes: {
            ...fallbackRoutes,
            ...routes,
        },
        metrics: ensureArray(source.metrics),
        growth: ensureArray(source.growth),
        recent_gyms: ensureArray(source.recent_gyms),
        platform_health: ensureArray(source.platform_health),
        billing: {
            ...fallbackPayload.billing,
            ...billing,
            plan_distribution: ensureArray(billing.plan_distribution),
        },
        activity: ensureArray(source.activity),
        top_gyms: ensureArray(source.top_gyms),
        support_tickets: ensureArray(source.support_tickets),
        quick_actions: ensureArray(source.quick_actions),
    };
};

export const formatNumber = (value) => {
    if (typeof value === 'number') {
        return new Intl.NumberFormat('en-US').format(value);
    }

    return value ?? '';
};
