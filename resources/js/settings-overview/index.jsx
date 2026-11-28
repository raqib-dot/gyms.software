import React, { useCallback, useState } from 'react';
import { createRoot } from 'react-dom/client';

import GymInformationCard from './components/GymInformationCard.jsx';
import QuickActionsCard from './components/QuickActionsCard.jsx';
import RecentActivityCard from './components/RecentActivityCard.jsx';
import SettingsTabs from '../settings-tabs/index.jsx';
import ShortcutCards from './components/ShortcutCards.jsx';
import SubscriptionCard from './components/SubscriptionCard.jsx';
import SystemHealthCard from './components/SystemHealthCard.jsx';
import { showToast } from './components/ui.jsx';
import { fetchActivity, refreshCachedFigures, runHealthCheck } from './services/settingsOverviewApi.js';
import '../../css/settings-overview.css';

const readPayload = () => {
    const node = document.getElementById('settings-overview-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the settings overview payload.', error);
        return {};
    }
};

function SettingsOverviewPage({ payload = {} }) {
    const routes = payload.routes ?? {};
    const [health, setHealth] = useState(() => payload.health ?? { checks: [], summary: {} });
    const [activity, setActivity] = useState(() => payload.activity ?? []);
    const [checking, setChecking] = useState(false);
    const [busyAction, setBusyAction] = useState(null);

    const activityUrl = payload.quickActions?.find((action) => action.key === 'activity-log')?.href;

    const checkHealth = useCallback(async () => {
        setChecking(true);

        try {
            const response = await runHealthCheck(routes.healthCheck);
            if (response?.health) {
                setHealth(response.health);
            }
        } catch (error) {
            showToast(error.message, 'error');
        } finally {
            setChecking(false);
        }
    }, [routes.healthCheck]);

    const handleAction = useCallback(async (action) => {
        if (action.action !== 'refresh-cache') {
            return;
        }

        setBusyAction(action.key);

        try {
            const response = await refreshCachedFigures(routes.refreshCache);
            showToast(response?.message || 'Figures cleared.');

            try {
                const refreshed = await fetchActivity(routes.activity);
                if (Array.isArray(refreshed?.activity)) {
                    setActivity(refreshed.activity);
                }
            } catch {
                // The refresh worked; a stale activity list is not worth an error.
            }
        } catch (error) {
            showToast(error.message, 'error');
        } finally {
            setBusyAction(null);
        }
    }, [routes.activity, routes.refreshCache]);

    return (
        <div className="settings-overview-react">
            <header className="sov-head">
                <div>
                    <h1>Settings</h1>
                    <p>Your gym details, plan, staff access and the alerts your members get.</p>
                </div>
            </header>

            <SettingsTabs tabs={payload.tabs ?? []} />
            <ShortcutCards shortcuts={payload.shortcuts ?? []} />

            <div className="sov-grid">
                <GymInformationCard gym={payload.gym} />
                <SystemHealthCard health={health} running={checking} onRun={checkHealth} />
                <QuickActionsCard
                    actions={payload.quickActions ?? []}
                    busyKey={busyAction}
                    onAction={handleAction}
                />
                <SubscriptionCard subscription={payload.subscription} />
            </div>

            <RecentActivityCard rows={activity} viewAllUrl={activityUrl} />
        </div>
    );
}

export const mountSettingsOverview = (mountNode = document.getElementById('settings-overview-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<SettingsOverviewPage payload={readPayload()} />);
};
