import React, { useState } from 'react';
import { Banknote, Info, Loader2, Lock } from 'lucide-react';
import { formatDateTime, formatMinorAmount } from '../lib/format';

const initialCreateForm = {
    gym_id: '',
    mode: 'withdrawal',
    amount_minor: '',
    description: '',
    recipient_bank_account_id: '',
    execution_date: '',
    reference: '',
};

const GymSelect = ({ id, gyms, value, onChange }) => (
    <div className="gcp-field">
        <label htmlFor={id}>Gym</label>
        <div className="gcp-input-wrap">
            <select id={id} value={value} onChange={(event) => onChange(event.target.value)}>
                <option value="">Select a gym…</option>
                {gyms.map((gym) => (
                    <option key={gym.id} value={gym.id}>
                        {gym.name}{gym.environment ? ` (${gym.environment.toUpperCase()})` : ''}
                    </option>
                ))}
            </select>
        </div>
    </div>
);

export default function OutboundConsole({ outbound, onCreate, onApprove, onCancel }) {
    const [createForm, setCreateForm] = useState(initialCreateForm);
    const [approveForm, setApproveForm] = useState({ gym_id: '', outbound_payment_id: '' });
    const [cancelForm, setCancelForm] = useState({ gym_id: '', outbound_payment_id: '' });
    const [busy, setBusy] = useState(null);

    const enabled = Boolean(outbound?.enabled);
    const gyms = outbound?.connectedGyms ?? [];
    const operations = outbound?.operations ?? [];
    const otherNodeGymCount = Number(outbound?.otherNodeGymCount ?? 0);
    // The console acts with the connection stored on the admin node, so gyms
    // hosted on client nodes are left out of the pickers.
    const otherNodeNote = otherNodeGymCount > 0
        ? `${otherNodeGymCount === 1
            ? '1 connected gym is hosted on another node and is not listed.'
            : `${otherNodeGymCount} connected gyms are hosted on other nodes and are not listed.`
        } This console only works for gyms hosted on the admin node.`
        : null;

    const run = async (key, action, body, reset) => {
        if (busy) {
            return;
        }
        setBusy(key);
        const ok = await action(body);
        if (ok) {
            reset();
        }
        setBusy(null);
    };

    return (
        <section className="gcp-card gcp-panel">
            <div className="gcp-card-head">
                <div>
                    <h2>
                        <span className="gcp-head-icon"><Banknote size={13} aria-hidden="true" /></span>
                        Outbound Payments Console
                    </h2>
                    <p className="gcp-subtle">Manage refunds, payouts and disbursements for connected gyms.</p>
                    {enabled && gyms.length > 0 && otherNodeNote ? <p className="gcp-subtle">{otherNodeNote}</p> : null}
                </div>
            </div>

            {!enabled ? (
                <div className="gcp-outbound-disabled">
                    <div className="gcp-outbound-disabled-info">
                        <span className="gcp-outbound-disabled-icon"><Info size={15} aria-hidden="true" /></span>
                        <div>
                            <p className="gcp-outbound-disabled-title">Outbound payments are currently disabled.</p>
                            <p className="gcp-subtle">Enable outbound payments in Advanced Product Flows to activate this console.</p>
                        </div>
                    </div>
                    <button type="button" className="gcp-btn" disabled>
                        <Lock size={14} aria-hidden="true" />
                        Open Console
                    </button>
                </div>
            ) : gyms.length === 0 ? (
                <div className="gcp-outbound-disabled">
                    <div className="gcp-outbound-disabled-info">
                        <span className="gcp-outbound-disabled-icon"><Info size={15} aria-hidden="true" /></span>
                        <div>
                            <p className="gcp-outbound-disabled-title">
                                {otherNodeNote ? 'No connected gyms on the admin node.' : 'No connected gyms found.'}
                            </p>
                            <p className="gcp-subtle">
                                {otherNodeNote ?? 'Outbound payments need a gym with a connected GoCardless account.'}
                            </p>
                        </div>
                    </div>
                </div>
            ) : (
                <div className="gcp-outbound-forms">
                    <div className="gcp-outbound-form">
                        <h3>Create outbound payment</h3>
                        <GymSelect
                            id="gcp-outbound-create-gym"
                            gyms={gyms}
                            value={createForm.gym_id}
                            onChange={(value) => setCreateForm((prev) => ({ ...prev, gym_id: value }))}
                        />
                        <div className="gcp-field">
                            <label htmlFor="gcp-outbound-mode">Mode</label>
                            <div className="gcp-input-wrap">
                                <select
                                    id="gcp-outbound-mode"
                                    value={createForm.mode}
                                    onChange={(event) => setCreateForm((prev) => ({ ...prev, mode: event.target.value }))}
                                >
                                    <option value="withdrawal">Withdrawal (business account)</option>
                                    <option value="recipient">Recipient bank account</option>
                                </select>
                            </div>
                        </div>
                        <div className="gcp-field">
                            <label htmlFor="gcp-outbound-amount">Amount (minor units)</label>
                            <div className="gcp-input-wrap">
                                <input
                                    id="gcp-outbound-amount"
                                    type="number"
                                    min="1"
                                    step="1"
                                    placeholder="1000"
                                    value={createForm.amount_minor}
                                    onChange={(event) => setCreateForm((prev) => ({ ...prev, amount_minor: event.target.value }))}
                                />
                            </div>
                        </div>
                        <div className="gcp-field">
                            <label htmlFor="gcp-outbound-description">Description</label>
                            <div className="gcp-input-wrap">
                                <input
                                    id="gcp-outbound-description"
                                    type="text"
                                    placeholder="Reward payout for March"
                                    value={createForm.description}
                                    onChange={(event) => setCreateForm((prev) => ({ ...prev, description: event.target.value }))}
                                />
                            </div>
                        </div>
                        {createForm.mode === 'recipient' ? (
                            <div className="gcp-field">
                                <label htmlFor="gcp-outbound-recipient">Recipient bank account ID</label>
                                <div className="gcp-input-wrap">
                                    <input
                                        id="gcp-outbound-recipient"
                                        type="text"
                                        placeholder="BA123456789"
                                        value={createForm.recipient_bank_account_id}
                                        onChange={(event) => setCreateForm((prev) => ({ ...prev, recipient_bank_account_id: event.target.value }))}
                                    />
                                </div>
                            </div>
                        ) : null}
                        <div className="gcp-flow-fields">
                            <div className="gcp-field">
                                <label htmlFor="gcp-outbound-date">Execution date</label>
                                <div className="gcp-input-wrap">
                                    <input
                                        id="gcp-outbound-date"
                                        type="date"
                                        value={createForm.execution_date}
                                        onChange={(event) => setCreateForm((prev) => ({ ...prev, execution_date: event.target.value }))}
                                    />
                                </div>
                            </div>
                            <div className="gcp-field">
                                <label htmlFor="gcp-outbound-reference">Reference</label>
                                <div className="gcp-input-wrap">
                                    <input
                                        id="gcp-outbound-reference"
                                        type="text"
                                        placeholder="APR-REWARD-01"
                                        value={createForm.reference}
                                        onChange={(event) => setCreateForm((prev) => ({ ...prev, reference: event.target.value }))}
                                    />
                                </div>
                            </div>
                        </div>
                        <button
                            type="button"
                            className="gcp-btn is-primary"
                            disabled={Boolean(busy) || !createForm.gym_id || !createForm.amount_minor || !createForm.description}
                            onClick={() => run('create', onCreate, createForm, () => setCreateForm(initialCreateForm))}
                        >
                            {busy === 'create' ? <Loader2 size={14} className="gcp-spin" aria-hidden="true" /> : null}
                            Create outbound payment
                        </button>
                    </div>

                    <div className="gcp-outbound-form">
                        <h3>Approve outbound payment</h3>
                        <GymSelect
                            id="gcp-outbound-approve-gym"
                            gyms={gyms}
                            value={approveForm.gym_id}
                            onChange={(value) => setApproveForm((prev) => ({ ...prev, gym_id: value }))}
                        />
                        <div className="gcp-field">
                            <label htmlFor="gcp-outbound-approve-id">Outbound payment ID</label>
                            <div className="gcp-input-wrap">
                                <input
                                    id="gcp-outbound-approve-id"
                                    type="text"
                                    placeholder="OUT123"
                                    value={approveForm.outbound_payment_id}
                                    onChange={(event) => setApproveForm((prev) => ({ ...prev, outbound_payment_id: event.target.value }))}
                                />
                            </div>
                        </div>
                        <button
                            type="button"
                            className="gcp-btn"
                            disabled={Boolean(busy) || !approveForm.gym_id || !approveForm.outbound_payment_id}
                            onClick={() => run('approve', onApprove, approveForm, () => setApproveForm({ gym_id: '', outbound_payment_id: '' }))}
                        >
                            {busy === 'approve' ? <Loader2 size={14} className="gcp-spin" aria-hidden="true" /> : null}
                            Approve payment
                        </button>
                    </div>

                    <div className="gcp-outbound-form">
                        <h3>Cancel outbound payment</h3>
                        <GymSelect
                            id="gcp-outbound-cancel-gym"
                            gyms={gyms}
                            value={cancelForm.gym_id}
                            onChange={(value) => setCancelForm((prev) => ({ ...prev, gym_id: value }))}
                        />
                        <div className="gcp-field">
                            <label htmlFor="gcp-outbound-cancel-id">Outbound payment ID</label>
                            <div className="gcp-input-wrap">
                                <input
                                    id="gcp-outbound-cancel-id"
                                    type="text"
                                    placeholder="OUT123"
                                    value={cancelForm.outbound_payment_id}
                                    onChange={(event) => setCancelForm((prev) => ({ ...prev, outbound_payment_id: event.target.value }))}
                                />
                            </div>
                        </div>
                        <button
                            type="button"
                            className="gcp-btn"
                            disabled={Boolean(busy) || !cancelForm.gym_id || !cancelForm.outbound_payment_id}
                            onClick={() => run('cancel', onCancel, cancelForm, () => setCancelForm({ gym_id: '', outbound_payment_id: '' }))}
                        >
                            {busy === 'cancel' ? <Loader2 size={14} className="gcp-spin" aria-hidden="true" /> : null}
                            Cancel payment
                        </button>
                    </div>
                </div>
            )}

            {operations.length ? (
                <div className="gcp-outbound-ops gcp-table-wrap">
                    <table className="gcp-table">
                        <thead>
                            <tr>
                                <th>When</th>
                                <th>Gym</th>
                                <th>Action</th>
                                <th>Outbound ID</th>
                                <th>Status</th>
                                <th>Amount</th>
                                <th>Description</th>
                            </tr>
                        </thead>
                        <tbody>
                            {operations.map((operation) => (
                                <tr key={operation.id}>
                                    <td>{formatDateTime(operation.occurredAt) ?? '—'}</td>
                                    <td><span className="gcp-table-strong">{operation.gymName || '—'}</span></td>
                                    <td>
                                        {operation.action ? operation.action.toUpperCase() : '—'}
                                        {operation.mode ? ` · ${operation.mode}` : ''}
                                    </td>
                                    <td><span className="gcp-mono">{operation.outboundPaymentId || '—'}</span></td>
                                    <td>{operation.status || '—'}</td>
                                    <td>{operation.amountMinor > 0 ? formatMinorAmount(operation.amountMinor, operation.currency) : '—'}</td>
                                    <td>{operation.description || '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : null}
        </section>
    );
}
