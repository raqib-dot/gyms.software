import React from 'react';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';

export default function ReadinessGrid({ checks }) {
    if (!checks.length) {
        return null;
    }

    return (
        <section className="spc-card spc-panel">
            <div className="spc-card-head">
                <div>
                    <h2>Configuration Readiness</h2>
                    <p className="spc-subtle">Status of required Stripe partner configuration.</p>
                </div>
            </div>

            <div className="spc-readiness">
                {checks.map((check) => (
                    <div key={check.label} className={`spc-readiness-item${check.configured ? '' : ' is-warning'}`}>
                        {check.configured
                            ? <CheckCircle2 size={16} className="spc-readiness-ok" aria-hidden="true" />
                            : <AlertTriangle size={16} className="spc-readiness-warn" aria-hidden="true" />}
                        <div>
                            <p className="spc-readiness-label">{check.label}</p>
                            <p className={`spc-readiness-state${check.configured ? ' is-ok' : ' is-warn'}`}>
                                {check.configured ? 'Configured' : 'Missing'}
                            </p>
                        </div>
                    </div>
                ))}
            </div>
        </section>
    );
}
