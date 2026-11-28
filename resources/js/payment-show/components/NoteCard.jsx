import React, { useState } from 'react';
import { Pencil } from 'lucide-react';
import { SectionCard } from './bits';

export default function NoteCard({ note, canEdit, busy, onSave }) {
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState('');

    const startEditing = () => {
        setDraft(note.text ?? '');
        setEditing(true);
    };

    const save = async () => {
        const ok = await onSave(draft);
        if (ok) {
            setEditing(false);
        }
    };

    return (
        <SectionCard number={7} title="Notes / Internal Memo">
            {editing ? (
                <div className="ps-note-form">
                    <label className="ps-sr-only" htmlFor="payment-note">Internal note</label>
                    <textarea
                        id="payment-note"
                        value={draft}
                        maxLength={1000}
                        onChange={(event) => setDraft(event.target.value)}
                        placeholder="Anything the rest of the team should know about this payment."
                    />
                    <div className="ps-note-form-actions">
                        <button type="button" className="ps-button ps-button-primary" disabled={busy} onClick={save}>
                            {busy ? 'Saving…' : 'Save note'}
                        </button>
                        <button type="button" className="ps-button" disabled={busy} onClick={() => setEditing(false)}>
                            Cancel
                        </button>
                    </div>
                </div>
            ) : note.text ? (
                <>
                    <div className="ps-note">
                        {note.text}
                        {canEdit && (
                            <button
                                type="button"
                                className="ps-icon-button ps-note-edit"
                                onClick={startEditing}
                                title="Edit note"
                            >
                                <Pencil size={13} aria-hidden="true" />
                                <span className="ps-sr-only">Edit note</span>
                            </button>
                        )}
                    </div>
                    {(note.updated_by || note.updated_at) && (
                        <p className="ps-note-foot">
                            {note.updated_by && <span>Added by {note.updated_by}</span>}
                            {note.updated_by && note.updated_at && <span>·</span>}
                            {note.updated_at && <span>{note.updated_at}</span>}
                        </p>
                    )}
                </>
            ) : (
                <>
                    <p className="ps-note-empty">No internal note on this payment yet.</p>
                    {canEdit && (
                        <div className="ps-note-form-actions">
                            <button type="button" className="ps-button" onClick={startEditing}>
                                <Pencil size={13} aria-hidden="true" />
                                Add a note
                            </button>
                        </div>
                    )}
                </>
            )}
        </SectionCard>
    );
}
