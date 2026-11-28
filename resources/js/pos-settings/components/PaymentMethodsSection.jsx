import React, { useState } from 'react';
import { Banner, Button, Card, CheckRow, Empty, Select, Toggle } from './bits';
import { send } from '../api';

/**
 * Which tenders each till offers.
 *
 * Nothing ticked is a real answer — the owner has switched every tender off and
 * that till cannot take money — so it is told apart from "never set up", which
 * leaves the till offering everything.
 */
export default function PaymentMethodsSection({ payload, onPayload, onToast }) {
    const [rows, setRows] = useState(() => payload.registers.map((register) => ({ ...register })));
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);

    const allMethods = payload.options.paymentMethods;

    const update = (id, changes) => {
        setRows((current) => current.map((row) => (row.id === id ? { ...row, ...changes } : row)));
    };

    const toggleMethod = (row, method, on) => {
        const current = Array.isArray(row.enabledPaymentMethods)
            ? row.enabledPaymentMethods
            : allMethods.map((option) => option.value);
        const next = on ? [...new Set([...current, method])] : current.filter((value) => value !== method);
        update(row.id, { enabledPaymentMethods: next });
    };

    const submit = async () => {
        setSaving(true);
        setError(null);

        try {
            const response = await send(payload.urls.paymentMethodsUpdate, {
                body: {
                    registers: rows.map((row) => ({
                        id: row.id,
                        enabled_payment_methods: row.enabledPaymentMethods ?? null,
                        cash_confirm_required: row.cashConfirmRequired,
                        tax_display: row.taxDisplay,
                    })),
                },
            });
            onPayload(response.payload);
            setRows(response.payload.registers.map((register) => ({ ...register })));
            onToast('success', response.message ?? 'Payment methods saved.');
        } catch (failure) {
            setError(failure.message);
        } finally {
            setSaving(false);
        }
    };

    if (rows.length === 0) {
        return (
            <Card title="Payment methods">
                <Empty title="No tills yet.">Add a till first, then choose what it takes.</Empty>
            </Card>
        );
    }

    return (
        <Card
            title="Payment methods"
            sub="Set per till, so the cash desk and the studio counter can differ."
            actions={
                payload.permissions.canManage && (
                    <Button variant="primary" busy={saving} onClick={submit}>Save changes</Button>
                )
            }
        >
            {error && <Banner tone="error">{error}</Banner>}

            <div className="ps-tender-grid">
                {rows.map((row) => {
                    const limited = Array.isArray(row.enabledPaymentMethods);
                    const nothingOn = limited && row.enabledPaymentMethods.length === 0;

                    return (
                        <section className="ps-tender" key={row.id}>
                            <header className="ps-tender-head">
                                <h3>{row.name}</h3>
                                <span className="ps-row-code">{row.code}</span>
                            </header>

                            <Toggle
                                id={`ps-tender-limit-${row.id}`}
                                checked={limited}
                                onChange={(on) => update(row.id, {
                                    enabledPaymentMethods: on ? allMethods.map((option) => option.value) : null,
                                })}
                                label="Choose what this till takes"
                                sub="Off means it offers everything."
                            />

                            {limited && (
                                <div className="ps-check-grid">
                                    {allMethods.map((option) => (
                                        <CheckRow
                                            key={option.value}
                                            id={`ps-tender-${row.id}-${option.value}`}
                                            checked={row.enabledPaymentMethods.includes(option.value)}
                                            onChange={(on) => toggleMethod(row, option.value, on)}
                                            label={option.label}
                                            sub={option.help}
                                        />
                                    ))}
                                </div>
                            )}

                            {nothingOn && <Banner>This till cannot take any payment while nothing is ticked.</Banner>}

                            <Toggle
                                id={`ps-tender-cash-${row.id}`}
                                checked={row.cashConfirmRequired}
                                onChange={(value) => update(row.id, { cashConfirmRequired: value })}
                                label="Ask before taking cash"
                                sub="A last check before a cash sale goes through."
                            />

                            <div className="ps-field">
                                <label className="ps-label" htmlFor={`ps-tender-tax-${row.id}`}>Tax on the cart</label>
                                <Select
                                    id={`ps-tender-tax-${row.id}`}
                                    value={row.taxDisplay}
                                    onChange={(value) => update(row.id, { taxDisplay: value })}
                                    options={payload.options.taxDisplay}
                                />
                            </div>
                        </section>
                    );
                })}
            </div>
        </Card>
    );
}
