import React, { useMemo, useState } from 'react';
import { CreditCard, Monitor, Pencil, Plus, Printer, Trash2, X } from 'lucide-react';
import { Banner, Button, Card, CheckRow, Empty, Field, Pill, Select, TextInput, Toggle } from './bits';
import { send, withId } from '../api';

const blankRegister = () => ({
    id: null,
    name: '',
    code: '',
    isActive: true,
    defaultFloat: 0,
    cardReaderId: null,
    receiptPrinterId: null,
    enabledPaymentMethods: null,
    cashConfirmRequired: true,
    taxDisplay: 'inherit',
    staff: [],
});

const money = (gym, value) => `${gym.currencySymbol}${Number(value || 0).toFixed(2)}`;

function RegisterForm({ payload, register, onCancel, onSaved }) {
    const [form, setForm] = useState(() => ({ ...register }));
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);

    const set = (key, value) => setForm((current) => ({ ...current, [key]: value }));

    const allMethods = payload.options.paymentMethods;
    const limited = Array.isArray(form.enabledPaymentMethods);

    const toggleMethod = (method, on) => {
        const current = limited ? form.enabledPaymentMethods : allMethods.map((option) => option.value);
        const next = on ? [...new Set([...current, method])] : current.filter((value) => value !== method);
        set('enabledPaymentMethods', next);
    };

    const people = payload.staff ?? [];
    const staffRows = form.staff ?? [];
    const staffRow = (userId) => staffRows.find((row) => row.userId === userId);

    const toggleStaff = (userId, on) => {
        const others = staffRows.filter((row) => row.userId !== userId);
        set('staff', on ? [...others, { userId, canDiscount: false, canRefund: false }] : others);
    };

    const setStaffFlag = (userId, key, value) => {
        set('staff', staffRows.map((row) => (row.userId === userId ? { ...row, [key]: value } : row)));
    };

    const submit = async () => {
        setSaving(true);
        setError(null);

        const body = {
            name: form.name,
            code: form.code,
            is_active: form.isActive,
            default_float: Number(form.defaultFloat || 0),
            stripe_terminal_reader_id: form.cardReaderId ?? null,
            receipt_printer_id: form.receiptPrinterId ?? null,
            enabled_payment_methods: form.enabledPaymentMethods ?? null,
            cash_confirm_required: form.cashConfirmRequired,
            tax_display: form.taxDisplay,
            staff: staffRows.map((row) => ({
                user_id: row.userId,
                can_discount: row.canDiscount,
                can_refund: row.canRefund,
            })),
        };

        try {
            const url = form.id
                ? withId(payload.urls.registerUpdate, form.id)
                : payload.urls.registersStore;
            const response = await send(url, { body });
            onSaved(response);
        } catch (failure) {
            setError(failure.message);
            setSaving(false);
        }
    };

    return (
        <div className="ps-drawer" role="dialog" aria-modal="true" aria-label={form.id ? 'Edit till' : 'Add a till'}>
            <div className="ps-drawer-backdrop" onClick={onCancel} />
            <div className="ps-drawer-panel">
                <header className="ps-drawer-head">
                    <h2>{form.id ? 'Edit till' : 'Add a till'}</h2>
                    <button type="button" className="ps-icon-btn" onClick={onCancel} aria-label="Close">
                        <X size={16} />
                    </button>
                </header>

                <div className="ps-drawer-body">
                    {error && <Banner tone="error">{error}</Banner>}

                    <div className="ps-grid">
                        <Field label="Name" htmlFor="ps-reg-name" hint="What staff call this desk.">
                            <TextInput id="ps-reg-name" value={form.name} onChange={(value) => set('name', value)} maxLength={60} />
                        </Field>
                        <Field label="Code" htmlFor="ps-reg-code" hint="Shows on reports next to every sale.">
                            <TextInput
                                id="ps-reg-code"
                                value={form.code}
                                onChange={(value) => set('code', value.toUpperCase())}
                                maxLength={32}
                            />
                        </Field>
                        <Field label="Opening float" htmlFor="ps-reg-float" hint="Offered when a shift opens on this till.">
                            <TextInput
                                id="ps-reg-float"
                                type="number"
                                min="0"
                                step="0.01"
                                value={form.defaultFloat}
                                onChange={(value) => set('defaultFloat', value)}
                            />
                        </Field>
                        <Field label="Tax on the cart" htmlFor="ps-reg-tax">
                            <Select
                                id="ps-reg-tax"
                                value={form.taxDisplay}
                                onChange={(value) => set('taxDisplay', value)}
                                options={payload.options.taxDisplay}
                            />
                        </Field>
                        <Field
                            label="Card reader"
                            htmlFor="ps-reg-reader"
                            hint={payload.readers.length === 0 ? 'No card readers registered yet.' : 'Taps on this desk go to this reader.'}
                        >
                            <Select
                                id="ps-reg-reader"
                                value={form.cardReaderId ?? ''}
                                onChange={(value) => set('cardReaderId', value === '' ? null : Number(value))}
                                placeholder="No reader"
                                options={payload.readers.map((reader) => ({
                                    value: reader.id,
                                    label: reader.isSimulated ? `${reader.name} (test reader)` : reader.name,
                                }))}
                            />
                        </Field>
                        <Field
                            label="Receipt printer"
                            htmlFor="ps-reg-printer"
                            hint={payload.printers.length === 0 ? 'No printers set up yet.' : 'Receipts from this desk print here.'}
                        >
                            <Select
                                id="ps-reg-printer"
                                value={form.receiptPrinterId ?? ''}
                                onChange={(value) => set('receiptPrinterId', value === '' ? null : Number(value))}
                                placeholder="No printer"
                                options={payload.printers.map((printer) => ({ value: printer.id, label: printer.name }))}
                            />
                        </Field>
                    </div>

                    <div className="ps-split">
                        <Toggle
                            id="ps-reg-active"
                            checked={form.isActive}
                            onChange={(value) => set('isActive', value)}
                            label="Till is in use"
                            sub="Switch off a desk that is not staffed at the moment."
                        />
                        <Toggle
                            id="ps-reg-cash-confirm"
                            checked={form.cashConfirmRequired}
                            onChange={(value) => set('cashConfirmRequired', value)}
                            label="Ask before taking cash"
                            sub="A last check so a stray tap cannot book a cash payment."
                        />
                    </div>

                    <div className="ps-methods">
                        <Toggle
                            id="ps-reg-limit-methods"
                            checked={limited}
                            onChange={(on) => set('enabledPaymentMethods', on ? allMethods.map((option) => option.value) : null)}
                            label="Choose which payments this till takes"
                            sub="Leave this off and the till offers everything."
                        />
                        {limited && (
                            <div className="ps-check-grid">
                                {allMethods.map((option) => (
                                    <CheckRow
                                        key={option.value}
                                        id={`ps-reg-method-${option.value}`}
                                        checked={form.enabledPaymentMethods.includes(option.value)}
                                        onChange={(on) => toggleMethod(option.value, on)}
                                        label={option.label}
                                        sub={option.help}
                                    />
                                ))}
                            </div>
                        )}
                        {limited && form.enabledPaymentMethods.length === 0 && (
                            <Banner>Nothing is ticked, so this till cannot take any payment at all.</Banner>
                        )}
                    </div>

                    <div className="ps-methods">
                        <div className="ps-toggle-copy">
                            <p className="ps-toggle-label">Front desk staff on this till</p>
                            <p className="ps-toggle-sub">
                                Tick the front desk staff who work this till. Owners and managers can use every till.
                            </p>
                        </div>
                        {people.length === 0 ? (
                            <p className="ps-hint">This gym has no front desk accounts yet.</p>
                        ) : (
                            people.map((person) => {
                                const row = staffRow(person.id);

                                return (
                                    <div key={person.id} className="ps-check-grid">
                                        <CheckRow
                                            id={`ps-reg-staff-${person.id}`}
                                            checked={Boolean(row)}
                                            onChange={(on) => toggleStaff(person.id, on)}
                                            label={person.name}
                                        />
                                        {row && (
                                            <CheckRow
                                                id={`ps-reg-staff-${person.id}-discount`}
                                                checked={row.canDiscount}
                                                onChange={(on) => setStaffFlag(person.id, 'canDiscount', on)}
                                                label="Can give discounts"
                                                sub="Without this, a manager approves each one."
                                            />
                                        )}
                                        {row && (
                                            <CheckRow
                                                id={`ps-reg-staff-${person.id}-refund`}
                                                checked={row.canRefund}
                                                onChange={(on) => setStaffFlag(person.id, 'canRefund', on)}
                                                label="Can refund and void sales"
                                                sub="Without this, a manager approves each one."
                                            />
                                        )}
                                    </div>
                                );
                            })
                        )}
                    </div>
                </div>

                <footer className="ps-drawer-foot">
                    <Button onClick={onCancel}>Cancel</Button>
                    <Button variant="primary" busy={saving} onClick={submit}>
                        {form.id ? 'Save till' : 'Add till'}
                    </Button>
                </footer>
            </div>
        </div>
    );
}

export default function RegistersSection({ payload, onPayload, onToast }) {
    const [editing, setEditing] = useState(null);
    const [removingId, setRemovingId] = useState(null);

    const readersById = useMemo(
        () => Object.fromEntries(payload.readers.map((reader) => [reader.id, reader])),
        [payload.readers]
    );
    const printersById = useMemo(
        () => Object.fromEntries(payload.printers.map((printer) => [printer.id, printer])),
        [payload.printers]
    );

    const remove = async (register) => {
        setRemovingId(register.id);
        try {
            const response = await send(withId(payload.urls.registerDestroy, register.id), { body: {} });
            onPayload(response.payload);
            onToast('success', response.message ?? 'Till removed.');
        } catch (failure) {
            onToast('error', failure.message);
        } finally {
            setRemovingId(null);
        }
    };

    return (
        <>
            <Card
                title="Tills"
                sub="One row per desk that takes money. The code is what shows on a report."
                actions={
                    payload.permissions.canManage && (
                        <Button variant="primary" icon={Plus} onClick={() => setEditing(blankRegister())}>
                            Add a till
                        </Button>
                    )
                }
            >
                {payload.registers.length === 0 ? (
                    <Empty title="No tills yet.">
                        Add one for each desk that takes money. Staff pick their till when they open the day.
                    </Empty>
                ) : (
                    <ul className="ps-list">
                        {payload.registers.map((register) => (
                            <li key={register.id} className={`ps-row${register.isActive ? '' : ' is-off'}`}>
                                <div className="ps-row-main">
                                    <span className="ps-row-icon" aria-hidden="true"><Monitor size={16} /></span>
                                    <div className="ps-row-copy">
                                        <p className="ps-row-title">
                                            {register.name}
                                            <span className="ps-row-code">{register.code}</span>
                                        </p>
                                        <p className="ps-row-sub">
                                            Float {money(payload.gym, register.defaultFloat)}
                                            {register.cardReaderId && readersById[register.cardReaderId]
                                                ? ` · ${readersById[register.cardReaderId].name}`
                                                : ''}
                                            {register.receiptPrinterId && printersById[register.receiptPrinterId]
                                                ? ` · ${printersById[register.receiptPrinterId].name}`
                                                : ''}
                                        </p>
                                    </div>
                                </div>
                                <div className="ps-row-tags">
                                    {!register.isActive && <Pill tone="muted">Switched off</Pill>}
                                    {register.openShift && <Pill tone="green">Open with {register.openShift.openedByName}</Pill>}
                                    {register.cardReaderId ? null : <Pill tone="muted"><CreditCard size={12} /> No reader</Pill>}
                                    {register.receiptPrinterId ? null : <Pill tone="muted"><Printer size={12} /> No printer</Pill>}
                                </div>
                                <div className="ps-row-actions">
                                    <a className="ps-btn ps-btn--plain" href={register.tillUrl}>Open till</a>
                                    {payload.permissions.canManage && (
                                        <>
                                            <Button icon={Pencil} onClick={() => setEditing(register)}>Edit</Button>
                                            <Button
                                                icon={Trash2}
                                                busy={removingId === register.id}
                                                onClick={() => remove(register)}
                                            >
                                                Remove
                                            </Button>
                                        </>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>

            {editing && (
                <RegisterForm
                    payload={payload}
                    register={editing}
                    onCancel={() => setEditing(null)}
                    onSaved={(response) => {
                        setEditing(null);
                        onPayload(response.payload);
                        onToast('success', response.message ?? 'Till saved.');
                    }}
                />
            )}
        </>
    );
}
