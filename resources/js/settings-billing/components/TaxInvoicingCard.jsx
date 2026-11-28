import React from 'react';
import { Card, NumberInput, Row, Select, TextInput, ToggleRow } from './ui.jsx';
import { receiptNumberExample } from '../services/receiptNumber.js';

export default function TaxInvoicingCard({ form, options, errors, disabled, onChange, onCurrencyChange }) {
    const tax = form.tax ?? {};

    return (
        <Card
            id="gb-tax"
            title="Tax and receipts"
            description="The tax shown on member receipts, and how receipts are numbered."
        >
            <Row
                label="Currency"
                htmlFor="gb-currency"
                hint="This is the same currency shown in General settings. Your membership plans switch to this currency too. If members already pay you in the current currency, the plans are not switched. Contact support to switch them."
                error={errors.currency}
            >
                <Select
                    id="gb-currency"
                    value={form.currency}
                    options={options.currencies ?? []}
                    disabled={disabled}
                    onChange={onCurrencyChange}
                />
            </Row>

            {/* Stored with the POS receipt settings, so this and POS > Receipts
                edit the same number. Here too, because a gym without the till
                add-on cannot open the POS settings. */}
            <Row
                label="VAT or tax number"
                htmlFor="gb-vat-number"
                hint="Printed on till receipts, and on member receipts issued from now on. Leave it empty if you are not registered for VAT or sales tax."
                error={errors['tax.vat_number']}
            >
                <TextInput
                    id="gb-vat-number"
                    value={tax.vat_number}
                    maxLength={40}
                    autoComplete="off"
                    disabled={disabled}
                    error={errors['tax.vat_number']}
                    onChange={(value) => onChange('tax', 'vat_number', value)}
                />
            </Row>

            <Row
                label="Tax percentage"
                htmlFor="gb-tax-percentage"
                hint="The rate used for the tax line on member receipts. Till receipts use the rate set on each product."
                error={errors['tax.percentage']}
            >
                <NumberInput
                    id="gb-tax-percentage"
                    value={tax.percentage}
                    min="0"
                    max="100"
                    step="0.01"
                    suffix="%"
                    disabled={disabled}
                    error={errors['tax.percentage']}
                    onChange={(value) => onChange('tax', 'percentage', value)}
                />
            </Row>

            <Row
                label="Tax label"
                htmlFor="gb-tax-label"
                hint="What the tax line is called on receipts."
                error={errors['tax.label']}
            >
                <TextInput
                    id="gb-tax-label"
                    value={tax.label}
                    maxLength={20}
                    disabled={disabled}
                    error={errors['tax.label']}
                    onChange={(value) => onChange('tax', 'label', value)}
                />
            </Row>

            {/* No invoice prefix or invoice number here: the app does not
                send members invoices, so those fields changed nothing. The
                saved values are still posted back unchanged. */}
            <Row
                label="Receipt prefix"
                htmlFor="gb-receipt-prefix"
                hint={`The next receipt will be ${receiptNumberExample(tax.receipt_prefix, tax.next_receipt_number)}.`}
                error={errors['tax.receipt_prefix']}
            >
                <TextInput
                    id="gb-receipt-prefix"
                    value={tax.receipt_prefix}
                    maxLength={10}
                    disabled={disabled}
                    error={errors['tax.receipt_prefix']}
                    onChange={(value) => onChange('tax', 'receipt_prefix', value)}
                />
            </Row>

            <Row
                label="Next receipt number"
                htmlFor="gb-next-receipt"
                hint="You can move this forward. A number already used is never used again."
                error={errors['tax.next_receipt_number']}
            >
                <NumberInput
                    id="gb-next-receipt"
                    value={tax.next_receipt_number}
                    min="1"
                    step="1"
                    disabled={disabled}
                    error={errors['tax.next_receipt_number']}
                    onChange={(value) => onChange('tax', 'next_receipt_number', value)}
                />
            </Row>

            <ToggleRow
                id="gb-tax-inclusive"
                label="Prices include tax"
                hint="Members pay your prices as you set them. Tax is never added on top. Turn this off if your prices have no tax in them."
                checked={tax.inclusive_pricing}
                disabled={disabled}
                onChange={(value) => onChange('tax', 'inclusive_pricing', value)}
            />

            <ToggleRow
                id="gb-tax-on-receipts"
                label="Show tax on member receipts"
                hint="Turn this on only if you are registered for VAT or sales tax. Receipts for payments made from then on show how much of each payment was tax. Receipts already issued do not change. For membership payments, Prices include tax must also be on."
                checked={Boolean(tax.show_on_receipts)}
                disabled={disabled}
                onChange={(value) => onChange('tax', 'show_on_receipts', value)}
            />

            <ToggleRow
                id="gb-pdf-receipts"
                label="Attach a PDF to receipts"
                hint="Adds a PDF copy to the receipt email."
                checked={tax.pdf_receipts}
                disabled={disabled}
                onChange={(value) => onChange('tax', 'pdf_receipts', value)}
            />
        </Card>
    );
}
