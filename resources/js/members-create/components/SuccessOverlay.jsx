import React from 'react';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';

/**
 * Shown once the member is saved. The PIN only exists in this response, so the
 * page holds here until staff choose to continue.
 */
export default function SuccessOverlay({ result }) {
    return (
        <div className="mc-overlay" role="dialog" aria-modal="true" aria-labelledby="mc-success-title">
            <div className="mc-overlay-card">
                <CheckCircle2 className="mc-overlay-icon" size={44} aria-hidden="true" />
                <h2 id="mc-success-title">Member created</h2>
                <p className="mc-overlay-name">{result.member?.name}</p>

                {result.pin && (
                    <div className="mc-overlay-pin">
                        <p>Check-in PIN</p>
                        <p className="mc-overlay-pin-digits">{result.pin}</p>
                        <p>Give this PIN to the member — they use it at the kiosk. It is also shown on their edit page right after creation.</p>
                    </div>
                )}

                {result.warning && (
                    <p className="mc-overlay-warning" role="alert">
                        <AlertTriangle size={14} aria-hidden="true" /> {result.warning}
                    </p>
                )}

                <a className="mc-btn mc-btn-primary mc-overlay-btn" href={result.redirect}>
                    {result.warning ? 'Review member' : 'Go to member profile'}
                </a>
            </div>
        </div>
    );
}
