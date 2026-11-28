import React from 'react';
import { Crown } from 'lucide-react';
import { Badge, Card } from './ui.jsx';

export default function SubscriptionCard({ subscription }) {
    if (!subscription) {
        return null;
    }

    return (
        <Card labelId="sov-subscription-heading" title="Subscription" className="sov-subscription-card">
            <div className="sov-subscription">
                <span className="sov-subscription-icon" aria-hidden="true">
                    <Crown size={22} />
                </span>

                <div className="sov-subscription-facts">
                    <div className="sov-subscription-title">
                        <h3>{subscription.planName || 'No plan selected'}</h3>
                        <Badge tone={subscription.status?.tone}>{subscription.status?.label}</Badge>
                    </div>

                    <dl className="sov-subscription-list">
                        {subscription.planPrice ? (
                            <div>
                                <dt>Price</dt>
                                <dd>{subscription.planPrice}</dd>
                            </div>
                        ) : null}
                        {subscription.renewal?.value ? (
                            <div>
                                <dt>{subscription.renewal.label}</dt>
                                <dd>{subscription.renewal.value}</dd>
                            </div>
                        ) : null}
                        <div>
                            <dt>Payment method</dt>
                            <dd>{subscription.paymentMethod || 'None saved'}</dd>
                        </div>
                    </dl>
                </div>

                <div className="sov-subscription-actions">
                    <a className="sov-btn sov-btn-primary" href={subscription.manageUrl}>
                        {subscription.planName ? 'Manage plan' : 'Pick a plan'}
                    </a>
                    <a className="sov-btn sov-btn-secondary" href={subscription.invoicesUrl}>
                        View invoices
                    </a>
                </div>
            </div>
        </Card>
    );
}
