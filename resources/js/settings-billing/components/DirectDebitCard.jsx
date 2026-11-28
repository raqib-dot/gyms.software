import React from 'react';
import { Card, Row, Select, ToggleRow } from './ui.jsx';

export default function DirectDebitCard({ form, options, errors, disabled, onChange }) {
    const dd = form.direct_debit ?? {};

    return (
        <Card
            id="gb-direct-debit"
            title="Direct Debit and memberships"
            description="When GoCardless takes money, and what happens to a membership nobody has paid for."
        >
            <Row
                label="Collect Direct Debits"
                htmlFor="gb-collection-schedule"
                error={errors['direct_debit.collection_schedule_days']}
            >
                <Select
                    id="gb-collection-schedule"
                    value={String(dd.collection_schedule_days ?? '')}
                    options={options.collectionSchedules ?? []}
                    disabled={disabled}
                    onChange={(value) => onChange('direct_debit', 'collection_schedule_days', Number(value))}
                />
            </Row>

            <Row
                label="Warn members before collecting"
                htmlFor="gb-prenotification"
                hint="Direct Debit rules require at least two working days' notice."
                error={errors['direct_debit.prenotification_days']}
            >
                <Select
                    id="gb-prenotification"
                    value={String(dd.prenotification_days ?? '')}
                    options={options.prenotificationDays ?? []}
                    disabled={disabled}
                    onChange={(value) => onChange('direct_debit', 'prenotification_days', Number(value))}
                />
            </Row>

            <ToggleRow
                id="gb-dd-retry"
                label="Retry failed Direct Debits"
                checked={dd.retry_failed}
                disabled={disabled}
                onChange={(value) => onChange('direct_debit', 'retry_failed', value)}
            />

            <Row
                label="Grace period after a failed payment"
                htmlFor="gb-grace"
                hint="How long a member can still sign in after a payment fails. With none, the kiosk stops them straight away and you are told they are in."
                error={errors['direct_debit.grace_period_days']}
            >
                <Select
                    id="gb-grace"
                    value={String(dd.grace_period_days ?? '')}
                    options={options.gracePeriods ?? []}
                    disabled={disabled}
                    onChange={(value) => onChange('direct_debit', 'grace_period_days', Number(value))}
                />
            </Row>

            <Row label="Cancel unpaid memberships" htmlFor="gb-cancel-rule" error={errors['direct_debit.cancel_rule']}>
                <Select
                    id="gb-cancel-rule"
                    value={dd.cancel_rule}
                    options={options.cancelRules ?? []}
                    disabled={disabled}
                    onChange={(value) => onChange('direct_debit', 'cancel_rule', value)}
                />
            </Row>

            <Row
                label="Refund policy"
                htmlFor="gb-refund-policy"
                hint="Shown to members when they ask for a refund. Leave blank to say nothing."
                error={errors['direct_debit.refund_policy']}
            >
                <textarea
                    id="gb-refund-policy"
                    className="gb-textarea"
                    rows={4}
                    maxLength={1000}
                    value={dd.refund_policy ?? ''}
                    disabled={disabled}
                    onChange={(event) => onChange('direct_debit', 'refund_policy', event.target.value)}
                />
            </Row>
        </Card>
    );
}
