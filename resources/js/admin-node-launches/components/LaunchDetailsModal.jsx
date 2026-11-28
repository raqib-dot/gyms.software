import React, { useEffect } from 'react';
import { formatDateTime, formatDuration, liveDurationSeconds } from '../formatters';
import { IconBroom, IconEye, IconRefresh, IconX } from './icons';
import { StatusBadge } from './LaunchesTable';

function Field({ label, children }) {
    return (
        <div className="nl-modal-field">
            <p className="nl-modal-label">{label}</p>
            <div className="nl-modal-value">{children ?? '—'}</div>
        </div>
    );
}

export default function LaunchDetailsModal({ launch, generatedAt, nowMs, busy, onClose, onRetry, onCleanup }) {
    useEffect(() => {
        const onKey = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    if (!launch) {
        return null;
    }

    const duration = formatDuration(liveDurationSeconds(launch, generatedAt, nowMs));
    const nodeMeta = [launch.node?.vultrRegion, launch.node?.vultrPlan].filter(Boolean).join(' · ');

    return (
        <div className="nl-modal-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose(); }}>
            <div className="nl-modal" role="dialog" aria-modal="true" aria-labelledby="nl-modal-title">
                <div className="nl-modal-head">
                    <div>
                        <h2 id="nl-modal-title">
                            Launch #{launch.id}
                            <StatusBadge launch={launch} />
                        </h2>
                        <p className="nl-mono">{launch.uuid}</p>
                    </div>
                    <button type="button" className="nl-modal-close" onClick={onClose} aria-label="Close">
                        <IconX size={16} />
                    </button>
                </div>

                <div className="nl-modal-grid">
                    <Field label="Node name">{launch.node?.name}</Field>
                    <Field label="Region">{launch.node?.region}</Field>
                    <Field label="Subdomain">{launch.node?.subdomain}</Field>
                    <Field label="Vultr">{nodeMeta || null}</Field>
                    <Field label="Server node">
                        {launch.server ? <a href={launch.server.showUrl}>{launch.server.name}</a> : 'Not created yet'}
                    </Field>
                    <Field label="Instance IP">{launch.vultr?.ip}</Field>
                    <Field label="Source">
                        {launch.source === 'auto'
                            ? (launch.gym ? <>Auto-launch for <a href={launch.gym.url}>{launch.gym.name}</a></> : 'Auto-launch')
                            : 'Manual'}
                    </Field>
                    <Field label="Requested by">{launch.requestedBy ? `${launch.requestedBy.name} · ${launch.requestedBy.email}` : 'System'}</Field>
                    <Field label="Created">{formatDateTime(launch.createdAt)}</Field>
                    <Field label="Started">{formatDateTime(launch.startedAt)}</Field>
                    <Field label="Ended">{formatDateTime(launch.endedAt)}</Field>
                    <Field label="Duration">{duration}</Field>
                    <Field label="Progress">{launch.progressPercent}%</Field>
                    <Field label="Current step">{launch.currentStepLabel}</Field>
                </div>

                {launch.message ? <p className="nl-modal-note">{launch.message}</p> : null}
                {launch.errorMessage ? <pre className="nl-modal-error">{launch.errorMessage}</pre> : null}

                <div className="nl-modal-foot">
                    {launch.canRetry ? (
                        <button type="button" className="nl-btn nl-btn-outline nl-btn-sm" disabled={busy} onClick={() => onRetry(launch)}>
                            <IconRefresh />
                            Retry launch
                        </button>
                    ) : null}
                    {launch.canCleanup ? (
                        <button type="button" className="nl-btn nl-btn-danger nl-btn-sm" disabled={busy} onClick={() => onCleanup(launch)}>
                            <IconBroom />
                            Run cleanup
                        </button>
                    ) : null}
                    <a className="nl-btn nl-btn-primary nl-btn-sm" href={launch.urls?.show}>
                        <IconEye />
                        Open launch page
                    </a>
                </div>
            </div>
        </div>
    );
}
