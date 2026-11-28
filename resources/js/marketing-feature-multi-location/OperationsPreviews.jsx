import { t } from '../marketing-i18n/translate';
import React from 'react';
import { AppFrame, Icon, PreviewHeading, Status, locations } from './MultiLocationUi';

export function SystemMonitoring() {
    return <AppFrame className="ml-monitoring-preview" active="Monitoring" label={t("Illustrative platform-team monitoring overview: connected systems are online, with a service health chart and status for each location.")}>
        <PreviewHeading title={t("System monitoring")} subtitle={t("Platform view · Systems at a glance")}><div className="ml-monitoring-stats"><span><i /><strong>4/4<small>{t("Systems online")}</small></strong></span><span><Icon name="globe" /><strong>99.9%<small>{t("Example uptime")}</small></strong></span></div></PreviewHeading>
        <div className="ml-monitoring-body"><div className="ml-health-list">{[...locations, 'Cloud services'].map((name, index) => <div key={name}><Icon name={index === 3 ? 'server' : 'building'} /><span>{t(name)}</span><Status /><small>{t(['99.9%', '99.9%', '100%', '100%'][index])}</small><small>{t([12, 14, 11, 8][index])}{t("ms")}</small></div>)}<span>{t("Last updated 2 minutes ago")}</span></div><div className="ml-health-chart"><svg viewBox="0 0 220 126" preserveAspectRatio="none" fill="none" aria-hidden="true"><path className="ml-chart-grid" d="M0 21H220M0 42H220M0 63H220M0 84H220M0 105H220M22 0V126M44 0V126M66 0V126M88 0V126M110 0V126M132 0V126M154 0V126M176 0V126M198 0V126" /><path className="ml-chart-area" d="M0 75 10 57 19 23 28 42 37 64 47 57 58 72 67 59 76 66 88 51 100 64 109 56 119 60 132 42 143 51 155 57 166 41 174 51 187 49 197 32 207 49 220 40V126H0Z" /><path className="ml-chart-line" d="M0 75 10 57 19 23 28 42 37 64 47 57 58 72 67 59 76 66 88 51 100 64 109 56 119 60 132 42 143 51 155 57 166 41 174 51 187 49 197 32 207 49 220 40" /></svg><span><small>{t("Mon")}</small><small>{t("Tue")}</small><small>{t("Wed")}</small><small>{t("Thu")}</small><small>{t("Fri")}</small></span></div></div>
    </AppFrame>;
}

export function DataProtection() {
    return <div className="ml-data-preview ml-dark-panel" role="img" aria-label={t("Illustrative shared-data protections: records are shared within linked gyms, unrelated gyms remain separate, and deletion or moves are blocked until the group is unlinked.")}>
        <div className="ml-data-settings"><PreviewHeading title={t("Shared data protection")} /><div className="ml-data-tabs"><span>{t("Members")}</span><span>{t("Linked gyms")}</span><span>{t("Protection")}</span><span>{t("Activity log")}</span></div><div className="ml-data-rows">{[
            ['users', 'Member records', 'Access within linked locations', 'Shared', 'green'],
            ['lock', 'Unrelated gyms', 'Separate member records', 'Protected', 'blue'],
            ['shield', 'Delete a linked location', 'Shared records are safeguarded', 'Blocked', 'red'],
            ['database', 'Move shared data', 'Separate the group before moving', 'Unlink first', 'blue'],
        ].map(([icon, title, subtitle, label, tone]) => <div key={title}><Icon name={icon} /><span><strong>{t(title)}</strong><small>{t(subtitle)}</small></span><b className={`ml-data-status ml-data-${tone}`}>{t(label)}</b></div>)}</div></div>
        <div className="ml-protection-note"><Icon name="shield" /><strong>{t("Your data.")}<br />{t("In safe hands.")}</strong><span>{t("Connected locations.")}<br />{t("Protected records.")}</span></div>
    </div>;
}
