import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

const fill = (template, id) => String(template || '').replace('__ID__', encodeURIComponent(id));

const withQuery = (url, params) => {
    const search = new URLSearchParams();
    Object.entries(params || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== null && value !== '') {
            search.set(key, String(value));
        }
    });
    const suffix = search.toString();
    return suffix ? `${url}?${suffix}` : url;
};

export const fetchList = (url, params, signal) => requestJson(withQuery(url, params), { signal });

export const fetchState = (url, signal) => requestJson(url, { signal });

export const fetchChart = (url, range, signal) => requestJson(withQuery(url, { range }), { signal });

export const createPackage = (url, data) => requestJson(url, { method: 'POST', data });

export const updatePackage = (template, id, data) => requestJson(fill(template, id), { method: 'PUT', data });

export const deletePackage = (template, id, data) => requestJson(fill(template, id), { method: 'DELETE', data });

export const duplicatePackage = (template, id) => requestJson(fill(template, id), { method: 'POST' });

export const changePackageStatus = (template, id, action) => requestJson(fill(template, id), { method: 'POST', data: { action } });

export const makePackageDefault = (template, id) => requestJson(fill(template, id), { method: 'POST' });

export const fetchAssignments = (template, id, signal) => requestJson(fill(template, id), { signal });

export const assignGym = (template, id, gymId) => requestJson(fill(template, id), { method: 'POST', data: { gym_id: gymId } });

export const cancelAssignment = (template, id) => requestJson(fill(template, id), { method: 'DELETE' });

export const searchGyms = (url, term, signal) => requestJson(withQuery(url, { q: term }), { signal });

export const sendTestEmail = (url) => requestJson(url, { method: 'POST' });
