import { csvCell } from '../../admin-shared/csvCell.js';

const fallbackApi = {
    index: '/api/super-admin/approvals',
    summary: '/api/super-admin/approvals/summary',
    insights: '/api/super-admin/approvals/insights',
    gyms: '/api/super-admin/gyms/options',
    bulk: '/api/super-admin/approvals/bulk',
    export: '/api/super-admin/approvals/export',
};

const cleanParams = (params = {}) => Object.fromEntries(
    Object.entries(params).filter(([, value]) => value !== null && value !== undefined && value !== '')
);

export const resolveApprovalApi = (api = {}) => ({
    ...fallbackApi,
    ...api,
    bulk: api.bulk ?? api.bulk_action ?? fallbackApi.bulk,
});

export const buildQueryString = (params = {}) => {
    const query = new URLSearchParams();
    Object.entries(cleanParams(params)).forEach(([key, value]) => {
        query.set(key, String(value));
    });

    return query.toString();
};

export const withQuery = (url, params = {}) => {
    const query = buildQueryString(params);

    return query ? `${url}${url.includes('?') ? '&' : '?'}${query}` : url;
};

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const apiError = async (response) => {
    try {
        const data = await response.json();
        const errors = data?.errors ? Object.values(data.errors).flat().join(' ') : '';
        return new Error(errors || data?.message || `Request failed with ${response.status}`);
    } catch {
        return new Error(`Request failed with ${response.status}`);
    }
};

// axios rejects with "Request failed with status code 422"; the reason is in the body.
// A cancelled or unanswered request has no response and is passed on as it is.
const axiosError = (error) => {
    const data = error?.response?.data;
    const errors = data?.errors ? Object.values(data.errors).flat().join(' ') : '';
    const message = errors || data?.message;

    return message ? new Error(String(message)) : error;
};

export const getJson = async (url, params = {}, signal) => {
    const target = withQuery(url, params);

    if (window.axios?.get) {
        try {
            const response = await window.axios.get(target, { signal });
            return response.data;
        } catch (error) {
            throw axiosError(error);
        }
    }

    const response = await window.fetch(target, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
        signal,
    });

    if (!response.ok) {
        throw await apiError(response);
    }

    return response.json();
};

export const sendJson = async (url, method, body = {}, signal) => {
    if (window.axios?.request) {
        try {
            const response = await window.axios.request({ url, method, data: body, signal });
            return response.data;
        } catch (error) {
            throw axiosError(error);
        }
    }

    const response = await window.fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
        },
        credentials: 'same-origin',
        body: JSON.stringify(body),
        signal,
    });

    if (!response.ok) {
        throw await apiError(response);
    }

    return response.json();
};

export const fetchApprovalQueue = (api, filters, signal) => (
    getJson(resolveApprovalApi(api).index, filters, signal)
);

export const fetchApprovalDetail = (api, approval, signal) => {
    const resolved = resolveApprovalApi(api);
    const url = approval?.actions?.detail || `${resolved.index}/${approval?.id}`;

    return getJson(url, {}, signal);
};

export const approveApproval = (api, approval, payload, signal) => {
    const resolved = resolveApprovalApi(api);
    const url = approval?.actions?.primary?.url || approval?.actions?.approve?.url || `${resolved.index}/${approval?.id}/approve`;

    return sendJson(url, 'POST', payload, signal);
};

export const rejectApproval = (api, approval, payload, signal) => {
    const resolved = resolveApprovalApi(api);
    const url = approval?.actions?.reject?.url || `${resolved.index}/${approval?.id}/reject`;

    return sendJson(url, 'POST', payload, signal);
};

export const bulkApprovalAction = (api, payload, signal) => (
    sendJson(resolveApprovalApi(api).bulk, 'POST', payload, signal)
);

export const downloadApprovalExport = async (api, filters = {}) => {
    const url = withQuery(resolveApprovalApi(api).export, filters);
    const response = await window.fetch(url, {
        headers: { Accept: 'text/csv' },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        throw await apiError(response);
    }

    const blob = await response.blob();
    const disposition = response.headers.get('content-disposition') || '';
    const match = disposition.match(/filename="?([^"]+)"?/i);
    const filename = match?.[1] || `awaiting-approvals-${new Date().toISOString().slice(0, 10)}.csv`;
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);
};

export const exportSelectedApprovals = (approvals = []) => {
    const rows = [
        ['Name', 'Email', 'Role', 'Gym', 'Plan', 'Status', 'Risk', 'Submitted'],
        ...approvals.map((approval) => [
            approval.user?.name,
            approval.user?.email,
            approval.role_label,
            approval.gym?.name ?? '-',
            approval.gym?.plan_name ?? 'Not assigned',
            approval.status_label,
            approval.risk_label,
            approval.submitted_label,
        ]),
    ];
    const csv = rows
        .map((row) => row.map((cell) => `"${String(csvCell(cell) ?? '').replaceAll('"', '""')}"`).join(','))
        .join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = `awaiting-approvals-selected-${new Date().toISOString().slice(0, 10)}.csv`;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);
};

export const syncApprovalUrl = (baseUrl, filters = {}) => {
    const nextUrl = withQuery(baseUrl || window.location.pathname, {
        search: filters.q,
        role: filters.role,
        gym_id: filters.gym_id,
        status: filters.status,
        risk: filters.risk,
        sort: filters.sort && filters.sort !== 'newest' ? filters.sort : '',
        page: filters.page > 1 ? filters.page : '',
        per_page: filters.per_page && filters.per_page !== 5 ? filters.per_page : '',
    });

    window.history.replaceState({}, '', nextUrl);
};
