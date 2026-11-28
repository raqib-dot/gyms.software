import React, { useEffect, useMemo, useState } from 'react';
import ConfirmationModal from '../ConfirmationModal.jsx';
import { Badge, Spinner, showToast } from '../ui.jsx';
import AdvancedOverview from './AdvancedOverview.jsx';
import { FeatureFlagsCard, PerformanceCachingCard, RuntimeEnvironmentCard } from './AdvancedCards.jsx';
import {
    BackupsRetentionCard,
    DataGovernanceCard,
    DeveloperApiCard,
    ImportExportCard,
    SchedulerJobsCard,
} from './AdvancedOpsCards.jsx';
import {
    AdvancedHealthCard,
    DeveloperShortcutsCard,
    RecentAdvancedActivityCard,
    SafeModeBanner,
    SystemResourcesCard,
} from './AdvancedRail.jsx';
import { BackupsDrawer, FailedJobsDrawer, FlagManagerDrawer } from './AdvancedDrawers.jsx';
import AdvancedDangerZone from './AdvancedDangerZone.jsx';
import QueueStatusModal from '../QueueStatusModal.jsx';
import { formatDateTime } from './advancedShared.jsx';
import {
    applySettingsImport,
    clearAdvancedCaches,
    deleteBackupFile,
    deleteFailedJob,
    disableAllFeatureFlags,
    fetchBackups,
    fetchEnvironmentReport,
    fetchFailedJobs,
    previewSettingsImport,
    purgeFailedJobs,
    resetAdvancedSettings,
    restartQueueWorkers,
    retryFailedJobs,
    runAdvancedDiagnostics,
    runBackupNow,
    runSchedulerNow,
    saveBackupSettings,
    saveDeveloperSettings,
    saveGovernanceSettings,
    saveJobSettings,
    saveRuntimeSettings,
    setSafeMode,
    toggleFeatureFlag,
    warmAdvancedCaches,
} from '../../services/advancedApi.js';

const serialise = (value) => JSON.stringify(value, Object.keys(value).sort());

const buildForms = (tab) => ({
    runtime: {
        debug_mode: Boolean(tab.runtime?.debugMode),
        read_only: Boolean(tab.runtime?.readOnly),
        log_level: String(tab.runtime?.logLevel || 'info'),
    },
    jobs: {
        job_timeout: String(tab.jobs?.settings?.job_timeout ?? 60),
        retry_attempts: String(tab.jobs?.settings?.retry_attempts ?? 5),
        backoff_strategy: String(tab.jobs?.settings?.backoff_strategy || 'fixed'),
        auto_restart: Boolean(tab.jobs?.settings?.auto_restart),
    },
    backups: {
        daily_enabled: Boolean(tab.backups?.settings?.daily_enabled),
        time: String(tab.backups?.settings?.time || '02:10'),
        retention_days: String(tab.backups?.settings?.retention_days ?? 30),
        encrypt: Boolean(tab.backups?.settings?.encrypt),
    },
    developer: {
        rate_limiter_enabled: Boolean(tab.developer?.rateLimiter?.enabled),
        rate_limiter_mode: String(tab.developer?.rateLimiter?.mode || 'balanced'),
        rate_limit_per_minute: String(tab.developer?.rateLimiter?.perMinute ?? 120),
    },
    governance: {
        audit_retention_days: String(tab.governance?.auditRetentionDays ?? 90),
    },
});

export default function AdvancedTab({ advancedTab }) {
    const routes = advancedTab.routes || {};
    const confirmPhrases = advancedTab.confirmPhrases || {};

    const [state, setState] = useState(advancedTab);
    const [forms, setForms] = useState(() => buildForms(advancedTab));
    const [initialForms, setInitialForms] = useState(() => buildForms(advancedTab));
    const [errors, setErrors] = useState({});
    const [pending, setPending] = useState({});
    const [modal, setModal] = useState(null);
    const [confirmText, setConfirmText] = useState('');
    const [safeModeReason, setSafeModeReason] = useState('');
    const [cacheScopes, setCacheScopes] = useState({ application: true, config: true, routes: false, views: true });

    const [failedJobsOpen, setFailedJobsOpen] = useState(false);
    const [failedJobsData, setFailedJobsData] = useState(null);
    const [failedJobsLoading, setFailedJobsLoading] = useState(false);

    const [backupsOpen, setBackupsOpen] = useState(false);
    const [backupsList, setBackupsList] = useState(null);
    const [backupsLoading, setBackupsLoading] = useState(false);

    const [flagsOpen, setFlagsOpen] = useState(false);
    const [queueModalOpen, setQueueModalOpen] = useState(false);

    const [importText, setImportText] = useState('');
    const [importPreview, setImportPreview] = useState(null);
    const [diagnostics, setDiagnostics] = useState(null);
    const [environmentReport, setEnvironmentReport] = useState(null);
    const [schedulerResult, setSchedulerResult] = useState(null);

    const dirty = useMemo(() => ({
        runtime: serialise(forms.runtime) !== serialise(initialForms.runtime),
        jobs: serialise(forms.jobs) !== serialise(initialForms.jobs),
        backups: serialise(forms.backups) !== serialise(initialForms.backups),
        developer: serialise(forms.developer) !== serialise(initialForms.developer),
        governance: serialise(forms.governance) !== serialise(initialForms.governance),
    }), [forms, initialForms]);

    const anyDirty = Object.values(dirty).some(Boolean);

    useEffect(() => {
        const onBeforeUnload = (event) => {
            if (!anyDirty) {
                return;
            }
            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', onBeforeUnload);
        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [anyDirty]);

    const setPendingFlag = (key, value) => setPending((current) => ({ ...current, [key]: value }));

    const setField = (section, name, value) => {
        if (section === 'runtime' && name === 'debug_mode' && value && state.environment?.isProduction) {
            setModal({ type: 'debug-confirm' });
            return;
        }

        setForms((current) => ({ ...current, [section]: { ...current[section], [name]: value } }));
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const next = { ...current };
            delete next[name];
            return next;
        });
    };

    /**
     * Merge fresh server state. Forms are only rebuilt for the sections
     * listed, so unsaved edits in other cards are preserved.
     */
    const applyFresh = (fresh, resetSections = []) => {
        if (!fresh) {
            return;
        }

        setState(fresh);
        if (resetSections.length > 0) {
            const rebuilt = buildForms(fresh);
            setForms((current) => {
                const next = { ...current };
                resetSections.forEach((section) => {
                    next[section] = rebuilt[section];
                });
                return next;
            });
            setInitialForms((current) => {
                const next = { ...current };
                resetSections.forEach((section) => {
                    next[section] = rebuilt[section];
                });
                return next;
            });
        }
    };

    const runAction = async (key, action, { onSuccess, errorFallback = 'The action failed.' } = {}) => {
        if (pending[key]) {
            return;
        }

        setPendingFlag(key, true);
        try {
            const response = await action();
            onSuccess?.(response);
        } catch (error) {
            setErrors((current) => ({ ...current, ...(error?.errors || {}) }));
            showToast(error?.message || errorFallback, 'error');
        } finally {
            setPendingFlag(key, false);
        }
    };

    // ---------------------------------------------------------------
    // Section saves
    // ---------------------------------------------------------------

    const saveSection = (section) => {
        const savers = {
            runtime: () => saveRuntimeSettings(routes.runtime, {
                debug_mode: forms.runtime.debug_mode,
                read_only: forms.runtime.read_only,
                log_level: forms.runtime.log_level,
            }),
            jobs: () => saveJobSettings(routes.jobs, {
                job_timeout: Number(forms.jobs.job_timeout),
                retry_attempts: Number(forms.jobs.retry_attempts),
                backoff_strategy: forms.jobs.backoff_strategy,
                auto_restart: forms.jobs.auto_restart,
            }),
            backups: () => saveBackupSettings(routes.backups, {
                daily_enabled: forms.backups.daily_enabled,
                time: forms.backups.time,
                retention_days: Number(forms.backups.retention_days),
                encrypt: forms.backups.encrypt,
            }),
            developer: () => saveDeveloperSettings(routes.developer, {
                rate_limiter_enabled: forms.developer.rate_limiter_enabled,
                rate_limiter_mode: forms.developer.rate_limiter_mode,
                rate_limit_per_minute: forms.developer.rate_limiter_mode === 'custom'
                    ? Number(forms.developer.rate_limit_per_minute)
                    : null,
            }),
            governance: () => saveGovernanceSettings(routes.governance, {
                audit_retention_days: Number(forms.governance.audit_retention_days),
            }),
        };

        void runAction(`save:${section}`, savers[section], {
            errorFallback: 'The settings could not be saved.',
            onSuccess: (response) => {
                applyFresh(response?.advancedTab, [section]);
                showToast(response?.message || 'Settings saved.');
            },
        });
    };

    // ---------------------------------------------------------------
    // Feature flags
    // ---------------------------------------------------------------

    const handleFlagToggle = (flag, enabled) => {
        if (enabled && flag.experimental && state.environment?.isProduction) {
            setModal({ type: 'flag-experimental', flag });
            return;
        }

        void runAction(`flag:${flag.key}`, () => toggleFeatureFlag(routes.flagToggle, flag.key, enabled), {
            errorFallback: 'The flag could not be updated.',
            onSuccess: (response) => {
                applyFresh(response?.advancedTab);
                showToast(response?.message || 'Flag updated.');
            },
        });
    };

    // ---------------------------------------------------------------
    // Failed jobs drawer
    // ---------------------------------------------------------------

    const loadFailedJobs = async () => {
        setFailedJobsLoading(true);
        try {
            setFailedJobsData(await fetchFailedJobs(routes.failedJobs));
        } catch (error) {
            showToast(error?.message || 'Failed jobs could not be loaded.', 'error');
        } finally {
            setFailedJobsLoading(false);
        }
    };

    const openFailedJobs = () => {
        setFailedJobsOpen(true);
        void loadFailedJobs();
    };

    const handleRetryFailed = (uuid) => runAction(`retry:${uuid}`, () => retryFailedJobs(routes.failedJobsRetry, { uuid }), {
        onSuccess: (response) => {
            showToast(response?.message || 'Job retried.');
            applyFresh(response?.advancedTab);
            void loadFailedJobs();
        },
    });

    const handleRetryAllFailed = () => runAction('retryAll', () => retryFailedJobs(routes.failedJobsRetry, { all: true }), {
        onSuccess: (response) => {
            showToast(response?.message || 'All failed jobs retried.');
            applyFresh(response?.advancedTab);
            void loadFailedJobs();
        },
    });

    const handleDeleteFailed = (uuid) => runAction(`delete:${uuid}`, () => deleteFailedJob(routes.failedJobsDelete, uuid), {
        onSuccess: (response) => {
            showToast(response?.message || 'Job deleted.');
            applyFresh(response?.advancedTab);
            void loadFailedJobs();
        },
    });

    // ---------------------------------------------------------------
    // Backups drawer
    // ---------------------------------------------------------------

    const openBackups = async () => {
        setBackupsOpen(true);
        setBackupsLoading(true);
        try {
            const response = await fetchBackups(routes.backupsList);
            setBackupsList(response?.backups || []);
        } catch (error) {
            showToast(error?.message || 'Backups could not be loaded.', 'error');
        } finally {
            setBackupsLoading(false);
        }
    };

    const handleDeleteBackup = (file) => runAction(`deleteBackup:${file}`, () => deleteBackupFile(routes.backupsDelete, file), {
        onSuccess: (response) => {
            showToast(response?.message || 'Backup deleted.');
            setBackupsList(response?.backups || []);
            applyFresh(response?.advancedTab);
        },
    });

    // ---------------------------------------------------------------
    // Dialog-driven operations
    // ---------------------------------------------------------------

    const closeModal = () => {
        setModal(null);
        setConfirmText('');
        setSafeModeReason('');
        setImportPreview(null);
        setImportText('');
    };

    const confirmClearCache = () => {
        const scopes = Object.keys(cacheScopes).filter((scope) => cacheScopes[scope]);
        if (scopes.length === 0) {
            showToast('Pick at least one cache to clear.', 'error');
            return;
        }

        void runAction('clearCache', () => clearAdvancedCaches(routes.cacheClear, scopes), {
            onSuccess: (response) => {
                applyFresh(response?.advancedTab);
                showToast(response?.message || 'Caches cleared.');
                closeModal();
            },
        });
    };

    const handleWarmCache = () => runAction('warmCache', () => warmAdvancedCaches(routes.cacheWarm), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab);
            showToast(response?.message || 'Caches warmed.');
        },
    });

    const confirmRunScheduler = () => runAction('runScheduler', () => runSchedulerNow(routes.schedulerRun), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab);
            setSchedulerResult(response);
            setModal({ type: 'scheduler-result' });
        },
    });

    const confirmRestartWorkers = () => runAction('restartWorkers', () => restartQueueWorkers(routes.workersRestart), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab);
            showToast(response?.message || 'Workers restarting.');
            closeModal();
        },
    });

    const confirmRunBackup = () => runAction('runBackup', () => runBackupNow(routes.backupsRun), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab);
            showToast(response?.message || 'Backup completed.');
            closeModal();
        },
    });

    const handleDiagnostics = () => runAction('diagnostics', () => runAdvancedDiagnostics(routes.diagnostics), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab);
            setDiagnostics(response);
            setModal({ type: 'diagnostics' });
        },
    });

    const handleEnvironmentReport = () => runAction('envReport', () => fetchEnvironmentReport(routes.environmentReport), {
        onSuccess: (response) => {
            setEnvironmentReport(response?.report || null);
            setModal({ type: 'environment-report' });
        },
    });

    // ---------------------------------------------------------------
    // Settings import
    // ---------------------------------------------------------------

    const handleImportFile = (file) => {
        if (!file) {
            return;
        }
        if (file.size > 64 * 1024) {
            showToast('Settings files are small JSON documents — this file is too large.', 'error');
            return;
        }

        const reader = new FileReader();
        reader.onload = () => {
            const text = String(reader.result || '');
            setImportText(text);
            void runAction('importPreview', () => previewSettingsImport(routes.importPreview, text), {
                errorFallback: 'The file could not be read as a settings export.',
                onSuccess: (response) => setImportPreview(response?.preview || null),
            });
        };
        reader.readAsText(file);
    };

    const confirmImportApply = () => runAction('importApply', () => applySettingsImport(routes.importApply, importText), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab, ['runtime', 'jobs', 'backups', 'developer', 'governance']);
            showToast(response?.message || 'Settings imported.');
            closeModal();
        },
    });

    // ---------------------------------------------------------------
    // Danger zone
    // ---------------------------------------------------------------

    const openDanger = (key) => {
        setConfirmText('');
        setSafeModeReason('');
        if (key === 'safe-mode' && state.safeMode?.enabled) {
            setModal({ type: 'safe-mode-exit' });
            return;
        }
        setModal({ type: `danger-${key}` });
    };

    const confirmDangerReset = () => runAction('dangerReset', () => resetAdvancedSettings(routes.dangerReset, confirmText.trim()), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab, ['runtime', 'jobs', 'backups', 'developer', 'governance']);
            showToast(response?.message || 'Advanced settings reset.');
            closeModal();
        },
    });

    const confirmDangerDisableFlags = () => runAction('dangerDisableFlags', () => disableAllFeatureFlags(routes.dangerDisableFlags, confirmText.trim()), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab);
            showToast(response?.message || 'Feature flags disabled.');
            closeModal();
        },
    });

    const confirmDangerPurgeFailed = () => runAction('dangerPurgeFailed', () => purgeFailedJobs(routes.dangerPurgeFailed, confirmText.trim()), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab);
            showToast(response?.message || 'Failed jobs purged.');
            closeModal();
            if (failedJobsOpen) {
                void loadFailedJobs();
            }
        },
    });

    const confirmSafeMode = (enabled) => runAction('dangerSafeMode', () => setSafeMode(routes.dangerSafeMode, {
        enabled,
        reason: safeModeReason.trim(),
        confirmPhrase: confirmText.trim(),
    }), {
        onSuccess: (response) => {
            applyFresh(response?.advancedTab);
            showToast(response?.message || 'Safe Mode updated.');
            closeModal();
        },
    });

    // ---------------------------------------------------------------
    // Render
    // ---------------------------------------------------------------

    const flags = state.flags || [];
    const managed = state.managed || {};

    return (
        <>
            <div className="sys-main-column sys-adv-column">
                <SafeModeBanner
                    safeMode={state.safeMode}
                    pending={Boolean(pending.dangerSafeMode)}
                    onExit={() => setModal({ type: 'safe-mode-exit' })}
                />

                <AdvancedOverview
                    overview={state.overview || {}}
                    onOpenFlags={() => setFlagsOpen(true)}
                    onOpenFailedJobs={openFailedJobs}
                    errorReportsUrl={routes.errorReports}
                />

                <div className="sys-layout is-advanced sys-adv-layout">
                    <div className="sys-main-column">
                        <div className="sys-adv-grid">
                            <RuntimeEnvironmentCard
                                environment={state.environment || {}}
                                runtime={state.runtime || {}}
                                form={forms.runtime}
                                setField={setField}
                                dirty={dirty.runtime}
                                saving={Boolean(pending['save:runtime'])}
                                errors={errors}
                                onSave={() => saveSection('runtime')}
                            />
                            <FeatureFlagsCard
                                flags={flags}
                                pending={pending}
                                onToggle={handleFlagToggle}
                                onManage={() => setFlagsOpen(true)}
                            />
                            <PerformanceCachingCard
                                performance={state.performance || {}}
                                managed={managed}
                                pending={pending}
                                onClearCache={() => setModal({ type: 'clear-cache' })}
                                onWarmCache={handleWarmCache}
                                onRebuildAssets={() => setModal({ type: 'rebuild-assets' })}
                            />
                            <SchedulerJobsCard
                                jobs={state.jobs || {}}
                                form={forms.jobs}
                                setField={setField}
                                dirty={dirty.jobs}
                                saving={Boolean(pending['save:jobs'])}
                                errors={errors}
                                pending={pending}
                                onSave={() => saveSection('jobs')}
                                onRunScheduler={() => setModal({ type: 'run-scheduler' })}
                                onRestartWorkers={() => setModal({ type: 'restart-workers' })}
                                onViewFailedJobs={openFailedJobs}
                            />
                            <BackupsRetentionCard
                                backups={state.backups || {}}
                                managed={managed}
                                form={forms.backups}
                                setField={setField}
                                dirty={dirty.backups}
                                saving={Boolean(pending['save:backups'])}
                                errors={errors}
                                pending={pending}
                                onSave={() => saveSection('backups')}
                                onRunBackup={() => setModal({ type: 'run-backup' })}
                                onViewBackups={openBackups}
                            />
                            <DeveloperApiCard
                                developer={state.developer || {}}
                                managed={managed}
                                form={forms.developer}
                                setField={setField}
                                dirty={dirty.developer}
                                saving={Boolean(pending['save:developer'])}
                                errors={errors}
                                onSave={() => saveSection('developer')}
                                routes={routes}
                            />
                        </div>

                        <div className="sys-adv-utility-grid">
                            <DataGovernanceCard
                                form={forms.governance}
                                setField={setField}
                                dirty={dirty.governance}
                                saving={Boolean(pending['save:governance'])}
                                errors={errors}
                                managed={managed}
                                onSave={() => saveSection('governance')}
                                routes={routes}
                            />
                            <ImportExportCard
                                managed={managed}
                                pending={pending}
                                onImport={() => setModal({ type: 'import' })}
                                onDiagnostics={handleDiagnostics}
                                routes={routes}
                            />
                        </div>
                    </div>

                    <aside className="sys-side-column" aria-label="Advanced status">
                        <AdvancedHealthCard
                            health={state.health}
                            onViewReport={() => setModal({ type: 'health-report' })}
                        />
                        <RecentAdvancedActivityCard activity={state.activity} viewAllUrl={routes.eventsIndex} />
                        <SystemResourcesCard resources={state.resources || {}} />
                        <DeveloperShortcutsCard
                            routes={routes}
                            managed={managed}
                            onInspectQueue={() => setQueueModalOpen(true)}
                            onEnvironmentReport={handleEnvironmentReport}
                        />
                    </aside>
                </div>

                <AdvancedDangerZone
                    pending={pending}
                    safeMode={state.safeMode}
                    failedJobs={state.jobs?.failedJobs}
                    onAction={openDanger}
                />
            </div>

            <FailedJobsDrawer
                open={failedJobsOpen}
                data={failedJobsData}
                loading={failedJobsLoading}
                pending={pending}
                onClose={() => setFailedJobsOpen(false)}
                onRetry={handleRetryFailed}
                onRetryAll={handleRetryAllFailed}
                onDelete={handleDeleteFailed}
                onPurge={() => {
                    setConfirmText('');
                    setModal({ type: 'danger-purge-failed' });
                }}
            />

            <BackupsDrawer
                open={backupsOpen}
                backups={backupsList}
                loading={backupsLoading}
                pending={pending}
                onClose={() => setBackupsOpen(false)}
                onDelete={handleDeleteBackup}
            />

            <FlagManagerDrawer
                open={flagsOpen}
                flags={flags}
                pending={pending}
                onClose={() => setFlagsOpen(false)}
                onToggle={handleFlagToggle}
            />

            <QueueStatusModal
                open={queueModalOpen}
                url={routes.queueStatus}
                links={{}}
                onClose={() => setQueueModalOpen(false)}
            />

            {/* ------------------------------------------------------ */}
            {/* Confirmation and result dialogs                        */}
            {/* ------------------------------------------------------ */}

            <ConfirmationModal
                open={modal?.type === 'debug-confirm'}
                title="Enable App Debug in Production"
                confirmLabel="Enable Debug"
                tone="danger"
                onCancel={closeModal}
                onConfirm={() => {
                    setForms((current) => ({ ...current, runtime: { ...current.runtime, debug_mode: true } }));
                    closeModal();
                }}
            >
                <p>
                    Debug pages can expose file paths, queries and other sensitive information to anyone who
                    triggers an error. Only enable this briefly while investigating a problem, and turn it off
                    again as soon as you are done. The change is recorded in the audit log when you save.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'flag-experimental'}
                title={`Enable ${modal?.flag?.label || 'Experimental Flag'} in Production`}
                confirmLabel="Enable Flag"
                tone="danger"
                onCancel={closeModal}
                onConfirm={() => {
                    const flag = modal?.flag;
                    closeModal();
                    if (flag) {
                        void runAction(`flag:${flag.key}`, () => toggleFeatureFlag(routes.flagToggle, flag.key, true), {
                            onSuccess: (response) => {
                                applyFresh(response?.advancedTab);
                                showToast(response?.message || 'Flag enabled.');
                            },
                        });
                    }
                }}
            >
                <p>
                    This flag is experimental. Enabling it in production affects every tenant immediately. You can
                    switch it off again at any time, and the change is audited.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'clear-cache'}
                title="Clear Cache"
                confirmLabel="Clear Selected Caches"
                tone="danger"
                loading={Boolean(pending.clearCache)}
                onCancel={closeModal}
                onConfirm={confirmClearCache}
            >
                <p>Pick which caches to clear. Sessions are never touched by this action.</p>
                <div className="sys-adv-scope-list">
                    {[
                        ['application', 'Application cache (settings, computed data)'],
                        ['config', 'Configuration cache'],
                        ['routes', 'Route cache'],
                        ['views', 'Compiled Blade views'],
                    ].map(([scope, label]) => (
                        <label key={scope} className="sys-adv-scope">
                            <input
                                type="checkbox"
                                checked={Boolean(cacheScopes[scope])}
                                onChange={(event) => setCacheScopes((current) => ({ ...current, [scope]: event.target.checked }))}
                            />
                            <span>{label}</span>
                        </label>
                    ))}
                </div>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'rebuild-assets'}
                title="Rebuild Assets"
                confirmLabel="Understood"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                <p>{managed.assetRebuild}</p>
                <p>
                    The current build is{' '}
                    <strong>{state.performance?.assetVersion?.hash || 'not deployed yet'}</strong>
                    {state.performance?.assetVersion?.builtAt
                        ? ` from ${formatDateTime(state.performance.assetVersion.builtAt)}`
                        : ''}
                    . Deploying a new release replaces it automatically.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'run-scheduler'}
                title="Run Scheduler Now"
                confirmLabel="Run Scheduler"
                loading={Boolean(pending.runScheduler)}
                onCancel={closeModal}
                onConfirm={confirmRunScheduler}
            >
                <p>
                    This runs <code>schedule:run</code> immediately: every task that is due at this minute
                    executes now, exactly as the server cron would run it. Tasks that are not due are skipped.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'scheduler-result'}
                title="Scheduler Run Finished"
                confirmLabel="Close"
                onCancel={() => { setModal(null); setSchedulerResult(null); }}
                onConfirm={() => { setModal(null); setSchedulerResult(null); }}
            >
                <p>{schedulerResult?.message}</p>
                {schedulerResult?.output ? (
                    <pre className="sys-adv-output">{schedulerResult.output}</pre>
                ) : (
                    <p className="sys-adv-note">No tasks were due, so the scheduler produced no output.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'restart-workers'}
                title="Restart Workers"
                confirmLabel="Restart Workers"
                loading={Boolean(pending.restartWorkers)}
                onCancel={closeModal}
                onConfirm={confirmRestartWorkers}
            >
                <p>
                    Every queue worker finishes the job it is currently running, then exits gracefully. The
                    scheduler starts a fresh worker within a minute, so queued jobs are only briefly delayed.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'run-backup'}
                title="Run Backup Now"
                confirmLabel="Run Backup"
                loading={Boolean(pending.runBackup)}
                onCancel={closeModal}
                onConfirm={confirmRunBackup}
            >
                <p>
                    Creates a platform registry backup (settings, server nodes and gym records) on local server
                    storage{forms.backups.encrypt ? ', encrypted with the application key' : ''}. Tenant databases
                    and uploads are not part of this backup.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'diagnostics'}
                title="System Diagnostics"
                confirmLabel="Close"
                onCancel={() => { setModal(null); setDiagnostics(null); }}
                onConfirm={() => { setModal(null); setDiagnostics(null); }}
            >
                {diagnostics?.checks?.length ? (
                    <ul className="sys-eml-report-list">
                        {diagnostics.checks.map((check) => (
                            <li key={check.key} className={`is-${check.status}`}>
                                <div className="sys-eml-report-head">
                                    <strong>{check.label}</strong>
                                    <Badge tone={check.status === 'pass' ? 'green' : (check.status === 'warn' ? 'amber' : 'red')}>
                                        {check.status === 'pass' ? 'Pass' : (check.status === 'warn' ? 'Check' : 'Fail')}
                                    </Badge>
                                </div>
                                <p>{check.message}</p>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p>No diagnostic results.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'environment-report'}
                title="Environment Report"
                confirmLabel="Close"
                onCancel={() => { setModal(null); setEnvironmentReport(null); }}
                onConfirm={() => { setModal(null); setEnvironmentReport(null); }}
            >
                {environmentReport ? (
                    <ul className="sys-adv-env-report">
                        {Object.entries({
                            'Environment': environmentReport.environment,
                            'PHP': environmentReport.phpVersion,
                            'Laravel': environmentReport.laravelVersion,
                            'Cluster role': environmentReport.clusterRole,
                            'Queue driver': environmentReport.queueDriver,
                            'Cache driver': environmentReport.cacheDriver,
                            'Session driver': environmentReport.sessionDriver,
                            'Storage driver': environmentReport.storageDriver,
                            'Log channel': `${environmentReport.logChannel} (${environmentReport.logLevel})`,
                            'Build version': environmentReport.buildVersion || 'No production build',
                            'Config cached': environmentReport.configCached ? 'Yes' : 'No',
                            'Routes cached': environmentReport.routesCached ? 'Yes' : 'No',
                            'Debug': environmentReport.debug ? 'On' : 'Off',
                            'Timezone': environmentReport.timezone,
                            'Extensions': (environmentReport.extensions || []).join(', '),
                        }).map(([label, value]) => (
                            <li key={label}><span>{label}</span><em>{String(value)}</em></li>
                        ))}
                    </ul>
                ) : (
                    <p><Spinner size={14} /> Loading…</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'health-report'}
                title="Advanced Health Report"
                confirmLabel="Close"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                {(state.health?.checks || []).length > 0 ? (
                    <ul className="sys-eml-report-list">
                        {state.health.checks.map((check) => (
                            <li key={check.key} className={`is-${check.status}`}>
                                <div className="sys-eml-report-head">
                                    <strong>{check.label}</strong>
                                    <Badge tone={check.status === 'pass' ? 'green' : (check.status === 'warn' ? 'amber' : 'red')}>
                                        {check.status === 'pass' ? 'Healthy' : (check.status === 'warn' ? 'Warning' : 'Critical')}
                                    </Badge>
                                </div>
                                <p>{check.message}</p>
                                <small>Weight in score: {check.weight}%</small>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p>Health has not been computed yet.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'import'}
                title="Import Settings"
                confirmLabel="Apply Import"
                tone="danger"
                loading={Boolean(pending.importApply)}
                confirmDisabled={!importPreview || (importPreview.invalid || []).length > 0
                    || ((importPreview.added || []).length + (importPreview.changed || []).length) === 0}
                onCancel={closeModal}
                onConfirm={confirmImportApply}
            >
                <p>
                    Upload a settings export (JSON). The file is validated and shown as a dry run first — nothing
                    is written until you apply. Secrets are never part of these files.
                </p>
                <input
                    type="file"
                    accept="application/json,.json"
                    aria-label="Settings file"
                    onChange={(event) => handleImportFile(event.target.files?.[0])}
                />
                {pending.importPreview ? <p className="sys-adv-note"><Spinner size={13} /> Validating…</p> : null}
                {importPreview ? (
                    <div className="sys-adv-import-preview">
                        <p>
                            <Badge tone="green">{(importPreview.added || []).length} added</Badge>{' '}
                            <Badge tone="blue">{(importPreview.changed || []).length} changed</Badge>{' '}
                            <Badge tone="neutral">{(importPreview.unchanged || []).length} unchanged</Badge>{' '}
                            <Badge tone="red">{(importPreview.invalid || []).length} invalid</Badge>{' '}
                            <Badge tone="amber">{(importPreview.unknown || []).length} unknown</Badge>
                        </p>
                        {[...(importPreview.added || []), ...(importPreview.changed || [])].map((row) => (
                            <p key={row.key} className="sys-adv-import-row">
                                <code>{row.label}</code>: {String(row.current)} → <strong>{String(row.incoming)}</strong>
                            </p>
                        ))}
                        {(importPreview.invalid || []).map((row) => (
                            <p key={row.key} className="sys-adv-import-row is-invalid">
                                <code>{row.label}</code>: {row.error}
                            </p>
                        ))}
                    </div>
                ) : null}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'danger-reset'}
                title="Reset Advanced Settings"
                confirmLabel="Reset Settings"
                tone="danger"
                loading={Boolean(pending.dangerReset)}
                confirmDisabled={confirmText.trim().toUpperCase() !== confirmPhrases.reset}
                onCancel={closeModal}
                onConfirm={confirmDangerReset}
            >
                <p>
                    Every setting managed on this tab returns to its default: queue timeouts and retries, backup
                    schedule and retention, and the Safe Mode state. Environment-managed values (debug, drivers)
                    and settings owned by other tabs are not touched. The previous values are stored in the audit
                    log.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type {confirmPhrases.reset} to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder={confirmPhrases.reset}
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'danger-disable-flags'}
                title="Disable All Feature Flags"
                confirmLabel="Disable All"
                tone="danger"
                loading={Boolean(pending.dangerDisableFlags)}
                confirmDisabled={confirmText.trim().toUpperCase() !== confirmPhrases.disableFlags}
                onCancel={closeModal}
                onConfirm={confirmDangerDisableFlags}
            >
                <p>These flags will be switched off for every tenant:</p>
                <ul className="sys-adv-affected-list">
                    {flags.filter((flag) => flag.canToggle && !flag.core).map((flag) => (
                        <li key={flag.key}>
                            {flag.label}
                            {!flag.enabled ? <Badge tone="neutral">already off</Badge> : null}
                        </li>
                    ))}
                </ul>
                <p>
                    Core flags (background queue processing) and flags managed from other pages are kept. The
                    previous state is stored in the audit log so it can be restored.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type {confirmPhrases.disableFlags} to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder={confirmPhrases.disableFlags}
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'danger-purge-failed'}
                title="Purge Failed Jobs"
                confirmLabel="Purge Jobs"
                tone="danger"
                loading={Boolean(pending.dangerPurgeFailed)}
                confirmDisabled={confirmText.trim().toUpperCase() !== confirmPhrases.purgeFailed}
                onCancel={closeModal}
                onConfirm={confirmDangerPurgeFailed}
            >
                <p>
                    Permanently deletes {state.jobs?.failedJobs ?? 'all'} failed job(s). They can no longer be
                    retried. Jobs that are queued or currently running are not affected, and the audit trail of
                    this purge is kept.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type {confirmPhrases.purgeFailed} to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder={confirmPhrases.purgeFailed}
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'danger-safe-mode'}
                title="Enable Emergency Safe Mode"
                confirmLabel="Enable Safe Mode"
                tone="danger"
                loading={Boolean(pending.dangerSafeMode)}
                confirmDisabled={confirmText.trim().toUpperCase() !== confirmPhrases.safeMode}
                onCancel={closeModal}
                onConfirm={() => confirmSafeMode(true)}
            >
                <p>
                    Safe Mode pauses non-essential automation — {(state.safeMode?.pausedTasks || []).join(', ')} —
                    while billing, queues, backups, health checks and Software Admin access keep working. It is
                    different from Maintenance Mode, which hides the public site. You can exit Safe Mode from this
                    page at any time.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Reason (recorded in the audit log)</span>
                    <input
                        type="text"
                        value={safeModeReason}
                        placeholder="e.g. investigating a billing incident"
                        autoComplete="off"
                        onChange={(event) => setSafeModeReason(event.target.value)}
                    />
                </label>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type {confirmPhrases.safeMode} to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder={confirmPhrases.safeMode}
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'safe-mode-exit'}
                title="Exit Emergency Safe Mode"
                confirmLabel="Exit Safe Mode"
                loading={Boolean(pending.dangerSafeMode)}
                onCancel={closeModal}
                onConfirm={() => confirmSafeMode(false)}
            >
                <p>
                    All scheduled automation resumes on its normal schedule. Health checks run automatically on
                    exit and the change is recorded in the audit log.
                </p>
            </ConfirmationModal>
        </>
    );
}
