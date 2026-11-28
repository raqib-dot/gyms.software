import React, { useEffect, useRef, useState } from 'react';
import { Activity, ExternalLink, MoreHorizontal, PencilLine, RefreshCw, ShieldCheck, Stethoscope, Trash2, KeyRound } from 'lucide-react';
import { postForm } from '../actions';

const statusBadge = (node) => {
    if (node.status === 'active') {
        return { className: 'is-green', label: 'Active' };
    }
    if (node.status === 'maintenance') {
        return { className: 'is-amber', label: 'Maintenance' };
    }
    return { className: 'is-rose', label: 'Offline' };
};

const heartbeatBadge = (node, heartbeat) => {
    if (node.isAdmin) {
        return { className: 'is-green', label: 'Local' };
    }
    if (heartbeat.isCurrent) {
        return { className: 'is-green', label: 'On time' };
    }
    if (heartbeat.isStale) {
        return { className: 'is-rose', label: 'No response' };
    }
    return { className: 'is-amber', label: `Delayed +${heartbeat.lagSeconds ?? 0}s` };
};

export default function HeaderBar({ node, heartbeat, urls, csrf, danger, updatedAgo, onOpenDiagnostics }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        if (!menuOpen) {
            return undefined;
        }
        const close = (event) => {
            if (!menuRef.current?.contains(event.target)) {
                setMenuOpen(false);
            }
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [menuOpen]);

    const status = statusBadge(node);
    const beat = heartbeatBadge(node, heartbeat);
    const menuItems = [
        urls.edit ? { icon: PencilLine, label: 'Edit node', onClick: () => { window.location.assign(urls.edit); } } : null,
        urls.verifyConfig ? { icon: ShieldCheck, label: 'Verify cluster config', onClick: () => postForm(urls.verifyConfig, csrf) } : null,
        urls.fetchGymStats ? { icon: RefreshCw, label: 'Refresh gym stats', onClick: () => postForm(urls.fetchGymStats, csrf) } : null,
        danger?.canRotateToken && urls.rotateToken ? {
            icon: KeyRound,
            label: 'Rotate API token',
            tone: 'warn',
            onClick: () => postForm(urls.rotateToken, csrf, {
                confirmMessage: 'Rotate API token? The old token will stop working immediately.',
            }),
        } : null,
        danger?.canDelete && urls.destroy ? {
            icon: Trash2,
            label: 'Delete node',
            tone: 'risk',
            onClick: () => postForm(urls.destroy, csrf, {
                method: 'DELETE',
                confirmMessage: danger.deleteWarningMessage,
            }),
        } : null,
    ].filter(Boolean);

    return (
        <header className="snv-header">
            <div className="snv-header-titles">
                <p className="snv-breadcrumb">
                    <a href={urls.index}>Infrastructure</a>
                    <span aria-hidden="true">›</span>
                    <a href={urls.index}>Server Nodes</a>
                    <span aria-hidden="true">›</span>
                    <span>{node.name}</span>
                </p>
                <div className="snv-title-row">
                    <h1>{node.name}</h1>
                    {node.isAdmin ? <span className="snv-badge is-violet">Admin Node</span> : null}
                    {!node.isAdmin && node.isDefaultAssignment ? <span className="snv-badge is-blue">Default Assignment</span> : null}
                    <span className={`snv-badge ${status.className}`}>{status.label}</span>
                    <span className={`snv-badge ${beat.className}`}>{beat.label}</span>
                </div>
                <a className="snv-node-url" href={node.url} target="_blank" rel="noreferrer noopener">
                    {node.url}
                    <ExternalLink size={13} aria-hidden="true" />
                </a>
                <p className="snv-subtitle">
                    Auto-refresh every {heartbeat.interval}s for live heartbeat state.
                    {updatedAgo ? ` Updated ${updatedAgo}.` : ''}
                </p>
            </div>

            <div className="snv-header-actions">
                <button type="button" className="snv-btn snv-btn-primary" onClick={() => postForm(urls.pollStats, csrf)}>
                    <Activity size={15} aria-hidden="true" />
                    Poll Stats
                </button>
                <button type="button" className="snv-btn snv-btn-outline" onClick={onOpenDiagnostics}>
                    <Stethoscope size={15} aria-hidden="true" />
                    Diagnostics
                </button>
                {menuItems.length > 0 ? (
                    <div className="snv-menu" ref={menuRef}>
                        <button
                            type="button"
                            className="snv-btn snv-btn-outline snv-btn-icon"
                            aria-haspopup="menu"
                            aria-expanded={menuOpen}
                            aria-label="More actions"
                            onClick={() => setMenuOpen((value) => !value)}
                        >
                            <MoreHorizontal size={16} aria-hidden="true" />
                        </button>
                        {menuOpen ? (
                            <div className="snv-menu-list" role="menu">
                                {menuItems.map((item) => (
                                    <button
                                        key={item.label}
                                        type="button"
                                        role="menuitem"
                                        className={`snv-menu-item${item.tone ? ` is-${item.tone}` : ''}`}
                                        onClick={() => {
                                            setMenuOpen(false);
                                            item.onClick();
                                        }}
                                    >
                                        <item.icon size={14} aria-hidden="true" />
                                        {item.label}
                                    </button>
                                ))}
                            </div>
                        ) : null}
                    </div>
                ) : null}
            </div>
        </header>
    );
}
