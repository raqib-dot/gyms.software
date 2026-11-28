import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

export const saveSmsSection = (url, section, data) => requestJson(url, {
    method: 'PUT',
    data: { section, ...data },
});

export const testSmsConnection = (url) => requestJson(url, { method: 'POST' });

export const fetchSmsOverview = (url, days, signal) => requestJson(
    `${url}?days=${encodeURIComponent(days)}`,
    { signal },
);

export const fetchSmsTemplateDetail = (url, uuid, signal) => requestJson(
    `${url}?uuid=${encodeURIComponent(uuid)}`,
    { signal },
);

export const setSmsOutboundDisabled = (url, disabled, confirmText) => requestJson(url, {
    method: 'POST',
    data: { disabled, confirm_text: confirmText },
});

export const clearSmsLogs = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});

export const deleteSmsTemplates = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});

export const resetSmsSettings = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});
