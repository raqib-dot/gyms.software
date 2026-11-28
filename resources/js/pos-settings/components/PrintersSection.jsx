import React, { useState } from 'react';
import { Pencil, Plus, Printer, Trash2, X } from 'lucide-react';
import { Banner, Button, Card, Empty, Field, Pill, Select, TextInput, Toggle } from './bits';
import { send, withId } from '../api';

const blankPrinter = () => ({
    id: null,
    name: '',
    connectionType: 'network',
    address: '',
    paperSize: '80mm',
    isDefault: false,
    isActive: true,
});

function PrinterForm({ payload, printer, onCancel, onSaved }) {
    const [form, setForm] = useState(() => ({ ...printer }));
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);

    const set = (key, value) => setForm((current) => ({ ...current, [key]: value }));

    const submit = async () => {
        setSaving(true);
        setError(null);

        try {
            const url = form.id ? withId(payload.urls.printerUpdate, form.id) : payload.urls.printersStore;
            const response = await send(url, {
                body: {
                    name: form.name,
                    connection_type: form.connectionType,
                    address: form.address,
                    paper_size: form.paperSize,
                    is_default: form.isDefault,
                    is_active: form.isActive,
                },
            });
            onSaved(response);
        } catch (failure) {
            setError(failure.message);
            setSaving(false);
        }
    };

    return (
        <div className="ps-drawer" role="dialog" aria-modal="true" aria-label={form.id ? 'Edit printer' : 'Add a printer'}>
            <div className="ps-drawer-backdrop" onClick={onCancel} />
            <div className="ps-drawer-panel">
                <header className="ps-drawer-head">
                    <h2>{form.id ? 'Edit printer' : 'Add a printer'}</h2>
                    <button type="button" className="ps-icon-btn" onClick={onCancel} aria-label="Close">
                        <X size={16} />
                    </button>
                </header>

                <div className="ps-drawer-body">
                    {error && <Banner tone="error">{error}</Banner>}

                    <div className="ps-grid">
                        <Field label="Name" htmlFor="ps-pr-name" hint="Where it sits, like Front desk.">
                            <TextInput id="ps-pr-name" value={form.name} onChange={(value) => set('name', value)} maxLength={80} />
                        </Field>
                        <Field label="Connection" htmlFor="ps-pr-conn">
                            <Select
                                id="ps-pr-conn"
                                value={form.connectionType}
                                onChange={(value) => set('connectionType', value)}
                                options={payload.options.connectionTypes}
                            />
                        </Field>
                        <Field
                            label="IP address"
                            htmlFor="ps-pr-address"
                            hint={form.connectionType === 'network' ? 'The address printed on the printer, like 192.168.0.50.' : 'Not needed for this connection.'}
                        >
                            <TextInput
                                id="ps-pr-address"
                                value={form.address}
                                onChange={(value) => set('address', value)}
                                maxLength={120}
                                disabled={form.connectionType !== 'network'}
                            />
                        </Field>
                        <Field label="Paper size" htmlFor="ps-pr-paper">
                            <Select
                                id="ps-pr-paper"
                                value={form.paperSize}
                                onChange={(value) => set('paperSize', value)}
                                options={payload.options.paperSizes.map((size) => ({ value: size, label: size }))}
                            />
                        </Field>
                    </div>

                    <div className="ps-split">
                        <Toggle
                            id="ps-pr-default"
                            checked={form.isDefault}
                            onChange={(value) => set('isDefault', value)}
                            label="Use this one by default"
                            sub="A till with no printer of its own prints here."
                        />
                        <Toggle
                            id="ps-pr-active"
                            checked={form.isActive}
                            onChange={(value) => set('isActive', value)}
                            label="Printer is in use"
                            sub="Switch off one that has been unplugged."
                        />
                    </div>
                </div>

                <footer className="ps-drawer-foot">
                    <Button onClick={onCancel}>Cancel</Button>
                    <Button variant="primary" busy={saving} onClick={submit}>
                        {form.id ? 'Save printer' : 'Add printer'}
                    </Button>
                </footer>
            </div>
        </div>
    );
}

export default function PrintersSection({ payload, onPayload, onToast }) {
    const [editing, setEditing] = useState(null);
    const [removingId, setRemovingId] = useState(null);

    const remove = async (printer) => {
        setRemovingId(printer.id);
        try {
            const response = await send(withId(payload.urls.printerDestroy, printer.id), { body: {} });
            onPayload(response.payload);
            onToast('success', response.message ?? 'Printer removed.');
        } catch (failure) {
            onToast('error', failure.message);
        } finally {
            setRemovingId(null);
        }
    };

    return (
        <>
            <Card
                title="Printers"
                sub="Receipt printers this gym can print to. Each till picks one."
                actions={
                    payload.permissions.canManage && (
                        <Button variant="primary" icon={Plus} onClick={() => setEditing(blankPrinter())}>
                            Add a printer
                        </Button>
                    )
                }
            >
                {payload.printers.length === 0 ? (
                    <Empty title="No printers yet.">
                        Add one here, or let a till add it from the device hub when it finds one on the counter.
                    </Empty>
                ) : (
                    <ul className="ps-list">
                        {payload.printers.map((printer) => (
                            <li key={printer.id} className={`ps-row${printer.isActive ? '' : ' is-off'}`}>
                                <div className="ps-row-main">
                                    <span className="ps-row-icon" aria-hidden="true"><Printer size={16} /></span>
                                    <div className="ps-row-copy">
                                        <p className="ps-row-title">{printer.name}</p>
                                        <p className="ps-row-sub">
                                            {printer.connectionType.replace('_', ' ')}
                                            {printer.address ? ` · ${printer.address}` : ''}
                                            {` · ${printer.paperSize}`}
                                        </p>
                                    </div>
                                </div>
                                <div className="ps-row-tags">
                                    {printer.isDefault && <Pill tone="blue">Default</Pill>}
                                    {!printer.isActive && <Pill tone="muted">Switched off</Pill>}
                                </div>
                                {payload.permissions.canManage && (
                                    <div className="ps-row-actions">
                                        <Button icon={Pencil} onClick={() => setEditing(printer)}>Edit</Button>
                                        <Button icon={Trash2} busy={removingId === printer.id} onClick={() => remove(printer)}>
                                            Remove
                                        </Button>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                <Banner tone="info">
                    A till only prints when the till app is running on that device. Anything waiting shows in the
                    print queue on the till itself.
                </Banner>
            </Card>

            {editing && (
                <PrinterForm
                    payload={payload}
                    printer={editing}
                    onCancel={() => setEditing(null)}
                    onSaved={(response) => {
                        setEditing(null);
                        onPayload(response.payload);
                        onToast('success', response.message ?? 'Printer saved.');
                    }}
                />
            )}
        </>
    );
}
