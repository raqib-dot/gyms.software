import React from 'react';
import { Card, Row, Select, ToggleRow } from './ui.jsx';

/**
 * How a charge behaves. Which methods the gym offers is the Payment methods
 * card above; only a method switched on there can be made the default here.
 */
export default function BillingPreferencesCard({
    form,
    options,
    errors,
    disabled,
    onChange,
}) {
    const billing = form.billing ?? {};
    const accepted = form.accepted_methods ?? [];

    const defaultOptions = [
        { value: '', label: 'No default' },
        ...(options.methods ?? []).filter((method) => accepted.includes(method.value)),
    ];

    return (
        <Card
            id="gb-preferences"
            title="Billing preferences"
            description="How members pay, and what happens when a payment does not go through."
        >
            <Row label="Default payment method" htmlFor="gb-default-method" error={errors['billing.default_method']}>
                <Select
                    id="gb-default-method"
                    value={billing.default_method}
                    options={defaultOptions}
                    disabled={disabled}
                    error={errors['billing.default_method']}
                    onChange={(value) => onChange('billing', 'default_method', value)}
                />
            </Row>

            <ToggleRow
                id="gb-auto-recurring"
                label="Use the default for recurring memberships"
                checked={billing.auto_select_recurring}
                disabled={disabled}
                onChange={(value) => onChange('billing', 'auto_select_recurring', value)}
            />

            <Row label="When a payment fails" htmlFor="gb-retry-rule" error={errors['billing.retry_rule']}>
                <Select
                    id="gb-retry-rule"
                    value={billing.retry_rule}
                    options={options.retryRules ?? []}
                    disabled={disabled}
                    onChange={(value) => onChange('billing', 'retry_rule', value)}
                />
            </Row>

            <ToggleRow
                id="gb-partial"
                label="Allow part payments"
                checked={billing.partial_payments}
                disabled={disabled}
                onChange={(value) => onChange('billing', 'partial_payments', value)}
            />

            <ToggleRow
                id="gb-billing-address"
                label="Ask for a billing address"
                checked={billing.require_billing_address}
                disabled={disabled}
                onChange={(value) => onChange('billing', 'require_billing_address', value)}
            />

            <ToggleRow
                id="gb-receipts"
                label="Email a receipt automatically"
                checked={billing.automatic_receipts}
                disabled={disabled}
                onChange={(value) => onChange('billing', 'automatic_receipts', value)}
            />

            <ToggleRow
                id="gb-store-cards"
                label="Save cards for next time"
                checked={billing.store_cards}
                disabled={disabled}
                onChange={(value) => onChange('billing', 'store_cards', value)}
            />
        </Card>
    );
}
