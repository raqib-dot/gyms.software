import React from 'react';
import { Download, ListChecks, RefreshCw, Sparkles } from 'lucide-react';
import { Card, Spinner } from './ui.jsx';

const ICONS = {
    download: Download,
    refresh: RefreshCw,
    broom: Sparkles,
    list: ListChecks,
};

export default function QuickActionsCard({ actions = [], busyKey, onAction }) {
    return (
        <Card labelId="sov-actions-heading" title="Quick actions" className="sov-actions-card">
            <div className="sov-actions">
                {actions.map((action) => {
                    const Icon = ICONS[action.icon] ?? Sparkles;
                    const busy = busyKey === action.key;
                    const body = (
                        <>
                            <span className="sov-action-icon" aria-hidden="true">
                                {busy ? <Spinner size={18} /> : <Icon size={18} />}
                            </span>
                            <strong>{action.title}</strong>
                            <small>{action.disabled ? action.disabledNote : action.text}</small>
                        </>
                    );

                    if (action.disabled) {
                        return (
                            <span key={action.key} className="sov-action is-disabled">
                                {body}
                            </span>
                        );
                    }

                    if (action.action) {
                        return (
                            <button
                                key={action.key}
                                type="button"
                                className="sov-action"
                                onClick={() => onAction?.(action)}
                                disabled={busy}
                            >
                                {body}
                            </button>
                        );
                    }

                    return (
                        <a key={action.key} className="sov-action" href={action.href}>
                            {body}
                        </a>
                    );
                })}
            </div>
        </Card>
    );
}
