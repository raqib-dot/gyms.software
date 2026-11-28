import React from 'react';
import { StickyNote } from 'lucide-react';
import { SectionCard, TextareaField } from '../../members-create/components/fields';

export default function NotesSection({ form, errors, onChange }) {
    return (
        <SectionCard id="me-section-notes" icon={StickyNote} title="6. Notes">
            <TextareaField
                name="notes"
                rows={3}
                placeholder="Any additional notes about this member..."
                value={form.notes}
                error={errors.notes}
                onChange={onChange}
            />
        </SectionCard>
    );
}
