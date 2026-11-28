import React from 'react';
import { AlertTriangle, CheckCircle2, ListChecks } from 'lucide-react';

export default function ChecklistCard({ checks }) {
    if (!checks.length) {
        return null;
    }

    return (
        <section className="gcp-card gcp-panel">
            <div className="gcp-card-head">
                <div>
                    <h2>
                        <span className="gcp-head-icon"><ListChecks size={13} aria-hidden="true" /></span>
                        Configuration Checklist
                    </h2>
                    <p className="gcp-subtle">Status of required GoCardless partner configuration.</p>
                </div>
            </div>

            <div className="gcp-readiness">
                {checks.map((check) => (
                    <div key={check.label} className={`gcp-readiness-item${check.configured ? '' : ' is-warning'}`}>
                        <span className="gcp-readiness-left">
                            {check.configured
                                ? <CheckCircle2 size={16} className="gcp-readiness-ok" aria-hidden="true" />
                                : <AlertTriangle size={16} className="gcp-readiness-warn" aria-hidden="true" />}
                            <p className="gcp-readiness-label">{check.label}</p>
                        </span>
                        <span className={`gcp-pill ${check.configured ? 'is-green' : 'is-amber'}`}>
                            {check.configured ? 'Configured' : 'Missing'}
                        </span>
                    </div>
                ))}
            </div>
        </section>
    );
}
