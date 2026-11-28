import React from 'react';
import { IconDownload, IconRocket } from './icons';

export default function HeaderBar({ exportUrl, launchUrl, live, onToggleLive, refreshing }) {
    return (
        <header className="nl-header">
            <div className="nl-header-title">
                <h1>Node Launches</h1>
                <p>View and manage all node provisioning launches.</p>
            </div>
            <div className="nl-header-actions">
                <button
                    type="button"
                    className={`nl-live${live ? ' is-on' : ''}`}
                    onClick={onToggleLive}
                    aria-pressed={live}
                    title={live ? 'Auto-refresh is on (every 10s). Click to pause.' : 'Auto-refresh is paused. Click to resume.'}
                >
                    <span className="nl-live-dot" aria-hidden="true" />
                    {live ? (refreshing ? 'Refreshing…' : 'Live') : 'Paused'}
                </button>
                <a className="nl-btn nl-btn-outline" href={exportUrl}>
                    <IconDownload />
                    Export
                </a>
                <a className="nl-btn nl-btn-primary" href={launchUrl}>
                    <IconRocket />
                    Launch New Node
                </a>
            </div>
        </header>
    );
}
