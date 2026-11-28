import React from 'react';
import Icon from '../../member-dashboard/icons';

export function Badge({ badge, testId }) {
    if (!badge) {
        return null;
    }

    return (
        <span className={`mps-badge is-${badge.tone ?? 'muted'}`} data-testid={testId}>
            {badge.label}
        </span>
    );
}

export function AccountPanel({ account, t }) {
    if (!account) {
        return null;
    }

    return (
        <section className="mpd-card mps-panel" data-testid="member-support-account-panel">
            <h2 className="mps-panel-title">{t.your_account}</h2>

            <div className="mps-account-head">
                <span className="mpd-avatar mps-account-avatar">{account.initials}</span>
                <div className="mps-account-copy">
                    <div className="mps-account-name">
                        <strong>{account.name}</strong>
                        <span className="mps-badge is-green">{t.member_role}</span>
                    </div>
                    {account.member_number && (
                        <span className="mps-account-sub">{t.member_number}: {account.member_number}</span>
                    )}
                </div>
            </div>

            <dl className="mps-account-rows">
                {account.membership_plan && (
                    <div className="mps-account-row">
                        <dt>{t.active_membership}</dt>
                        <dd className={account.membership_active ? 'is-green' : ''}>{account.membership_plan}</dd>
                    </div>
                )}
                <div className="mps-account-row">
                    <dt>{t.home_gym}</dt>
                    <dd>{account.gym_name}</dd>
                </div>
            </dl>

            {account.profile_href && (
                <a className="mps-panel-link" href={account.profile_href}>
                    {t.view_account}
                    <Icon name="arrowRight" size={15} />
                </a>
            )}
        </section>
    );
}
