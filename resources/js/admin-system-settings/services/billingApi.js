import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

export const saveBillingSection = (url, section, data) => requestJson(url, {
    method: 'PUT',
    data: { section, ...data },
});

export const testBillingConnection = (url) => requestJson(url, { method: 'POST' });

export const fetchBillingOverview = (url, days, signal) => requestJson(
    `${url}?days=${encodeURIComponent(days)}`,
    { signal },
);

export const setBillingServiceDisabled = (url, disabled, confirmText) => requestJson(url, {
    method: 'POST',
    data: { disabled, confirm_text: confirmText },
});

export const clearBillingFailures = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});

export const resetBillingSettings = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});
