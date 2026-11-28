import React from 'react';

export default function SettingsPageHeader({ integrationsUrl, subtitle = 'Configure system-wide settings' }) {
    return (
        <header className="sys-page-head">
            <div>
                <h1>System Settings</h1>
                <p>{subtitle}</p>
            </div>
            <a className="sys-button" href={integrationsUrl}>
                Platform Integrations
            </a>
        </header>
    );
}
