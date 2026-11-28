import React from 'react';
import { StickyNote } from 'lucide-react';
import { SectionCard, TextareaField } from './fields';

export default function NotesSection({ form, errors, onChange }) {
    return (
        <SectionCard
            id="mc-section-notes"
            icon={StickyNote}
            title="Notes"
            sub="Any additional notes about this member."
        >
            <TextareaField
                name="notes"
                rows={3}
                placeholder="Add any notes, preferences, or important information..."
                value={form.notes}
                error={errors.notes}
                onChange={onChange}
            />
        </SectionCard>
    );
}
