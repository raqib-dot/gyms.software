import React from 'react';
import { Activity, BadgePoundSterling, Box, ShieldCheck } from 'lucide-react';
import { formatPence, validateAddonWarning } from '../lib/addonPayload';

function SummaryCard({ tone, icon: Icon, label, value, helper }) {
    return (
        <article className={`adm-addons-stat tone-${tone || 'blue'}`}>
            <div className="adm-addons-stat-copy">
                <span className="adm-addons-stat-icon">
                    <Icon size={23} aria-hidden="true" />
                </span>
                <div>
                    <div className="adm-addons-stat-label"><span>{label}</span></div>
                    <strong>{value}</strong>
                    <small>{helper}</small>
                </div>
            </div>
        </article>
    );
}

export default function AddonSummaryCards({ addons, stats }) {
    const activeCount = addons.filter((addon) => addon.amount_pence > 0 && addon.stripe_price_id.trim() !== '').length;
    const totalConfigured = addons.length;
    const validForStripe = addons.filter((addon) => !validateAddonWarning(addon) && addon.amount_pence > 0).length;
    const syncHealth = totalConfigured > 0 ? Math.round((validForStripe / totalConfigured) * 100) : 0;
    const revenueValue = stats?.monthlyRevenuePence === null || stats?.monthlyRevenuePence === undefined
        ? 'Not available yet'
        : formatPence(stats.monthlyRevenuePence);
    const attachValue = stats?.attachRate === null || stats?.attachRate === undefined
        ? 'Connect usage data'
        : `${stats.attachRate}%`;

    return (
        <section className="adm-addons-stats" aria-label="Add-on summary">
            <SummaryCard
                tone="blue"
                icon={Box}
                label="Active Add-ons"
                value={`${activeCount}`}
                helper={`${activeCount} of ${totalConfigured} have Price IDs and positive amounts`}
            />
            <SummaryCard
                tone="green"
                icon={BadgePoundSterling}
                label="Monthly Add-on Revenue"
                value={revenueValue}
                helper={stats?.monthlyRevenuePence === null || stats?.monthlyRevenuePence === undefined ? 'Real usage revenue is not wired yet' : 'Derived from tracked add-on quantities'}
            />
            <SummaryCard
                tone="purple"
                icon={Activity}
                label="Add-on Attach Rate"
                value={attachValue}
                helper={stats?.attachRate === null || stats?.attachRate === undefined ? 'Usage tracking required' : 'From package/add-on usage data'}
            />
            <SummaryCard
                tone="amber"
                icon={ShieldCheck}
                label="Stripe Sync Health"
                value={`${syncHealth}%`}
                helper={`${validForStripe} of ${totalConfigured} rows look ready for Stripe`}
            />
        </section>
    );
}
