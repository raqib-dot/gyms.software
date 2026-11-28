import React, { useCallback, useEffect, useRef, useState } from 'react';
import HeaderBar from './components/HeaderBar';
import StatCards from './components/StatCards';
import StatusStrip from './components/StatusStrip';
import PartnerConfigCard from './components/PartnerConfigCard';
import AdvancedFlowsCard from './components/AdvancedFlowsCard';
import ChecklistCard from './components/ChecklistCard';
import RegistrationCard from './components/RegistrationCard';
import AuditCard from './components/AuditCard';
import WebhookHealthCard from './components/WebhookHealthCard';
import ActivityCard from './components/ActivityCard';
import ConnectionsTable from './components/ConnectionsTable';
import OutboundConsole from './components/OutboundConsole';

export default function GoCardlessApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [loading, setLoading] = useState(false);
    const [refreshingTokens, setRefreshingTokens] = useState(false);
    const [testEnvironment, setTestEnvironment] = useState('sandbox');
    const [testing, setTesting] = useState(false);
    const [toast, setToast] = useState(null);
    const [nowMs, setNowMs] = useState(() => Date.now());
    const abortRef = useRef(null);
    const toastTimerRef = useRef(null);

    const csrf = payload?.csrf ?? initialPayload?.csrf ?? '';
    const urls = payload?.urls ?? initialPayload?.urls ?? {};

    const showToast = useCallback((type, message) => {
        if (!message) {
            return;
        }
        clearTimeout(toastTimerRef.current);
        setToast({ type, message });
        toastTimerRef.current = setTimeout(() => setToast(null), 8000);
    }, []);

    useEffect(() => () => clearTimeout(toastTimerRef.current), []);

    useEffect(() => {
        const clock = setInterval(() => setNowMs(Date.now()), 30000);
        return () => clearInterval(clock);
    }, []);

    const refresh = useCallback(async (options = {}) => {
        if (!urls.data) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setLoading(true);

        const url = options.refreshTokens
            ? `${urls.data}${urls.data.includes('?') ? '&' : '?'}refresh_partner_token_state=1`
            : urls.data;

        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            setPayload(await response.json());
        } catch (error) {
            if (error.name !== 'AbortError') {
                console.error('GoCardless partner overview refresh failed.', error);
                showToast('error', 'Could not refresh. Showing the last loaded data.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [urls.data, showToast]);

    const refreshTokenStates = useCallback(async () => {
        setRefreshingTokens(true);
        await refresh({ refreshTokens: true });
        setRefreshingTokens(false);
    }, [refresh]);

    const postJson = useCallback(async (url, body, method = 'POST') => {
        const response = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify(body ?? {}),
        });

        let data = null;
        try {
            data = await response.json();
        } catch {
            // Non-JSON error body; fall through with status only.
        }

        return { ok: response.ok, status: response.status, data };
    }, [csrf]);

    const saveSettings = useCallback(async (formBody) => {
        if (!urls.update) {
            return false;
        }
        try {
            const { ok, data } = await postJson(urls.update, formBody, 'PUT');
            if (!ok) {
                const message = data?.message
                    ?? (data?.errors ? Object.values(data.errors).flat().join(' ') : null)
                    ?? 'Saving GoCardless partner settings failed.';
                showToast('error', message);
                return false;
            }

            showToast(data?.warning ? 'warning' : 'success', data?.warning ?? data?.message ?? 'GoCardless partner settings saved.');
            setPayload((prev) => {
                if (!prev) {
                    return prev;
                }
                const next = { ...prev };
                if (data?.partner) {
                    next.partner = data.partner;
                }
                if (data?.advanced) {
                    next.advanced = data.advanced;
                }
                return next;
            });
            refresh();
            return true;
        } catch (error) {
            console.error('GoCardless partner settings save failed.', error);
            showToast('error', 'Saving GoCardless partner settings failed. Check your connection and retry.');
            return false;
        }
    }, [urls.update, postJson, showToast, refresh]);

    const runTest = useCallback(async () => {
        if (!urls.test || testing) {
            return;
        }
        setTesting(true);
        try {
            const { data, ok } = await postJson(urls.test, { environment: testEnvironment });
            showToast(ok && data?.success ? 'success' : 'error', data?.message ?? 'The GoCardless test did not return a result.');
        } catch (error) {
            console.error('GoCardless test failed.', error);
            showToast('error', 'The GoCardless test request failed. Check your connection and retry.');
        } finally {
            setTesting(false);
        }
    }, [urls.test, postJson, testEnvironment, testing, showToast]);

    const disconnectGym = useCallback(async (row) => {
        if (!urls.disconnect || !row?.gymUuid) {
            return;
        }
        // eslint-disable-next-line no-alert
        if (!window.confirm(`Disconnect GoCardless for ${row.gymName}? This revokes the current OAuth token before local disconnect.`)) {
            return;
        }
        try {
            const body = { gym_uuid: row.gymUuid };
            if (row.sourceNodeUuid) {
                body.source_node_uuid = row.sourceNodeUuid;
            }
            const { ok, data } = await postJson(urls.disconnect, body);
            showToast(ok && data?.success ? 'success' : 'error', data?.message ?? 'GoCardless disconnect did not return a result.');
            if (ok) {
                refresh();
            }
        } catch (error) {
            console.error('GoCardless disconnect failed.', error);
            showToast('error', 'GoCardless disconnect failed. Check your connection and retry.');
        }
    }, [urls.disconnect, postJson, showToast, refresh]);

    const outboundAction = useCallback((url) => async (formBody) => {
        if (!url) {
            return false;
        }
        try {
            const { ok, data } = await postJson(url, formBody);
            showToast(ok && data?.success ? 'success' : 'error', data?.message ?? 'The outbound payment action did not return a result.');
            if (ok) {
                refresh();
            }
            return ok;
        } catch (error) {
            console.error('GoCardless outbound payment action failed.', error);
            showToast('error', 'The outbound payment action failed. Check your connection and retry.');
            return false;
        }
    }, [postJson, showToast, refresh]);

    if (!payload) {
        return (
            <div className="admin-gocardless">
                <section className="gcp-card gcp-panel">
                    <h2>GoCardless Partner Overview</h2>
                    <p className="gcp-empty">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className={`admin-gocardless${loading ? ' is-loading' : ''}`}>
            <HeaderBar urls={urls} testing={testing} onTestConnection={runTest} />

            {toast ? (
                <div className={`gcp-banner is-${toast.type}`} role="status">
                    <span>{toast.message}</span>
                    <button type="button" onClick={() => setToast(null)} aria-label="Dismiss">×</button>
                </div>
            ) : null}

            {payload.remoteErrors?.length ? (
                <div className="gcp-banner is-warning">
                    <div>
                        <p className="gcp-banner-title">Some client nodes could not be queried for GoCardless connection data.</p>
                        <ul>
                            {payload.remoteErrors.map((error) => (
                                <li key={error.node_uuid}>
                                    <strong>{error.node_name || error.node_url || error.node_uuid}</strong> {error.message}
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
            ) : null}

            <StatCards stats={payload.stats} webhookHealth={payload.webhookHealth} nowMs={nowMs} />

            <StatusStrip
                partner={payload.partner}
                stats={payload.stats}
                webhookHealth={payload.webhookHealth}
                nowMs={nowMs}
            />

            <div className="gcp-grid">
                <div className="gcp-main">
                    <PartnerConfigCard partner={payload.partner} onSave={saveSettings} />
                    <AdvancedFlowsCard advanced={payload.advanced} onSave={saveSettings} />
                    <ChecklistCard checks={payload.partner?.checks ?? []} />
                    <RegistrationCard
                        registration={payload.partner?.registration}
                        testEnvironment={testEnvironment}
                        onTestEnvironmentChange={setTestEnvironment}
                        testing={testing}
                        onRunTest={runTest}
                        onCopied={() => showToast('success', 'Copied to clipboard.')}
                    />
                </div>
                <aside className="gcp-rail">
                    <AuditCard audit={payload.audit ?? []} />
                    <WebhookHealthCard
                        health={payload.webhookHealth}
                        events={payload.recentWebhookEvents ?? []}
                        webhooksUrl={urls.webhooks}
                        nowMs={nowMs}
                    />
                    <ActivityCard activity={payload.recentActivity ?? []} nowMs={nowMs} />
                </aside>
            </div>

            <ConnectionsTable
                rows={payload.connections ?? []}
                nowMs={nowMs}
                loading={loading}
                refreshingTokens={refreshingTokens}
                onRetry={refresh}
                onRefreshTokens={refreshTokenStates}
                onDisconnect={disconnectGym}
            />

            <OutboundConsole
                outbound={payload.outbound}
                onCreate={outboundAction(urls.outboundCreate)}
                onApprove={outboundAction(urls.outboundApprove)}
                onCancel={outboundAction(urls.outboundCancel)}
            />
        </div>
    );
}
