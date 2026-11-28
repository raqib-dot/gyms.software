import React from 'react';
import { ArrowRight, CreditCard, Fingerprint, KeyRound, Mail, TriangleAlert } from 'lucide-react';
import { formatNumber, formatPct } from '../formatters';

const ICONS = {
    emailVerified: Mail,
    pinEnrolled: KeyRound,
    fingerprintEnrolled: Fingerprint,
    membershipActive: CreditCard,
};

export default function AccountHealth({ health, palette, usersHref }) {
    return (
        <section className="aur-card aur-health" aria-label="Account health">
            <div className="aur-card-head">
                <h2 className="aur-card-title">Account health</h2>
            </div>

            <ul className="aur-health-list">
                {health.metrics.map((metric) => {
                    const Icon = ICONS[metric.key] ?? Mail;

                    return (
                        <li key={metric.key}>
                            <span className="aur-health-icon" aria-hidden="true">
                                <Icon size={15} />
                            </span>
                            <span className="aur-health-name">{metric.label}</span>
                            <span className="aur-health-track">
                                <span
                                    className="aur-health-fill"
                                    style={{ width: `${Math.min(100, metric.pct)}%`, background: palette[metric.key] }}
                                />
                            </span>
                            <span
                                className="aur-health-pct"
                                title={`${formatNumber(metric.count)} of ${formatNumber(metric.total)} accounts`}
                            >
                                {formatPct(metric.pct)}
                            </span>
                        </li>
                    );
                })}
            </ul>

            {health.attention.count > 0 && (
                <div className="aur-attention">
                    <TriangleAlert size={15} aria-hidden="true" />
                    <span title={health.attention.hint}>{health.attention.label}</span>
                    <a href={health.attention.href}>
                        Review users
                        <ArrowRight size={13} aria-hidden="true" />
                    </a>
                </div>
            )}

            {health.attention.count === 0 && health.total > 0 && (
                <div className="aur-attention is-clear">
                    <span>Every account is verified and enabled.</span>
                    <a href={usersHref}>
                        View all users
                        <ArrowRight size={13} aria-hidden="true" />
                    </a>
                </div>
            )}
        </section>
    );
}
