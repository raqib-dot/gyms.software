import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

export const saveSecuritySettings = (url, data) => requestJson(url, { method: 'PUT', data });

export const runSecurityScan = (url) => requestJson(url, { method: 'POST' });

export const revokeAllSessions = (url) => requestJson(url, { method: 'POST' });

export const setLockdown = (url, enabled, confirmPhrase = '', reason = '') => requestJson(url, {
    method: 'POST',
    data: { enabled, confirm_phrase: confirmPhrase, reason },
});

export const setReadOnlyMode = (url, enabled) => requestJson(url, { method: 'POST', data: { enabled } });

export const clearRememberedLogins = (url) => requestJson(url, { method: 'POST' });

export const forcePasswordReset = (url) => requestJson(url, { method: 'POST' });

export const rotateWebhookSecret = (url) => requestJson(url, { method: 'POST' });

export const saveComplianceRecord = (url, data) => requestJson(url, { method: 'PUT', data });
