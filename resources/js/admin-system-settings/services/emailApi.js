import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

export const saveEmailSection = (url, section, data) => requestJson(url, {
    method: 'PUT',
    data: { section, ...data },
});

export const testSmtpConnection = (url) => requestJson(url, { method: 'POST' });

export const checkEmailAuthentication = (url) => requestJson(url, { method: 'POST' });

export const fetchTemplateDetail = (url, key, signal) => requestJson(
    `${url}?key=${encodeURIComponent(key)}`,
    { signal },
);

export const setOutboundDisabled = (url, disabled, confirmText) => requestJson(url, {
    method: 'POST',
    data: { disabled, confirm_text: confirmText },
});

export const clearEmailLogs = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});

export const resetEmailSettings = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});
