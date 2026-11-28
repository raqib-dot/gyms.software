import React from 'react';
import { Calendar, Clock, Mail, MonitorSmartphone, Phone } from 'lucide-react';

function SummaryItem({ icon: Icon, label, children }) {
    return (
        <div className="me-sumitem">
            <span className="me-sumitem-icon" aria-hidden="true">
                <Icon size={15} />
            </span>
            <div className="me-sumitem-copy">
                <p className="me-sumitem-label">{label}</p>
                {children}
            </div>
        </div>
    );
}

export default function SummaryStrip({ summary }) {
    return (
        <section className="mc-card me-summary">
            <div className="me-summary-col">
                <SummaryItem icon={Calendar} label="Last Visit">
                    <p className="me-sumitem-value">
                        {summary.lastVisit.date ?? 'Never'}
                        {summary.lastVisit.relative && <span className="me-sumitem-sub"> {summary.lastVisit.relative}</span>}
                    </p>
                </SummaryItem>
                <SummaryItem icon={Calendar} label="Joined Date">
                    <p className="me-sumitem-value">
                        {summary.joined.date ?? '—'}
                        {summary.joined.relative && <span className="me-sumitem-sub"> {summary.joined.relative}</span>}
                    </p>
                </SummaryItem>
            </div>
            <div className="me-summary-col">
                <SummaryItem icon={Mail} label="Email">
                    <p className="me-sumitem-value">{summary.email || '—'}</p>
                </SummaryItem>
                <SummaryItem icon={Phone} label="Phone">
                    <p className="me-sumitem-value">{summary.phone || '—'}</p>
                </SummaryItem>
            </div>
            <div className="me-summary-col">
                <SummaryItem icon={MonitorSmartphone} label="Access Status">
                    <p className="me-sumitem-value">
                        <span className={`mc-badge ${summary.kioskReady ? 'is-blue' : 'is-gray'}`}>
                            {summary.kioskReady ? 'Kiosk Ready' : 'Not Kiosk Ready'}
                        </span>
                    </p>
                </SummaryItem>
                <SummaryItem icon={Clock} label="Account Updated">
                    <p className="me-sumitem-value">
                        {summary.updated.date ?? '—'}
                        {summary.updated.by && <span className="me-sumitem-sub"> by {summary.updated.by}</span>}
                    </p>
                </SummaryItem>
            </div>
        </section>
    );
}
