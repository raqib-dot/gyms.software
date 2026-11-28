import React from 'react';
import { AlertTriangle, Check, Copy, ExternalLink, Loader2, RotateCcw, Server, Trash2 } from 'lucide-react';
import ServerIllustration from './ServerIllustration';
import { formatDuration, durationSeconds } from '../format';

const STATUS_TONE = {
    pending: 'is-amber',
    running: 'is-blue',
    succeeded: 'is-green',
    failed: 'is-rose',
};

const STATUS_LABEL = {
    pending: 'queued',
    running: 'running',
    succeeded: 'succeeded',
    failed: 'failed',
};

const CopyButton = ({ id, text, copiedKey, onCopy, label, small = false }) => {
    const copied = copiedKey === id;
    return (
        <button
            type="button"
            className={`nld-copy${small ? ' is-small' : ''}${copied ? ' is-copied' : ''}`}
            onClick={() => onCopy(id, text, label)}
            disabled={!text}
            aria-label={label}
            title={label}
        >
            {copied ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
            {small ? null : <span>{copied ? 'Copied' : 'Copy'}</span>}
        </button>
    );
};

export default function HeroCard({
    launch,
    gym,
    status,
    urls,
    queueCommand,
    busyAction,
    copiedKey,
    onCopy,
    onRetry,
    onCleanup,
    now,
    lastPolledAt,
    isLive,
}) {
    const state = String(status.status || 'pending');
    const percent = Math.max(0, Math.min(100, Number(status.progress_percent || 0)));
    const currentStep = status.current_step || '';
    const server = status.server_node;
    const errorMessage = String(status.error_message || '');
    const queued = state === 'pending' && !status.started_at;
    const running = state === 'running';
    const seconds = durationSeconds(status, now);
    const duration = formatDuration(seconds);
    const secondsSincePoll = lastPolledAt ? Math.max(0, Math.round((now - lastPolledAt) / 1000)) : null;

    return (
        <section className="nld-card nld-hero" aria-label="Launch overview">
            <ServerIllustration animated={running} />

            <div className="nld-hero-body">
                <div className="nld-hero-facts">
                    <div className="nld-fact">
                        <span className="nld-fact-label">Launch ID</span>
                        <code className="nld-code">#{launch?.id}</code>
                    </div>
                    <div className="nld-fact nld-fact-uuid">
                        <span className="nld-fact-label">Launch UUID</span>
                        <div className="nld-code-row">
                            <code className="nld-code" title={launch?.uuid}>{launch?.uuid}</code>
                            <CopyButton id="uuid" text={launch?.uuid} copiedKey={copiedKey} onCopy={onCopy} label="Copy launch UUID" small />
                        </div>
                    </div>
                    <div className="nld-fact">
                        <span className="nld-fact-label">Status</span>
                        <span className={`nld-status ${STATUS_TONE[state] || 'is-neutral'}`}>
                            {running ? <Loader2 size={12} className="nld-spin" aria-hidden="true" /> : null}
                            {STATUS_LABEL[state] || state}
                        </span>
                    </div>
                    <div className="nld-fact nld-fact-step">
                        <span className="nld-fact-label">Current Step</span>
                        <div className="nld-step-now">
                            {running && currentStep ? <Loader2 size={13} className="nld-spin" aria-hidden="true" /> : null}
                            {state === 'succeeded' && currentStep ? <span className="nld-check-dot"><Check size={10} aria-hidden="true" /></span> : null}
                            {state === 'failed' && currentStep ? <span className="nld-fail-dot"><AlertTriangle size={10} aria-hidden="true" /></span> : null}
                            <code className="nld-code is-plain" title={status.current_step_label || undefined}>{currentStep || '—'}</code>
                        </div>
                    </div>
                    <div className="nld-fact nld-fact-progress">
                        <span className="nld-fact-label">Progress</span>
                        <span className={`nld-percent ${STATUS_TONE[state] || ''}`}>{percent}%</span>
                    </div>
                </div>

                <div className="nld-hero-meta">
                    {gym ? (
                        <p className="nld-meta-line">
                            Dedicated node for gym: <a href={gym.url} className="nld-meta-strong">{gym.name}</a>
                            <span className="nld-meta-faint"> (auto-launched after paid signup)</span>
                        </p>
                    ) : null}
                    {launch?.node?.name ? (
                        <p className="nld-meta-line">
                            Node: <span className="nld-meta-strong">{launch.node.name}</span>
                            {launch.node.subdomain ? <span className="nld-meta-faint"> · {launch.node.subdomain}</span> : null}
                            {launch.node.region ? <span className="nld-meta-faint"> · {launch.node.region}</span> : null}
                        </p>
                    ) : null}
                    <p className="nld-meta-line nld-meta-url">
                        <span>Direct URL:</span>
                        <a className="nld-code is-link" href={urls.self}>{urls.self}</a>
                        <CopyButton id="url" text={urls.self} copiedKey={copiedKey} onCopy={onCopy} label="Copy launch URL" />
                    </p>
                </div>

                <div className="nld-progress">
                    <div className="nld-progress-track" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={percent} aria-label="Launch progress">
                        <span className={`nld-progress-bar ${STATUS_TONE[state] || ''}${running ? ' is-live' : ''}`} style={{ width: `${percent}%` }} />
                    </div>
                    <div className="nld-progress-foot">
                        <p className="nld-message">
                            {status.message && status.message !== errorMessage ? status.message : (queued ? 'Launch queued.' : '')}
                        </p>
                        <p className="nld-progress-hint">
                            {duration ? <span>Elapsed {duration}</span> : null}
                            {isLive && secondsSincePoll != null ? <span>Updated {secondsSincePoll <= 1 ? 'just now' : `${secondsSincePoll}s ago`}</span> : null}
                            {!isLive ? <span>Final</span> : null}
                        </p>
                    </div>
                </div>

                {errorMessage ? (
                    <div className="nld-inline-alert is-error" role="alert">
                        <AlertTriangle size={15} aria-hidden="true" />
                        <div>
                            <strong>Launch failed{status.current_step_label ? ` at “${status.current_step_label}”` : ''}.</strong>
                            <span className="nld-inline-alert-text">{errorMessage}</span>
                        </div>
                    </div>
                ) : null}

                {queued ? (
                    <div className="nld-inline-alert is-warn" role="status">
                        <AlertTriangle size={15} aria-hidden="true" />
                        <div>
                            <strong>Queued, not started yet.</strong>
                            <span className="nld-inline-alert-text">
                                Make sure a queue worker is running on this app server: <code>{queueCommand}</code>
                            </span>
                        </div>
                    </div>
                ) : null}

                <div className="nld-hero-actions">
                    {state === 'failed' ? (
                        <button type="button" className="nld-btn nld-btn-primary nld-btn-sm" onClick={onRetry} disabled={Boolean(busyAction)}>
                            {busyAction === 'retry' ? <Loader2 size={15} className="nld-spin" aria-hidden="true" /> : <RotateCcw size={15} aria-hidden="true" />}
                            Retry Launch
                        </button>
                    ) : null}
                    {state !== 'succeeded' ? (
                        <button type="button" className="nld-btn nld-btn-outline nld-btn-sm" onClick={onCleanup} disabled={Boolean(busyAction)}>
                            {busyAction === 'cleanup' ? <Loader2 size={15} className="nld-spin" aria-hidden="true" /> : <Trash2 size={15} aria-hidden="true" />}
                            Run Cleanup
                        </button>
                    ) : null}
                    {server ? (
                        <a className={`nld-btn nld-btn-sm ${state === 'failed' ? 'nld-btn-outline' : 'nld-btn-primary'}`} href={server.show_url}>
                            <Server size={15} aria-hidden="true" />
                            Open Server Node
                        </a>
                    ) : null}
                    {server?.url && state === 'succeeded' ? (
                        <a className="nld-btn nld-btn-outline nld-btn-sm" href={server.url} target="_blank" rel="noreferrer noopener">
                            <ExternalLink size={15} aria-hidden="true" />
                            Open Node URL
                        </a>
                    ) : null}
                </div>
            </div>
        </section>
    );
}
