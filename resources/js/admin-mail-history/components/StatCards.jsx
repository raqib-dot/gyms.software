import React from 'react';
import { AlertTriangle, FileText, LockKeyhole, Mail, Send } from 'lucide-react';
import { formatNumber, formatPctOfTotal } from '../lib/format';

export default function StatCards({ stats }) {
    if (!stats) {
        return null;
    }

    const cards = [
        {
            key: 'total',
            label: 'Total (Filtered)',
            value: stats.total,
            hint: 'All matched emails',
            tone: 'blue',
            icon: <Mail size={18} aria-hidden="true" />,
        },
        {
            key: 'sent',
            label: 'Sent',
            value: stats.sent,
            hint: formatPctOfTotal(stats.sent, stats.total) ?? 'No matched emails',
            tone: 'green',
            icon: <Send size={18} aria-hidden="true" />,
        },
        {
            key: 'failed',
            label: 'Failed',
            value: stats.failed,
            hint: formatPctOfTotal(stats.failed, stats.total) ?? 'No matched emails',
            tone: 'rose',
            icon: <AlertTriangle size={18} aria-hidden="true" />,
        },
        {
            key: 'otp',
            label: 'OTP',
            value: stats.otp,
            hint: formatPctOfTotal(stats.otp, stats.total) ?? 'No matched emails',
            tone: 'amber',
            icon: <LockKeyhole size={18} aria-hidden="true" />,
        },
        {
            key: 'transactional',
            label: 'Transactional',
            value: stats.transactional,
            hint: formatPctOfTotal(stats.transactional, stats.total) ?? 'No matched emails',
            tone: 'violet',
            icon: <FileText size={18} aria-hidden="true" />,
        },
    ];

    return (
        <div className="amh-stats">
            {cards.map((card) => (
                <div key={card.key} className="amh-card amh-stat">
                    <span className={`amh-stat-icon is-${card.tone}`}>{card.icon}</span>
                    <div>
                        <p className="amh-stat-label">{card.label}</p>
                        <p className="amh-stat-value">{formatNumber(card.value)}</p>
                        <p className={`amh-stat-hint${card.key === 'total' ? '' : ` is-${card.tone}`}`}>{card.hint}</p>
                    </div>
                </div>
            ))}
        </div>
    );
}
