import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

export const saveMaintenanceSection = (url, section, data) => requestJson(url, {
    method: 'PUT',
    data: { section, ...data },
});

export const runMaintenancePreflight = (url) => requestJson(url, { method: 'POST' });

export const createMaintenanceBackup = (url) => requestJson(url, { method: 'POST' });

export const setQueuePaused = (url, paused) => requestJson(url, { method: 'POST', data: { paused } });

export const sendTestNotice = (url) => requestJson(url, { method: 'POST' });

export const rotateBypassToken = (url) => requestJson(url, { method: 'POST' });

export const revokeBypassToken = (url) => requestJson(url, { method: 'POST' });

export const forceEnterMaintenance = (url, confirmPhrase = '') => requestJson(url, {
    method: 'POST',
    data: { confirm_phrase: confirmPhrase },
});
