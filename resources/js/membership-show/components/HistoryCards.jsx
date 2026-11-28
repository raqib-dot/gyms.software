import React from 'react';
import { CalendarClock, CheckCircle2, Fingerprint, Hash, QrCode, ReceiptText } from 'lucide-react';
import { Badge, SectionCard } from './bits';

export function PaymentsCard({ payments }) {
    return (
        <SectionCard icon={ReceiptText} iconTone="green" title="Payment History" flush>
            {payments.length === 0 ? (
                <p className="msd-empty">No payments recorded for this membership yet.</p>
            ) : (
                <div className="msd-table-wrap">
                    <table className="msd-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Invoice / Reference</th>
                                <th>Amount</th>
                                <th>Payment Method</th>
                                <th>Provider</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            {payments.map((payment) => (
                                <tr key={payment.id}>
                                    <td className="msd-cell-muted">{payment.dateLabel}</td>
                                    <td><a href={payment.url}>{payment.reference}</a></td>
                                    <td className="msd-cell-strong">{payment.amountLabel}</td>
                                    <td className="msd-cell-muted">{payment.methodLabel}</td>
                                    <td className="msd-cell-muted">{payment.providerLabel}</td>
                                    <td>
                                        <Badge tone={payment.statusTone}>
                                            {payment.statusTone === 'green' && <CheckCircle2 size={12} aria-hidden="true" />}
                                            {payment.statusLabel}
                                        </Badge>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </SectionCard>
    );
}

const METHOD_ICONS = {
    'QR code': QrCode,
    PIN: Hash,
    Fingerprint,
};

export function CheckInsCard({ checkIns }) {
    return (
        <SectionCard icon={CalendarClock} title="Recent Check-ins" flush>
            {checkIns.length === 0 ? (
                <p className="msd-empty">No check-ins recorded for this membership yet.</p>
            ) : (
                <div className="msd-table-wrap">
                    <table className="msd-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Check-in</th>
                                <th>Check-out</th>
                                <th>Terminal / Device</th>
                                <th>Method</th>
                            </tr>
                        </thead>
                        <tbody>
                            {checkIns.map((checkIn) => {
                                const MethodIcon = METHOD_ICONS[checkIn.methodLabel];

                                return (
                                    <tr key={checkIn.id}>
                                        <td className="msd-cell-muted">{checkIn.dateLabel}</td>
                                        <td className="msd-cell-strong">{checkIn.inLabel}</td>
                                        <td className="msd-cell-muted">{checkIn.outLabel}</td>
                                        <td className="msd-cell-muted">{checkIn.terminalLabel}</td>
                                        <td className="msd-cell-muted">
                                            <span style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                                                {MethodIcon && <MethodIcon size={13} aria-hidden="true" />}
                                                {checkIn.methodLabel}
                                            </span>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </SectionCard>
    );
}

export function TimelineCard({ timeline, activityLogUrl }) {
    return (
        <SectionCard
            icon={CalendarClock}
            iconTone="purple"
            title="Membership Timeline / Activity"
            actions={activityLogUrl && (
                <a className="msd-link" href={activityLogUrl}>View full activity log →</a>
            )}
        >
            {timeline.length === 0 ? (
                <p className="msd-empty">No activity recorded yet.</p>
            ) : (
                <ol className="msd-timeline">
                    {timeline.map((event, index) => (
                        <li key={index}>
                            <span className="msd-timeline-dot" data-tone={event.tone} aria-hidden="true" />
                            <span className="msd-timeline-date">{event.dateLabel}</span>
                            <div>
                                <p className="msd-timeline-title" data-tone={event.tone}>{event.title}</p>
                                {event.detail && <p className="msd-timeline-detail">{event.detail}</p>}
                            </div>
                        </li>
                    ))}
                </ol>
            )}
        </SectionCard>
    );
}
