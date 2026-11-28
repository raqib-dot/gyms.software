import React, { useState } from 'react';
import { LoaderCircle, Plus, X } from 'lucide-react';

const initialForm = {
    gym_id: '',
    owner_name: '',
    owner_email: '',
    subject: '',
    message: '',
    priority: 'medium',
    product_area: 'billing',
    assignee_id: '',
};

export default function CreateTicketModal({ open, options, onClose, onCreate }) {
    const [form, setForm] = useState(initialForm);
    const [error, setError] = useState(null);
    const [saving, setSaving] = useState(false);

    if (!open) {
        return null;
    }

    const update = (key, value) => setForm((current) => ({ ...current, [key]: value }));

    return (
        <div className="asc-modal-backdrop" role="presentation">
            <form
                className="asc-modal"
                role="dialog"
                aria-modal="true"
                aria-label="Create support ticket"
                onSubmit={async (event) => {
                    event.preventDefault();
                    setSaving(true);
                    setError(null);

                    try {
                        await onCreate({
                            ...form,
                            assignee_id: form.assignee_id === '' ? null : form.assignee_id,
                        });
                        setForm(initialForm);
                        onClose();
                    } catch (requestError) {
                        setError(requestError);
                    } finally {
                        setSaving(false);
                    }
                }}
            >
                <div className="asc-modal-head">
                    <div>
                        <span>Quick Add</span>
                        <h2>Create Support Ticket</h2>
                    </div>
                    <button type="button" className="asc-icon-only" onClick={onClose} aria-label="Close create ticket modal">
                        <X size={18} aria-hidden="true" />
                    </button>
                </div>

                {error && <div className="asc-modal-error" role="alert">Ticket could not be created. {error.message || 'Check the fields and try again.'}</div>}

                <div className="asc-form-grid">
                    <label>
                        <span>Gym</span>
                        <select value={form.gym_id} onChange={(event) => update('gym_id', event.target.value)} required>
                            <option value="">Select a gym</option>
                            {(options.gyms ?? []).map((gym) => (
                                <option value={gym.value} key={gym.value}>{gym.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Assignee</span>
                        <select value={form.assignee_id} onChange={(event) => update('assignee_id', event.target.value)}>
                            <option value="">Unassigned</option>
                            {(options.assignees ?? []).filter((item) => item.value !== 'unassigned').map((assignee) => (
                                <option value={assignee.value} key={assignee.value}>{assignee.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Owner name</span>
                        <input value={form.owner_name} onChange={(event) => update('owner_name', event.target.value)} placeholder="Owner name" />
                    </label>
                    <label>
                        <span>Owner email</span>
                        <input type="email" value={form.owner_email} onChange={(event) => update('owner_email', event.target.value)} placeholder="owner@gym.com" />
                    </label>
                    <label className="is-wide">
                        <span>Subject</span>
                        <input value={form.subject} onChange={(event) => update('subject', event.target.value)} placeholder="Short issue summary" maxLength={180} required />
                    </label>
                    <label>
                        <span>Priority</span>
                        <select value={form.priority} onChange={(event) => update('priority', event.target.value)}>
                            {(options.priorities ?? []).map((priority) => (
                                <option value={priority.value} key={priority.value}>{priority.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Product area</span>
                        <select value={form.product_area} onChange={(event) => update('product_area', event.target.value)}>
                            {(options.productAreas ?? options.product_areas ?? []).map((area) => (
                                <option value={area.value} key={area.value}>{area.label}</option>
                            ))}
                        </select>
                    </label>
                    <label className="is-wide">
                        <span>Message</span>
                        <textarea value={form.message} onChange={(event) => update('message', event.target.value)} placeholder="Add the first note for this ticket..." rows={5} />
                    </label>
                </div>

                <div className="asc-modal-actions">
                    <button type="button" onClick={onClose}>Cancel</button>
                    <button type="submit" className="is-primary" disabled={saving}>
                        {saving ? <LoaderCircle size={15} aria-hidden="true" /> : <Plus size={15} aria-hidden="true" />}
                        Create ticket
                    </button>
                </div>
            </form>
        </div>
    );
}
