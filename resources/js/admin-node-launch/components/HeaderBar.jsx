import React from 'react';
import { ArrowLeft, Rocket } from 'lucide-react';

export default function HeaderBar({ meta, urls }) {
    return (
        <header className="nld-header">
            <div className="nld-header-titles">
                <h1>
                    {meta?.title || 'Node Launch'}
                    <span className="nld-title-icon" aria-hidden="true"><Rocket size={20} /></span>
                </h1>
                <p className="nld-subtitle">{meta?.subtitle || 'Track provisioning progress and external resource IDs.'}</p>
            </div>
            <div className="nld-header-actions">
                <a className="nld-btn nld-btn-outline nld-btn-sm" href={urls.servers || '#'}>
                    <ArrowLeft size={15} aria-hidden="true" />
                    Back to Servers
                </a>
            </div>
        </header>
    );
}
