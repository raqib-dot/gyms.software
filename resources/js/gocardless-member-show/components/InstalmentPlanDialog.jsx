import React, { useEffect, useMemo, useState } from 'react';
import { X } from 'lucide-react';

/** Splits a total in pence the way the server does: leftover pence go on the first instalment. */
const splitAmounts = (totalMinor, count) => {
    if (!Number.isInteger(totalMinor) || count < 1 || totalMinor < count) {
        return [];
    }

    const base = Math.floor(totalMinor / count);
    const amounts = Array(count).fill(base);
    amounts[0] += totalMinor - base * count;

    return amounts;
};

export default function InstalmentPlanDialog({ limits, currencySymbol, busy, onClose, onSubmit }) {
    const [name, setName] = useState('');
    const [total, setTotal] = useState('');
    const [count, setCount] = useState('3');
    const [intervalUnit, setIntervalUnit] = useState('monthly');
    const [gapText, setGapText] = useState('1');
    const [startDate, setStartDate] = useState(limits.min_start_date);
    const [error, setError] = useState(null);

    useEffect(() => {
        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('keydown', handleKeyDown);
        return () => document.removeEventListener('keydown', handleKeyDown);
    }, [onClose]);

    const preview = useMemo(() => {
        const amounts = splitAmounts(Math.round(Number.parseFloat(total) * 100), Number.parseInt(count, 10));
        if (amounts.length === 0) {
            return null;
        }

        const format = (minor) => `${currencySymbol}${(minor / 100).toFixed(2)}`;
        const rest = amounts.length > 1 ? amounts[1] : amounts[0];

        return amounts[0] === rest
            ? `${amounts.length} instalments of ${format(rest)}`
            : `${format(amounts[0])} first, then ${amounts.length - 1} of ${format(rest)}`;
    }, [total, count, currencySymbol]);

    const submit = (event) => {
        event.preventDefault();

        const value = Number.parseFloat(total);
        const instalments = Number.parseInt(count, 10);
        const gap = Number.parseInt(gapText, 10);

        if (!name.trim()) {
            setError('Give the plan a name. GoCardless shows it to the member.');
            return;
        }
        if (!Number.isFinite(value) || value <= 0) {
            setError('Enter a total above zero.');
            return;
        }
        if (!Number.isInteger(instalments) || instalments < limits.min_count || instalments > limits.max_count) {
            setError(`Choose between ${limits.min_count} and ${limits.max_count} instalments.`);
            return;
        }
        if (!preview) {
            setError('The total is too small to split into that many instalments.');
            return;
        }
        if (!Number.isInteger(gap) || gap < 1) {
            setError('The gap between instalments must be at least 1.');
            return;
        }
        if (!startDate || startDate < limits.min_start_date) {
            setError('The first instalment cannot be in the past.');
            return;
        }

        setError(null);
        onSubmit({
            name: name.trim(),
            total_amount: value.toFixed(2),
            instalment_count: instalments,
            interval_unit: intervalUnit,
            interval: gap,
            start_date: startDate,
        });
    };

    return (
        <div className="gcs-overlay" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) onClose();
        }}>
            <form className="gcs-dialog" role="dialog" aria-modal="true" aria-label="Set up an instalment plan" onSubmit={submit}>
                <div className="gcs-dialog-head">
                    <h2>Set up instalment plan</h2>
                    <button type="button" className="gcm-kebab" aria-label="Close" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>

                <p className="gcs-dialog-message gcs-dialog-intro">
                    Collects a fixed total in instalments on the member&apos;s existing Direct Debit mandate.
                </p>

                <label className="gcs-field">
                    <span>Plan name</span>
                    <input
                        type="text"
                        maxLength={100}
                        value={name}
                        placeholder="e.g. Annual membership in 3 parts"
                        onChange={(event) => setName(event.target.value)}
                    />
                </label>

                <div className="gcs-field-row">
                    <label className="gcs-field">
                        <span>Total ({currencySymbol})</span>
                        <input
                            type="number"
                            min="0.02"
                            step="0.01"
                            value={total}
                            onChange={(event) => setTotal(event.target.value)}
                        />
                    </label>

                    <label className="gcs-field">
                        <span>Instalments</span>
                        <input
                            type="number"
                            min={limits.min_count}
                            max={limits.max_count}
                            step="1"
                            value={count}
                            onChange={(event) => setCount(event.target.value)}
                        />
                    </label>
                </div>

                <div className="gcs-field-row">
                    <label className="gcs-field">
                        <span>Every</span>
                        <input
                            type="number"
                            min="1"
                            max="12"
                            step="1"
                            value={gapText}
                            onChange={(event) => setGapText(event.target.value)}
                        />
                    </label>

                    <label className="gcs-field">
                        <span>Unit</span>
                        <select value={intervalUnit} onChange={(event) => setIntervalUnit(event.target.value)}>
                            <option value="weekly">{gapText === '1' ? 'Week' : 'Weeks'}</option>
                            <option value="monthly">{gapText === '1' ? 'Month' : 'Months'}</option>
                        </select>
                    </label>
                </div>

                <label className="gcs-field">
                    <span>First instalment</span>
                    <input
                        type="date"
                        min={limits.min_start_date}
                        value={startDate}
                        onChange={(event) => setStartDate(event.target.value)}
                    />
                </label>

                {preview && <p className="gcs-dialog-hint">{preview}</p>}
                <p className="gcs-dialog-hint">
                    GoCardless turns down a first date earlier than the mandate can next be charged. Pick a later date if that happens.
                </p>

                {error && <p className="gcs-dialog-error">{error}</p>}

                <div className="gcs-dialog-actions">
                    <button type="button" className="gcm-button" onClick={onClose}>Cancel</button>
                    <button type="submit" className="gcm-button gcm-button-dark" disabled={busy}>
                        {busy ? 'Setting up…' : 'Set up plan'}
                    </button>
                </div>
            </form>
        </div>
    );
}
