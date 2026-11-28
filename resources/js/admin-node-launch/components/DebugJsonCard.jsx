import React, { useCallback, useState } from 'react';
import { Check, ChevronDown, ChevronUp, Code2, Copy, RefreshCw } from 'lucide-react';

/**
 * Sanitized status payload. The snapshot is taken on expand and on demand
 * rather than on every poll, so it stays readable while the launch runs.
 */
export default function DebugJsonCard({ status, copiedKey, onCopy }) {
    const [open, setOpen] = useState(false);
    const [snapshot, setSnapshot] = useState(null);
    const [snapshotAt, setSnapshotAt] = useState(null);

    const takeSnapshot = useCallback(() => {
        setSnapshot(JSON.stringify(status, null, 2));
        setSnapshotAt(new Date());
    }, [status]);

    const toggle = () => {
        if (!open && snapshot === null) {
            takeSnapshot();
        }
        setOpen((value) => !value);
    };

    const copied = copiedKey === 'json';

    return (
        <section className="nld-card nld-card-body nld-json-card" aria-label="Debug JSON">
            <div className="nld-card-head">
                <div>
                    <div className="nld-card-title-row">
                        <span className="nld-card-icon"><Code2 size={16} aria-hidden="true" /></span>
                        <h2 className="nld-card-title">Debug JSON (sanitized)</h2>
                    </div>
                    <p className="nld-card-hint">The full sanitized status payload for this launch. Snapshot is manual so it does not jump while you read it.</p>
                </div>
                <div className="nld-card-actions">
                    {open ? (
                        <>
                            <button type="button" className="nld-btn nld-btn-outline nld-btn-sm" onClick={takeSnapshot}>
                                <RefreshCw size={15} aria-hidden="true" />
                                Refresh Snapshot
                            </button>
                            <button type="button" className="nld-btn nld-btn-outline nld-btn-sm" onClick={() => onCopy('json', snapshot, 'JSON copied.')} disabled={!snapshot}>
                                {copied ? <Check size={15} aria-hidden="true" /> : <Copy size={15} aria-hidden="true" />}
                                {copied ? 'Copied' : 'Copy'}
                            </button>
                        </>
                    ) : null}
                    <button type="button" className="nld-btn nld-btn-outline nld-btn-sm" onClick={toggle} aria-expanded={open}>
                        {open ? 'Collapse' : 'Expand'}
                        {open ? <ChevronUp size={15} aria-hidden="true" /> : <ChevronDown size={15} aria-hidden="true" />}
                    </button>
                </div>
            </div>
            {open ? (
                <div className="nld-json-body">
                    {snapshotAt ? <p className="nld-subtle">Snapshot taken {snapshotAt.toLocaleTimeString()}.</p> : null}
                    <pre className="nld-json">{snapshot}</pre>
                </div>
            ) : null}
        </section>
    );
}
