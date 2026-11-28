import React from 'react';
import { Eye } from 'lucide-react';

const STATUS_TONES = {
    active: { className: 'is-green', label: 'Active' },
    maintenance: { className: 'is-amber', label: 'Maintenance' },
    offline: { className: 'is-rose', label: 'Offline' },
};

export default function HeaderBar({ status, urls }) {
    const badge = STATUS_TONES[status] ?? { className: 'is-neutral', label: status || 'Unknown' };

    return (
        <header className="sne-header">
            <div className="sne-header-titles">
                <div className="sne-title-row">
                    <h1>Edit Server Node</h1>
                    <span className={`sne-badge ${badge.className}`}>
                        <span className="sne-dot" aria-hidden="true" />
                        {badge.label}
                    </span>
                </div>
                <p className="sne-subtitle">Update and manage your server node configuration and settings.</p>
            </div>
            <div className="sne-header-actions">
                <a className="sne-btn sne-btn-outline" href={urls.show}>
                    <Eye size={15} aria-hidden="true" />
                    View Node Details
                </a>
            </div>
        </header>
    );
}
