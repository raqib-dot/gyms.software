import React, { useState } from 'react';
import { Modal } from './bits';

export default function EditSessionModal({ editOptions, onSubmit, onClose }) {
    const [form, setForm] = useState({
        date: editOptions.date ?? '',
        start_time: editOptions.startTime ?? '',
        duration_minutes: editOptions.durationMinutes ?? 60,
        trainer_id: editOptions.trainerId ?? '',
        location: editOptions.location ?? '',
        max_capacity: editOptions.capacity ?? 20,
        notes: editOptions.notes ?? '',
    });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const set = (key) => (event) => setForm((value) => ({ ...value, [key]: event.target.value }));

    const submit = async (event) => {
        event.preventDefault();
        setBusy(true);
        setError('');

        try {
            await onSubmit({
                ...form,
                trainer_id: form.trainer_id === '' ? null : Number(form.trainer_id),
                duration_minutes: Number(form.duration_minutes),
                max_capacity: Number(form.max_capacity),
            });
            onClose();
        } catch (submitError) {
            setError(submitError.message);
            setBusy(false);
        }
    };

    return (
        <Modal title="Edit session" subtitle="Changes only apply to this session, not the whole series." size="lg" onClose={() => !busy && onClose()}>
            <form onSubmit={submit}>
                <div className="ssd-modal-body">
                    <div className="ssd-form-grid">
                        <div className="ssd-field">
                            <label htmlFor="ssd-edit-date">Date</label>
                            <input id="ssd-edit-date" className="ssd-input" type="date" required value={form.date} onChange={set('date')} />
                        </div>
                        <div className="ssd-field">
                            <label htmlFor="ssd-edit-start">Start time</label>
                            <input id="ssd-edit-start" className="ssd-input" type="time" required value={form.start_time} onChange={set('start_time')} />
                        </div>
                        <div className="ssd-field">
                            <label htmlFor="ssd-edit-duration">Duration (minutes)</label>
                            <input
                                id="ssd-edit-duration"
                                className="ssd-input"
                                type="number"
                                min={15}
                                max={240}
                                required
                                value={form.duration_minutes}
                                onChange={set('duration_minutes')}
                            />
                        </div>
                        <div className="ssd-field">
                            <label htmlFor="ssd-edit-capacity">Capacity</label>
                            <input
                                id="ssd-edit-capacity"
                                className="ssd-input"
                                type="number"
                                min={1}
                                max={100}
                                required
                                value={form.max_capacity}
                                onChange={set('max_capacity')}
                            />
                        </div>
                        <div className="ssd-field">
                            <label htmlFor="ssd-edit-trainer">Trainer</label>
                            <select id="ssd-edit-trainer" className="ssd-select" value={form.trainer_id ?? ''} onChange={set('trainer_id')}>
                                <option value="">Unassigned</option>
                                {editOptions.trainers.map((trainer) => (
                                    <option key={trainer.id} value={trainer.id}>{trainer.name}</option>
                                ))}
                            </select>
                        </div>
                        <div className="ssd-field">
                            <label htmlFor="ssd-edit-location">Location</label>
                            <input
                                id="ssd-edit-location"
                                className="ssd-input"
                                type="text"
                                maxLength={100}
                                list="ssd-edit-location-options"
                                placeholder="e.g. Studio 1"
                                value={form.location}
                                onChange={set('location')}
                            />
                            <datalist id="ssd-edit-location-options">
                                {editOptions.locations.map((location) => <option key={location} value={location} />)}
                            </datalist>
                        </div>
                        <div className="ssd-field" data-span="2">
                            <label htmlFor="ssd-edit-notes">Notes</label>
                            <textarea
                                id="ssd-edit-notes"
                                className="ssd-textarea"
                                rows={3}
                                maxLength={1000}
                                placeholder="Shown to members on this session"
                                value={form.notes}
                                onChange={set('notes')}
                            />
                        </div>
                    </div>
                    {error && <p className="ssd-form-error">{error}</p>}
                </div>
                <div className="ssd-modal-actions">
                    <button type="button" className="ssd-button" disabled={busy} onClick={onClose}>
                        Go back
                    </button>
                    <button type="submit" className="ssd-button" data-variant="primary" disabled={busy}>
                        {busy ? 'Saving…' : 'Save changes'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
