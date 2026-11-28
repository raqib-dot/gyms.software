import React, { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Check, ChevronDown, ChevronUp, Copy, ShieldCheck } from 'lucide-react';
import { diagnosticLogText } from '../format';

const LEVEL_CLASS = {
    debug: 'is-debug',
    info: 'is-info',
    warning: 'is-warn',
    warn: 'is-warn',
    error: 'is-error',
    critical: 'is-error',
};

const contextText = (context) => {
    if (!context || typeof context !== 'object' || Object.keys(context).length === 0) {
        return '';
    }
    try {
        return JSON.stringify(context);
    } catch {
        return '';
    }
};

export default function DiagnosticLogCard({ events, isLive, copiedKey, onCopy }) {
    const list = useMemo(() => (Array.isArray(events) ? events : []), [events]);
    const [expanded, setExpanded] = useState(false);
    const [wrap, setWrap] = useState(false);
    const [stickToBottom, setStickToBottom] = useState(true);
    const boxRef = useRef(null);
    const text = useMemo(() => diagnosticLogText(list), [list]);
    const copied = copiedKey === 'log';

    // Follow the tail while the reader has not scrolled up.
    useLayoutEffect(() => {
        const box = boxRef.current;
        if (box && stickToBottom) {
            box.scrollTop = box.scrollHeight;
        }
    }, [list.length, stickToBottom, expanded]);

    useEffect(() => {
        const box = boxRef.current;
        if (!box) {
            return undefined;
        }
        const onScroll = () => {
            const nearBottom = box.scrollTop + box.clientHeight >= box.scrollHeight - 24;
            setStickToBottom(nearBottom);
        };
        box.addEventListener('scroll', onScroll, { passive: true });
        return () => box.removeEventListener('scroll', onScroll);
    }, []);

    return (
        <section className="nld-card nld-card-body nld-log-card" aria-label="Diagnostic log">
            <div className="nld-card-head">
                <div>
                    <div className="nld-card-title-row">
                        <span className="nld-card-icon"><ShieldCheck size={16} aria-hidden="true" /></span>
                        <h2 className="nld-card-title">Diagnostic Log {isLive ? '(live)' : ''}</h2>
                        {isLive ? (
                            <span className="nld-live"><span className="nld-live-dot" />LIVE</span>
                        ) : (
                            <span className="nld-live is-final">FINAL</span>
                        )}
                        <span className="nld-count-pill">{list.length}</span>
                    </div>
                    <p className="nld-card-hint">
                        Step-level progress plus key API and SSH events. Keys, tokens and passwords are redacted before they reach this page.
                    </p>
                </div>
                <div className="nld-card-actions">
                    <button type="button" className={`nld-btn nld-btn-outline nld-btn-sm${wrap ? ' is-active' : ''}`} onClick={() => setWrap((value) => !value)}>
                        Wrap lines
                    </button>
                    <button type="button" className="nld-btn nld-btn-outline nld-btn-sm" onClick={() => setExpanded((value) => !value)}>
                        {expanded ? <ChevronUp size={15} aria-hidden="true" /> : <ChevronDown size={15} aria-hidden="true" />}
                        {expanded ? 'Shrink' : 'Expand'}
                    </button>
                    <button type="button" className="nld-btn nld-btn-outline nld-btn-sm" onClick={() => onCopy('log', text, 'Diagnostic log copied.')} disabled={list.length === 0}>
                        {copied ? <Check size={15} aria-hidden="true" /> : <Copy size={15} aria-hidden="true" />}
                        {copied ? 'Copied' : 'Copy Log'}
                    </button>
                </div>
            </div>

            <div className={`nld-terminal${expanded ? ' is-expanded' : ''}${wrap ? ' is-wrap' : ''}`} ref={boxRef} tabIndex={0} aria-live="polite">
                {list.length === 0 ? (
                    <div className="nld-terminal-empty">No diagnostic events yet.</div>
                ) : list.map((entry, index) => {
                    const level = String(entry.level || 'info').toLowerCase();
                    const context = contextText(entry.context);
                    return (
                        <div className="nld-log-line" key={`${entry.at}-${index}`}>
                            <span className="nld-log-time">{entry.at || '-'}</span>
                            <span className={`nld-log-level ${LEVEL_CLASS[level] || 'is-info'}`}>{level.toUpperCase()}</span>
                            <span className="nld-log-text">
                                {entry.step ? <span className="nld-log-step">[{entry.step}]</span> : null}
                                {' '}
                                {entry.message}
                                {context ? <span className="nld-log-context"> {context}</span> : null}
                            </span>
                        </div>
                    );
                })}
            </div>
            {!stickToBottom && list.length > 0 ? (
                <button
                    type="button"
                    className="nld-link-btn nld-jump-latest"
                    onClick={() => {
                        setStickToBottom(true);
                        if (boxRef.current) {
                            boxRef.current.scrollTop = boxRef.current.scrollHeight;
                        }
                    }}
                >
                    Jump to latest
                </button>
            ) : null}
        </section>
    );
}
