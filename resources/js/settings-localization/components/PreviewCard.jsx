import React, { useMemo } from 'react';
import { Card, Note } from './ui.jsx';
import { datePieces, formatNumber, formatPhpDate, formatTime } from '../formatting.js';

const SAMPLE_NUMBER = 1234.56;

/**
 * A sample of the current form values, computed in the browser so it tracks
 * every change before it is saved.
 */
export default function PreviewCard({ form, options }) {
    const rows = useMemo(() => {
        const now = new Date();
        const locale = (form.locale ?? 'en').replace('_', '-');
        const timeZone = form.timezone || 'UTC';

        let pieces;
        try {
            pieces = datePieces(now, locale, timeZone);
        } catch {
            pieces = datePieces(now, 'en', 'UTC');
        }

        const charOf = (list, value) => (list ?? []).find((option) => option.value === value)?.char ?? '';
        const decimalChar = charOf(options.decimalSeparators, form.numbers.decimal_separator) || '.';
        const thousandsChar = charOf(options.thousandsSeparators, form.numbers.thousands_separator);

        const dateShort = formatPhpDate(pieces, form.preferences.date_format);
        const dateLong = formatPhpDate(pieces, 'l, j F Y');
        const time = formatTime(now, form.preferences.time_format, locale, timeZone);
        const number = formatNumber(SAMPLE_NUMBER, decimalChar, thousandsChar);
        const symbol = options.currencySymbols?.[form.currency] ?? `${form.currency} `;

        return [
            { label: 'Date (short)', value: dateShort },
            { label: 'Date (long)', value: dateLong },
            { label: 'Time', value: time },
            { label: 'Date & time', value: `${dateShort} ${time}` },
            { label: 'Number', value: number },
            { label: 'Currency', value: `${symbol}${number}` },
        ];
    }, [form, options]);

    return (
        <Card
            id="lz-preview"
            title="Preview"
            description="Today's date and a sample amount, in your chosen formats."
        >
            <dl className="lz-preview-list">
                {rows.map((row) => (
                    <div key={row.label}>
                        <dt>{row.label}</dt>
                        <dd>{row.value}</dd>
                    </div>
                ))}
            </dl>

            <Note tone="green">The preview updates as you change settings, before anything is saved.</Note>
        </Card>
    );
}
