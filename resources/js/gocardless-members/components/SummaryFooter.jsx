import React from 'react';
import { CalendarDays, ChevronRight, CircleAlert, Coins, RefreshCw, ShieldAlert } from 'lucide-react';

const tabCount = (tabs, key) => tabs.find((tab) => tab.key === key)?.count ?? 0;
const statValue = (stats, key) => stats.find((stat) => stat.key === key)?.value ?? '—';
const statSub = (stats, key) => stats.find((stat) => stat.key === key)?.sub ?? '';

export default function SummaryFooter({ stats, tabs, syncedAt, onOpenTab }) {
    const actionNeeded = tabCount(tabs, 'action-needed');
    const upcoming = tabCount(tabs, 'upcoming-billing');
    const failed = tabCount(tabs, 'failed-payments');

    return (
        <div className="gcm-footer">
            <div className="gcm-footer-cell">
                <span className="gcm-footer-icon" data-tone="good">
                    <RefreshCw size={16} aria-hidden="true" />
                </span>
                <div className="gcm-sync-note">
                    <strong>Synced at {syncedAt}</strong>
                    Mandates re-sync with GoCardless on every load.
                </div>
            </div>

            <div className="gcm-footer-cell">
                <span className="gcm-footer-icon" data-tone="warn">
                    <CircleAlert size={16} aria-hidden="true" />
                </span>
                <div>
                    <p className="gcm-footer-value">{actionNeeded}</p>
                    <p className="gcm-footer-label">
                        {actionNeeded === 1 ? 'Member needs' : 'Members need'} follow-up
                    </p>
                    <button type="button" className="gcm-footer-link" onClick={() => onOpenTab('action-needed')}>
                        View action needed
                        <ChevronRight size={12} aria-hidden="true" />
                    </button>
                </div>
            </div>

            <div className="gcm-footer-cell">
                <span className="gcm-footer-icon" data-tone="info">
                    <CalendarDays size={16} aria-hidden="true" />
                </span>
                <div>
                    <p className="gcm-footer-value">{upcoming}</p>
                    <p className="gcm-footer-label">Upcoming billings (7 days)</p>
                    <button type="button" className="gcm-footer-link" onClick={() => onOpenTab('upcoming-billing')}>
                        View upcoming
                        <ChevronRight size={12} aria-hidden="true" />
                    </button>
                </div>
            </div>

            <div className="gcm-footer-cell">
                <span className="gcm-footer-icon" data-tone="info">
                    <Coins size={16} aria-hidden="true" />
                </span>
                <div>
                    <p className="gcm-footer-value">{statValue(stats, 'upcoming-billing')}</p>
                    <p className="gcm-footer-label">Total next 7 days · {statSub(stats, 'upcoming-billing')}</p>
                </div>
            </div>

            <div className="gcm-footer-cell">
                <span className="gcm-footer-icon" data-tone="bad">
                    <ShieldAlert size={16} aria-hidden="true" />
                </span>
                <div>
                    <p className="gcm-footer-value">{failed}</p>
                    <p className="gcm-footer-label">Failed collections</p>
                    <button type="button" className="gcm-footer-link" onClick={() => onOpenTab('failed-payments')}>
                        View failed
                        <ChevronRight size={12} aria-hidden="true" />
                    </button>
                </div>
            </div>
        </div>
    );
}
