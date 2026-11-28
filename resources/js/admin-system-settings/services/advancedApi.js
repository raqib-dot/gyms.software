import { requestJson } from '../../admin-gyms/services/adminGymsApi.js';

// Route templates contain a literal `__KEY__` placeholder for the flag
// key (see AdminAdvancedSettingsController::payload).
const fill = (template, key) => String(template || '').replace('__KEY__', encodeURIComponent(key));

export const fetchAdvancedState = (url, signal) => requestJson(url, { signal });

export const saveRuntimeSettings = (url, data) => requestJson(url, { method: 'PUT', data });

export const toggleFeatureFlag = (template, key, enabled) => requestJson(fill(template, key), {
    method: 'POST',
    data: { enabled },
});

export const clearAdvancedCaches = (url, scopes) => requestJson(url, { method: 'POST', data: { scopes } });

export const warmAdvancedCaches = (url) => requestJson(url, { method: 'POST' });

export const saveJobSettings = (url, data) => requestJson(url, { method: 'PUT', data });

export const runSchedulerNow = (url) => requestJson(url, { method: 'POST' });

export const restartQueueWorkers = (url) => requestJson(url, { method: 'POST' });

export const fetchFailedJobs = (url, signal) => requestJson(url, { signal });

export const retryFailedJobs = (url, data) => requestJson(url, { method: 'POST', data });

export const deleteFailedJob = (url, uuid) => requestJson(url, { method: 'POST', data: { uuid } });

export const saveBackupSettings = (url, data) => requestJson(url, { method: 'PUT', data });

export const runBackupNow = (url) => requestJson(url, { method: 'POST' });

export const fetchBackups = (url, signal) => requestJson(url, { signal });

export const deleteBackupFile = (url, file) => requestJson(url, { method: 'POST', data: { file } });

export const saveDeveloperSettings = (url, data) => requestJson(url, { method: 'PUT', data });

export const saveGovernanceSettings = (url, data) => requestJson(url, { method: 'PUT', data });

export const previewSettingsImport = (url, document) => requestJson(url, { method: 'POST', data: { document } });

export const applySettingsImport = (url, document) => requestJson(url, { method: 'POST', data: { document } });

export const runAdvancedDiagnostics = (url) => requestJson(url, { method: 'POST' });

export const fetchEnvironmentReport = (url, signal) => requestJson(url, { signal });

export const resetAdvancedSettings = (url, confirmPhrase) => requestJson(url, {
    method: 'POST',
    data: { confirm_phrase: confirmPhrase },
});

export const disableAllFeatureFlags = (url, confirmPhrase) => requestJson(url, {
    method: 'POST',
    data: { confirm_phrase: confirmPhrase },
});

export const purgeFailedJobs = (url, confirmPhrase, olderThanDays = null) => requestJson(url, {
    method: 'POST',
    data: { confirm_phrase: confirmPhrase, older_than_days: olderThanDays },
});

export const setSafeMode = (url, { enabled, reason = '', confirmPhrase = '' }) => requestJson(url, {
    method: 'POST',
    data: { enabled, reason, confirm_phrase: confirmPhrase },
});
