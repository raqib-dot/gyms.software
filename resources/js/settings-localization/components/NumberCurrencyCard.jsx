import React, { useMemo } from 'react';
import { Card, Field, Note, Select } from './ui.jsx';
import { formatNumber } from '../formatting.js';

const SAMPLE = 1234.56;

/**
 * Currency plus the two separators. The "Number format" picker is a shortcut:
 * it lists every valid separator pair and sets both at once; the two selects
 * underneath change them one at a time.
 */
export default function NumberCurrencyCard({ form, options, errors, disabled, onChange, onNumberChange }) {
    const decimals = options.decimalSeparators ?? [];
    const thousands = options.thousandsSeparators ?? [];

    const charOf = (list, value) => list.find((option) => option.value === value)?.char ?? '';

    const pairs = useMemo(() => {
        const combos = [];

        for (const thousand of thousands) {
            for (const decimal of decimals) {
                if (thousand.char === decimal.char) {
                    continue;
                }

                combos.push({
                    value: `${thousand.value}|${decimal.value}`,
                    label: formatNumber(SAMPLE, decimal.char, thousand.char),
                });
            }
        }

        return combos;
    }, [decimals, thousands]);

    const pairValue = `${form.numbers.thousands_separator}|${form.numbers.decimal_separator}`;

    return (
        <Card
            id="lz-number-currency"
            title="Number & currency format"
            description="How numbers and money amounts are written."
        >
            <div className="lz-stack">
                <Field
                    label="Currency"
                    htmlFor="lz-currency"
                    hint="Your membership plans switch to this currency too. If members already pay you in the current currency, the plans are not switched. Contact support to switch them."
                    error={errors.currency}
                >
                    <Select
                        id="lz-currency"
                        value={form.currency}
                        disabled={disabled}
                        error={errors.currency}
                        options={options.currencies ?? []}
                        onChange={(value) => onChange('currency', value)}
                    />
                </Field>

                <Field label="Number format" htmlFor="lz-number-format">
                    <Select
                        id="lz-number-format"
                        value={pairValue}
                        disabled={disabled}
                        options={pairs}
                        onChange={(value) => {
                            const [thousand, decimal] = value.split('|');
                            onNumberChange('thousands_separator', thousand);
                            onNumberChange('decimal_separator', decimal);
                        }}
                    />
                </Field>

                <Field
                    label="Decimal separator"
                    htmlFor="lz-decimal-separator"
                    error={errors['numbers.decimal_separator']}
                >
                    <Select
                        id="lz-decimal-separator"
                        value={form.numbers.decimal_separator}
                        disabled={disabled}
                        error={errors['numbers.decimal_separator']}
                        options={decimals}
                        onChange={(value) => onNumberChange('decimal_separator', value)}
                    />
                </Field>

                <Field
                    label="Thousands separator"
                    htmlFor="lz-thousands-separator"
                    error={errors['numbers.thousands_separator']}
                >
                    <Select
                        id="lz-thousands-separator"
                        value={form.numbers.thousands_separator}
                        disabled={disabled}
                        error={errors['numbers.thousands_separator']}
                        options={thousands}
                        onChange={(value) => onNumberChange('thousands_separator', value)}
                    />
                </Field>

                {charOf(decimals, form.numbers.decimal_separator) === charOf(thousands, form.numbers.thousands_separator) ? (
                    <p className="lz-error">The decimal and thousands separators cannot be the same character.</p>
                ) : null}
            </div>
        </Card>
    );
}
