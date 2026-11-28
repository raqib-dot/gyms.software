import React, { useEffect, useRef, useState } from 'react';
import { ExternalLink, History, Loader2, Mail, MoreHorizontal, Play, RefreshCw } from 'lucide-react';

export default function HeaderBar({ urls, loading, runningWorker, onRefresh, onRunWorker }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        if (!menuOpen) {
            return undefined;
        }

        const onDocClick = (event) => {
            if (!menuRef.current?.contains(event.target)) {
                setMenuOpen(false);
            }
        };
        document.addEventListener('mousedown', onDocClick);

        return () => document.removeEventListener('mousedown', onDocClick);
    }, [menuOpen]);

    return (
        <div className="amq-header">
            <div className="amq-header-title">
                <span className="amq-header-icon"><Mail size={22} aria-hidden="true" /></span>
                <div>
                    <h1>Mail Queue</h1>
                    <p>Database-backed outbound mail backlog for queued mailables, queued notifications, and Reach email jobs.</p>
                </div>
            </div>

            <div className="amq-header-actions">
                <a className="amq-btn" href={urls.mailHistory}>
                    <History size={14} aria-hidden="true" />
                    Open Mail History
                </a>
                <button
                    type="button"
                    className="amq-btn is-primary"
                    onClick={onRunWorker}
                    disabled={runningWorker}
                >
                    {runningWorker
                        ? <Loader2 size={14} className="amq-spin" aria-hidden="true" />
                        : <Play size={14} aria-hidden="true" />}
                    {runningWorker ? 'Running Worker…' : 'Run Queue Worker'}
                </button>

                <div className="amq-header-menu" ref={menuRef}>
                    <button
                        type="button"
                        className="amq-btn is-icon"
                        aria-label="More actions"
                        aria-expanded={menuOpen}
                        onClick={() => setMenuOpen((open) => !open)}
                    >
                        <MoreHorizontal size={16} aria-hidden="true" />
                    </button>

                    {menuOpen ? (
                        <div className="amq-menu" role="menu">
                            <button
                                type="button"
                                role="menuitem"
                                onClick={() => {
                                    setMenuOpen(false);
                                    onRefresh();
                                }}
                                disabled={loading}
                            >
                                <RefreshCw size={13} aria-hidden="true" />
                                Refresh data
                            </button>
                            <a role="menuitem" href={urls.workerSettings}>
                                <ExternalLink size={13} aria-hidden="true" />
                                Worker settings
                            </a>
                        </div>
                    ) : null}
                </div>
            </div>
        </div>
    );
}
