import React, { useEffect } from 'react';
import { X } from 'lucide-react';
import { LAUNCH_STEPS } from './LaunchSummaryCard';

export default function HowItWorksDialog({ open, launchDefaults, onClose }) {
    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [open, onClose]);

    if (!open) {
        return null;
    }

    const stack = [
        launchDefaults.webServerType ? `web server ${launchDefaults.webServerType}` : null,
        launchDefaults.databaseType || launchDefaults.databaseEngine || null,
        launchDefaults.phpVersion ? `PHP ${launchDefaults.phpVersion}` : null,
    ].filter(Boolean).join(', ');

    return (
        <div className="sne-modal" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) { onClose(); } }}>
            <section className="sne-modal-panel" role="dialog" aria-modal="true" aria-labelledby="sne-how-title">
                <header className="sne-modal-head">
                    <h2 id="sne-how-title">How a launch works</h2>
                    <button type="button" className="sne-icon-btn" aria-label="Close" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </header>
                <ol className="sne-steps">
                    {LAUNCH_STEPS.map((step, index) => (
                        <li key={step.title}>
                            <span className="sne-steps-num" aria-hidden="true">{index + 1}</span>
                            <div>
                                <p className="sne-steps-title">{step.title}</p>
                                <p className="sne-steps-body">{step.body}</p>
                            </div>
                        </li>
                    ))}
                </ol>
                <p className="sne-hint">
                    The launch runs as a queued job. After you press Launch Node you are taken to a status page that tracks each step and shows any errors.
                    {stack ? ` Server stack defaults (${stack}) come from Admin Settings.` : ''}
                </p>
                <footer className="sne-modal-foot">
                    <button type="button" className="sne-btn sne-btn-outline" onClick={onClose}>Close</button>
                </footer>
            </section>
        </div>
    );
}
