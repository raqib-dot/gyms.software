import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

export const saveSystemSettings = (url, data) => requestJson(url, { method: 'PUT', data });

export const setMaintenanceMode = (url, enabled) => requestJson(url, { method: 'POST', data: { enabled } });

export const clearSystemCache = (url) => requestJson(url, { method: 'POST' });

export const runMigrations = (url) => requestJson(url, { method: 'POST' });

export const fetchQueueStatus = (url, signal) => requestJson(url, { signal });

export const runHealthCheck = (url) => requestJson(url, { method: 'POST' });

export const fetchSystemEvents = (url, signal) => requestJson(url, { signal });

export const purgeSoftDeletedRows = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});
