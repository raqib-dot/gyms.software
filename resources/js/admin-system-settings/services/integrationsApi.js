import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

// Route templates contain a literal `__KEY__` placeholder for the
// integration key (see AdminIntegrationSettingsController::payload).
const fill = (template, key) => String(template || '').replace('__KEY__', encodeURIComponent(key));

export const fetchIntegrationsState = (url, signal) => requestJson(url, { signal });

export const saveIntegration = (template, key, data) => requestJson(fill(template, key), {
    method: 'PUT',
    data,
});

export const testIntegration = (template, key) => requestJson(fill(template, key), {
    method: 'POST',
});

export const toggleIntegration = (template, key, enabled) => requestJson(fill(template, key), {
    method: 'POST',
    data: { enabled },
});

export const fetchIntegrationLogs = (template, key, signal) => requestJson(fill(template, key), { signal });

export const disableAllIntegrations = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});

export const clearIntegrationCache = (url) => requestJson(url, { method: 'POST' });

export const revokeAllIntegrationTokens = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});

export const resetAllIntegrations = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});
