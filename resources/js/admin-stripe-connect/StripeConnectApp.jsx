import React, { useCallback, useEffect, useRef, useState } from 'react';
import HeaderBar from './components/HeaderBar';
import StatCards from './components/StatCards';
import PartnerConfigCard from './components/PartnerConfigCard';
import PlatformFeeCard from './components/PlatformFeeCard';
import RegistrationCard from './components/RegistrationCard';
import ReadinessGrid from './components/ReadinessGrid';
import ConnectionsTable from './components/ConnectionsTable';
import FunnelCard from './components/FunnelCard';
import WebhookHealthCard from './components/WebhookHealthCard';
import RecentEventsCard from './components/RecentEventsCard';

export default function StripeConnectApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [loading, setLoading] = useState(false);
    const [resettingStale, setResettingStale] = useState(false);
    const [testEnvironment, setTestEnvironment] = useState('sandbox');
    const [runningProbe, setRunningProbe] = useState(null);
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

    const refresh = useCallback(async () => {
        if (!urls.data) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setLoading(true);

        try {
            const response = await fetch(urls.data, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            setPayload(await response.json());
        } catch (error) {
            if (error.name !== 'AbortError') {
                console.error('Stripe partner overview refresh failed.', error);
                showToast('error', 'Could not refresh. Showing the last loaded data.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [urls.data, showToast]);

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
                    ?? 'Saving Stripe partner settings failed.';
                showToast('error', message);
                return false;
            }

            showToast(data?.warning ? 'warning' : 'success', data?.warning ?? data?.message ?? 'Stripe partner settings saved.');
            if (data?.partner) {
                setPayload((prev) => (prev ? { ...prev, partner: data.partner } : prev));
            }
            refresh();
            return true;
        } catch (error) {
            console.error('Stripe partner settings save failed.', error);
            showToast('error', 'Saving Stripe partner settings failed. Check your connection and retry.');
            return false;
        }
    }, [urls.update, postJson, showToast, refresh]);

    const saveApplicationFee = useCallback(async (formBody) => {
        if (!urls.applicationFee) {
            return false;
        }
        try {
            const { ok, data } = await postJson(urls.applicationFee, formBody, 'PUT');
            if (!ok) {
                const message = data?.message
                    ?? (data?.errors ? Object.values(data.errors).flat().join(' ') : null)
                    ?? 'Saving the platform fee failed.';
                showToast('error', message);
                return false;
            }

            showToast(data?.warning ? 'warning' : 'success', data?.warning ?? data?.message ?? 'Platform fee saved.');
            if (data?.applicationFee) {
                setPayload((prev) => (prev ? { ...prev, applicationFee: data.applicationFee } : prev));
            }
            return true;
        } catch (error) {
            console.error('Platform fee save failed.', error);
            showToast('error', 'Saving the platform fee failed. Check your connection and retry.');
            return false;
        }
    }, [urls.applicationFee, postJson, showToast]);

    const runProbe = useCallback(async (probe) => {
        if (!urls.test || runningProbe) {
            return null;
        }
        setRunningProbe(probe);
        try {
            const { data, ok } = await postJson(urls.test, { environment: testEnvironment, probe });
            showToast(ok && data?.success ? 'success' : 'error', data?.message ?? 'The Stripe test did not return a result.');
            return data ?? null;
        } catch (error) {
            console.error('Stripe test failed.', error);
            showToast('error', 'The Stripe test request failed. Check your connection and retry.');
            return null;
        } finally {
            setRunningProbe(null);
        }
    }, [urls.test, postJson, testEnvironment, runningProbe, showToast]);

    const disconnectGym = useCallback(async (row) => {
        if (!urls.disconnect || !row?.gymUuid) {
            return;
        }
        // eslint-disable-next-line no-alert
        if (!window.confirm(`Disconnect Stripe for ${row.gymName}?`)) {
            return;
        }
        try {
            const body = { gym_uuid: row.gymUuid };
            if (row.sourceNodeUuid) {
                body.source_node_uuid = row.sourceNodeUuid;
            }
            const { ok, data } = await postJson(urls.disconnect, body);
            showToast(ok && data?.success ? 'success' : 'error', data?.message ?? 'Stripe disconnect did not return a result.');
            if (ok) {
                refresh();
            }
        } catch (error) {
            console.error('Stripe disconnect failed.', error);
            showToast('error', 'Stripe disconnect failed. Check your connection and retry.');
        }
    }, [urls.disconnect, postJson, showToast, refresh]);

    const resetStaleConnections = useCallback(async () => {
        if (!urls.resetStale || resettingStale) {
            return;
        }
        setResettingStale(true);
        try {
            const preview = await postJson(urls.resetStale, { dry_run: true });
            if (!preview.ok || !preview.data?.success) {
                showToast('error', preview.data?.message ?? 'The stale connection check failed.');
                return;
            }
            if (!preview.data?.stale) {
                showToast('success', preview.data?.message ?? 'Nothing to reset.');
                return;
            }

            const gymLines = (preview.data.rows ?? [])
                .map((row) => `• ${row.gymName}${row.accountId ? ` (${row.accountId})` : ''}`)
                .join('\n');
            // eslint-disable-next-line no-alert
            const confirmed = window.confirm(
                `${preview.data.message}\n\n${gymLines}\n\nDisconnect them so each gym can connect Stripe again? Their owners will be emailed a reconnect link.`
            );
            if (!confirmed) {
                return;
            }

            const { ok, data } = await postJson(urls.resetStale, { dry_run: false });
            showToast(ok && data?.success ? 'success' : 'error', data?.message ?? 'The stale connection reset did not return a result.');
            if (ok) {
                refresh();
            }
        } catch (error) {
            console.error('Stale Stripe connection reset failed.', error);
            showToast('error', 'The stale connection reset request failed. Check your connection and retry.');
        } finally {
            setResettingStale(false);
        }
    }, [urls.resetStale, resettingStale, postJson, showToast, refresh]);

    const sendReconnectEmail = useCallback(async (row) => {
        if (!urls.reconnectEmail || !row?.gymUuid) {
            return;
        }
        try {
            const { ok, data } = await postJson(urls.reconnectEmail, { gym_uuid: row.gymUuid });
            showToast(ok && data?.success ? 'success' : 'error', data?.message ?? 'The reconnect email did not return a result.');
        } catch (error) {
            console.error('Stripe reconnect email failed.', error);
            showToast('error', 'The reconnect email request failed. Check your connection and retry.');
        }
    }, [urls.reconnectEmail, postJson, showToast]);

    if (!payload) {
        return (
            <div className="admin-stripe-connect">
                <section className="spc-card spc-panel">
                    <h2>Stripe Partner Overview</h2>
                    <p className="spc-empty">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className={`admin-stripe-connect${loading ? ' is-loading' : ''}`}>
            <HeaderBar
                urls={urls}
                runningProbe={runningProbe}
                onTestOauth={() => runProbe('oauth')}
            />

            {toast ? (
                <div className={`spc-banner is-${toast.type}`} role="status">
                    <span>{toast.message}</span>
                    <button type="button" onClick={() => setToast(null)} aria-label="Dismiss">×</button>
                </div>
            ) : null}

            {payload.remoteErrors?.length ? (
                <div className="spc-banner is-warning">
                    <div>
                        <p className="spc-banner-title">Some client nodes could not be queried for Stripe connection data.</p>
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

            <StatCards stats={payload.stats} nowMs={nowMs} />

            <div className="spc-grid">
                <div className="spc-main">
                    <PartnerConfigCard
                        partner={payload.partner}
                        onSave={saveSettings}
                    />
                    {urls.applicationFee ? (
                        <PlatformFeeCard
                            applicationFee={payload.applicationFee}
                            onSave={saveApplicationFee}
                        />
                    ) : null}
                    <RegistrationCard
                        registration={payload.partner?.registration}
                        testEnvironment={testEnvironment}
                        onTestEnvironmentChange={setTestEnvironment}
                        runningProbe={runningProbe}
                        onRunProbe={runProbe}
                        onCopied={() => showToast('success', 'Copied to clipboard.')}
                    />
                    <ReadinessGrid checks={payload.partner?.checks ?? []} />
                    <ConnectionsTable
                        rows={payload.connections ?? []}
                        nowMs={nowMs}
                        loading={loading}
                        onRetry={refresh}
                        onDisconnect={disconnectGym}
                        onResetStale={urls.resetStale ? resetStaleConnections : null}
                        resettingStale={resettingStale}
                        onSendReconnectEmail={urls.reconnectEmail ? sendReconnectEmail : null}
                    />
                </div>
                <aside className="spc-rail">
                    <FunnelCard funnel={payload.funnel} />
                    <WebhookHealthCard health={payload.webhookHealth} eventsUrl={urls.events} />
                    <RecentEventsCard events={payload.recentEvents ?? []} eventsUrl={urls.events} nowMs={nowMs} />
                </aside>
            </div>
        </div>
    );
}
