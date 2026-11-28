import React, { useEffect, useState } from 'react';
import { Copy, Download, TerminalSquare, X } from 'lucide-react';
import { copyText, downloadJson } from '../actions';

export default function DiagnosticsModal({ diagnostics, node, onClose }) {
    const [copied, setCopied] = useState(null);

    useEffect(() => {
        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [onClose]);

    const copy = async (key, text) => {
        try {
            await copyText(text);
            setCopied(key);
            window.setTimeout(() => setCopied(null), 2000);
        } catch {
            // Clipboard unavailable.
        }
    };

    return (
        <div className="snv-modal" role="presentation" onClick={(event) => { if (event.target === event.currentTarget) onClose(); }}>
            <div className="snv-modal-panel" role="dialog" aria-modal="true" aria-label="Node diagnostics">
                <header className="snv-modal-head">
                    <h2>Diagnostics — {node.name}</h2>
                    <button type="button" className="snv-btn snv-btn-outline snv-btn-icon" aria-label="Close diagnostics" onClick={onClose}>
                        <X size={15} aria-hidden="true" />
                    </button>
                </header>

                <div className="snv-modal-cli">
                    <span className="snv-meta-label">Run on the admin node shell</span>
                    <div className="snv-env-line">
                        <code>{diagnostics.cliCommand}</code>
                        <button type="button" className="snv-chip-btn" onClick={() => copy('cli', diagnostics.cliCommand)}>
                            <TerminalSquare size={12} aria-hidden="true" />
                            {copied === 'cli' ? 'Copied' : 'Copy'}
                        </button>
                    </div>
                </div>

                <pre className="snv-json snv-modal-json">{JSON.stringify(diagnostics.payload, null, 2)}</pre>

                <footer className="snv-modal-foot">
                    <button
                        type="button"
                        className="snv-btn snv-btn-outline snv-btn-sm"
                        onClick={() => copy('json', JSON.stringify(diagnostics.payload, null, 2))}
                    >
                        <Copy size={13} aria-hidden="true" />
                        {copied === 'json' ? 'Copied' : 'Copy JSON'}
                    </button>
                    <button
                        type="button"
                        className="snv-btn snv-btn-primary snv-btn-sm"
                        onClick={() => downloadJson(diagnostics.payload, `node-${node.name}-diagnostics.json`)}
                    >
                        <Download size={13} aria-hidden="true" />
                        Download JSON
                    </button>
                </footer>
            </div>
        </div>
    );
}
