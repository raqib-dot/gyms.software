import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

export const saveLocalizationSection = (url, section, data) => requestJson(url, {
    method: 'PUT',
    data: { section, ...data },
});

export const addLanguage = (url, code) => requestJson(url, { method: 'POST', data: { code } });

export const updateLanguage = (url, data) => requestJson(url, { method: 'PUT', data });

export const deleteLanguage = (url, code, confirmText) => requestJson(url, {
    method: 'DELETE',
    data: { code, confirm_text: confirmText },
});

export const fetchTranslations = (url, locale, namespace, signal) => requestJson(
    `${url}?locale=${encodeURIComponent(locale)}&namespace=${encodeURIComponent(namespace)}`,
    { signal },
);

export const saveTranslations = (url, locale, namespace, values) => requestJson(url, {
    method: 'PUT',
    data: { locale, namespace, values },
});

export const importTranslations = (url, locale, json) => requestJson(url, {
    method: 'POST',
    data: { locale, json },
});

export const syncTranslations = (url) => requestJson(url, { method: 'POST' });

export const clearTranslationCache = (url) => requestJson(url, { method: 'POST' });

export const purgeUnusedKeys = (url, confirmText) => requestJson(url, {
    method: 'POST',
    data: { confirm_text: confirmText },
});
