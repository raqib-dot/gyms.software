import React from 'react';
import { AlertTriangle, CheckCircle2, ShieldCheck } from 'lucide-react';

const statusPill = (item) => {
    if (item.state === 'active') {
        return { className: 'is-green', label: 'Active' };
    }
    if (item.state === 'disabled') {
        return { className: 'is-slate', label: 'Disabled' };
    }
    if (item.status === 'implemented') {
        return { className: 'is-green', label: 'Implemented' };
    }
    if (item.status === 'missing') {
        return { className: 'is-rose', label: 'Missing' };
    }
    return { className: 'is-amber', label: 'Partial' };
};

export default function AuditCard({ audit }) {
    if (!audit.length) {
        return null;
    }

    return (
        <section className="gcp-card gcp-panel">
            <div className="gcp-card-head">
                <div>
                    <h2>
                        <span className="gcp-head-icon"><ShieldCheck size={13} aria-hidden="true" /></span>
                        Certification Audit
                    </h2>
                    <p className="gcp-subtle">Implementation status against the GoCardless partner review requirements.</p>
                </div>
            </div>

            <ul className="gcp-audit">
                {audit.map((item) => {
                    const pill = statusPill(item);
                    const warning = item.status === 'partial' || item.status === 'missing';

                    return (
                        <li key={item.label} className="gcp-audit-item">
                            <span className={`gcp-audit-icon${warning ? ' is-amber' : ''}`}>
                                {warning
                                    ? <AlertTriangle size={14} aria-hidden="true" />
                                    : <CheckCircle2 size={14} aria-hidden="true" />}
                            </span>
                            <div className="gcp-audit-body">
                                <p className="gcp-audit-label">{item.label}</p>
                                <p className="gcp-audit-note">{item.note}</p>
                            </div>
                            <span className={`gcp-pill ${pill.className}`}>{pill.label}</span>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
