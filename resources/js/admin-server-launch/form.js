/**
 * Form state, validation and payload mapping for the Launch New Node page.
 */

export const NAME_MAX = 24;
export const SUBDOMAIN_MAX = 80;
export const HARDWARE_MAX = 500;

export const asString = (value) => (value === null || value === undefined ? '' : String(value));

export const sanitizeName = (value) => asString(value).replace(/[^A-Za-z0-9 ]+/g, '').slice(0, NAME_MAX);
export const sanitizeSubdomain = (value) => asString(value).toLowerCase().replace(/[^a-z0-9-]+/g, '').slice(0, SUBDOMAIN_MAX);

/** Suggest a subdomain from the node name: "UK London Node 1" → "uk-london-node-1". */
export const subdomainFromName = (name) => sanitizeSubdomain(
    asString(name).trim().toLowerCase().replace(/\s+/g, '-'),
).replace(/^-+|-+$/g, '');

export const SUBDOMAIN_PATTERN = /^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/;

export const buildFormState = (defaults = {}) => ({
    name: '',
    region: '',
    node_subdomain: '',
    max_tenants: '',
    is_default_assignment: true,
    hardware_required: false,
    hardware_requirements: '',
    vultr_account_id: asString(defaults.vultr_account_id),
    vultr_region: asString(defaults.vultr_region),
    vultr_plan: asString(defaults.vultr_plan),
    vultr_os_id: asString(defaults.vultr_os_id),
    repo_owner: '',
    repo_name: '',
    repo_branch: '',
});

export const toBackendPayload = (form) => {
    const maxTenants = form.max_tenants.trim();

    return {
        name: form.name.trim(),
        region: form.region.trim(),
        node_subdomain: form.node_subdomain.trim(),
        vultr_account_id: form.vultr_account_id.trim(),
        vultr_region: form.vultr_region.trim(),
        vultr_plan: form.vultr_plan.trim(),
        vultr_os_id: form.vultr_os_id.trim(),
        is_default_assignment: Boolean(form.is_default_assignment),
        max_tenants: maxTenants === '' ? null : Number(maxTenants),
        repo_owner: form.repo_owner.trim(),
        repo_name: form.repo_name.trim(),
        repo_branch: form.repo_branch.trim(),
        hardware_required: Boolean(form.hardware_required),
        hardware_requirements: form.hardware_requirements.trim(),
    };
};

export const validateLaunchForm = (form) => {
    const errors = {};
    const add = (field, message) => {
        errors[field] = [...(errors[field] || []), message];
    };

    if (form.name.trim() === '') {
        add('name', 'Node name is required.');
    } else if (form.name.trim().length > NAME_MAX) {
        add('name', `Node name must not exceed ${NAME_MAX} characters.`);
    }

    const subdomain = form.node_subdomain.trim();
    if (subdomain === '') {
        add('node_subdomain', 'Node subdomain is required.');
    } else if (!SUBDOMAIN_PATTERN.test(subdomain)) {
        add('node_subdomain', 'Use lowercase letters, numbers and hyphens. It cannot start or end with a hyphen.');
    }

    if (form.vultr_account_id.trim() === '') {
        add('vultr_account_id', 'Select a Vultr account.');
    }
    if (form.vultr_region.trim() === '') {
        add('vultr_region', 'Select a Vultr region.');
    }
    if (form.vultr_plan.trim() === '') {
        add('vultr_plan', 'Select a Vultr plan.');
    }
    if (form.vultr_os_id.trim() === '') {
        add('vultr_os_id', 'Select a Vultr OS.');
    }

    const maxTenants = form.max_tenants.trim();
    if (maxTenants !== '') {
        const parsed = Number(maxTenants);
        if (!Number.isInteger(parsed) || parsed < 1 || parsed > 100000) {
            add('max_tenants', 'Max tenants must be a whole number between 1 and 100000.');
        }
    }
    if (form.hardware_requirements.length > HARDWARE_MAX) {
        add('hardware_requirements', `Hardware details must be ${HARDWARE_MAX} characters or fewer.`);
    }

    return errors;
};

export const FIELD_ORDER = [
    'name', 'node_subdomain', 'region', 'max_tenants',
    'vultr_account_id', 'vultr_region', 'vultr_plan', 'vultr_os_id',
    'repo_owner', 'repo_name', 'repo_branch', 'hardware_requirements',
];

export const OPTIONAL_FIELDS = ['repo_owner', 'repo_name', 'repo_branch', 'hardware_requirements'];

/** The launch is ready once identity and Vultr fields are valid. */
export const readiness = (form) => {
    const identity = [
        form.name.trim() !== '',
        SUBDOMAIN_PATTERN.test(form.node_subdomain.trim()),
    ];
    const vultr = [
        form.vultr_account_id.trim() !== '',
        form.vultr_region.trim() !== '',
        form.vultr_plan.trim() !== '',
        form.vultr_os_id.trim() !== '',
    ];
    const done = identity.filter(Boolean).length + vultr.filter(Boolean).length;
    const total = identity.length + vultr.length;

    return { done, total, ready: done === total };
};
