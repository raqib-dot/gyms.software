import React, { useEffect, useState } from 'react';
import { X } from 'lucide-react';

const emptyForm = {
    name: '',
    email: '',
    role: 'gym_owner',
    gym_id: '',
    status: 'active',
    password: '',
    send_invite: true,
};

const roleOptions = [
    { value: 'software_admin', label: 'Software Admin' },
    { value: 'gym_owner', label: 'Gym Owner' },
    { value: 'gym_admin', label: 'Manager' },
    { value: 'gym_front_desk', label: 'Front Desk' },
    { value: 'gym_trainer', label: 'Coach' },
    { value: 'member', label: 'Member' },
];

const statusOptions = [
    { value: 'active', label: 'Active' },
    { value: 'inactive', label: 'Inactive' },
    { value: 'suspended', label: 'Suspended' },
];

export default function UserFormModal({
    mode,
    user,
    gyms,
    loading = false,
    error = null,
    saving = false,
    onClose,
    onCreate,
    onUpdate,
}) {
    const [form, setForm] = useState(emptyForm);
    const [saveError, setSaveError] = useState('');

    useEffect(() => {
        if (!mode) {
            return;
        }

        setSaveError('');

        if (mode === 'edit' && user) {
            setForm({
                name: user.name || '',
                email: user.email || '',
                role: user.role || 'member',
                gym_id: user.gym_id ? String(user.gym_id) : '',
                status: user.status === 'soft_deleted' ? 'inactive' : (user.status || 'active'),
                password: '',
                send_invite: false,
            });
            return;
        }

        setForm(emptyForm);
    }, [mode, user]);

    const isOpen = Boolean(mode) && ['create', 'edit'].includes(mode);

    // Escape closes the dialog, as other dialogs in the app do; the X and
    // Cancel buttons were the only way out before.
    useEffect(() => {
        if (!isOpen) {
            return undefined;
        }

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKeyDown);

        return () => document.removeEventListener('keydown', onKeyDown);
    }, [isOpen, onClose]);

    if (!mode || !['create', 'edit'].includes(mode)) {
        return null;
    }

    const update = (field, value) => setForm((current) => ({ ...current, [field]: value }));
    const submit = async (event) => {
        event.preventDefault();
        setSaveError('');

        // A successful save closes the dialog from the parent. A failed one
        // leaves it open with what was typed and says why.
        try {
            if (mode === 'edit') {
                if (!user?.id) {
                    return;
                }
                await onUpdate(user.id, form);
            } else {
                await onCreate(form);
            }
        } catch (requestError) {
            setSaveError(requestError?.message || 'The user was not saved. Try again.');
        }
    };

    return (
        <div className="aus-modal-backdrop">
            <section className="aus-user-modal" role="dialog" aria-modal="true" aria-labelledby="aus-user-modal-title">
                <header>
                    <div>
                        <h2 id="aus-user-modal-title">{mode === 'edit' ? 'Edit User' : 'Add New User'}</h2>
                        <p>{mode === 'edit' ? 'Update account details and access state.' : 'Create a control-plane or gym account.'}</p>
                    </div>
                    <button type="button" className="aus-icon-button" aria-label="Close user form" onClick={onClose}>
                        <X size={17} aria-hidden="true" />
                    </button>
                </header>

                {loading ? <div className="aus-modal-loading">Loading user...</div> : null}
                {error ? <div className="aus-form-error">{error.message || 'Unable to load user.'}</div> : null}
                {saveError ? <div className="aus-form-error" role="alert">{saveError}</div> : null}

                <form className="aus-user-form" onSubmit={submit}>
                    <label>
                        <span>Name</span>
                        <input value={form.name} required onChange={(event) => update('name', event.target.value)} />
                    </label>
                    <label>
                        <span>Email</span>
                        <input type="email" value={form.email} required onChange={(event) => update('email', event.target.value)} />
                    </label>
                    <label>
                        <span>Role</span>
                        <select value={form.role} required onChange={(event) => update('role', event.target.value)}>
                            {roleOptions.map((option) => <option value={option.value} key={option.value}>{option.label}</option>)}
                        </select>
                    </label>
                    <label>
                        <span>Gym</span>
                        <select value={form.gym_id} onChange={(event) => update('gym_id', event.target.value)}>
                            <option value="">No gym</option>
                            {(gyms || []).map((gym) => <option value={gym.value || gym.id} key={gym.value || gym.id}>{gym.label || gym.name}</option>)}
                        </select>
                    </label>
                    <label>
                        <span>Status</span>
                        <select value={form.status} onChange={(event) => update('status', event.target.value)}>
                            {statusOptions.map((option) => <option value={option.value} key={option.value}>{option.label}</option>)}
                        </select>
                    </label>
                    <label>
                        <span>{mode === 'edit' ? 'New password' : 'Temporary password'}</span>
                        <input
                            type="password"
                            value={form.password}
                            required={mode === 'create' && !form.send_invite}
                            placeholder={mode === 'edit' ? 'Leave unchanged' : (form.send_invite ? 'Optional' : 'At least 8 characters')}
                            onChange={(event) => update('password', event.target.value)}
                        />
                    </label>
                    {mode === 'create' ? (
                        <label className="aus-checkbox-label">
                            <input type="checkbox" checked={form.send_invite} onChange={(event) => update('send_invite', event.target.checked)} />
                            <span>Email them a link to set their password</span>
                        </label>
                    ) : null}
                    <footer>
                        <button type="button" className="aus-button" onClick={onClose}>Cancel</button>
                        <button type="submit" className="aus-button aus-button-primary" disabled={saving}>
                            {saving ? 'Saving...' : (mode === 'edit' ? 'Save Changes' : 'Create User')}
                        </button>
                    </footer>
                </form>
            </section>
        </div>
    );
}
