import React from 'react';
import { RotateCcw, Save, ShieldCheck } from 'lucide-react';

export default function AddonStickySaveBar({ dirtyCount, saving, lastSavedLabel, onSave, onReset }) {
    const hasChanges = dirtyCount > 0;

    return (
        <section className="adm-addons-savebar">
            <div className="adm-addons-savebar-status">
                <span><ShieldCheck size={18} aria-hidden="true" /></span>
                <div>
                    <strong>{hasChanges ? 'Unsaved changes' : 'All changes ready to save'}</strong>
                    <small>{hasChanges ? `${dirtyCount} row${dirtyCount === 1 ? '' : 's'} changed` : lastSavedLabel}</small>
                </div>
            </div>
            <div className="adm-addons-savebar-summary">
                <span>{dirtyCount} dirty</span>
                <span>Existing settings endpoint</span>
                <span>Manual save</span>
            </div>
            <div className="adm-addons-savebar-actions">
                <button type="button" className="adm-addons-savebar-secondary" disabled={!hasChanges || saving} onClick={onReset}>
                    <RotateCcw size={15} aria-hidden="true" />
                    <span>Reset</span>
                </button>
                <button type="button" className="adm-addons-save-button" disabled={!hasChanges || saving} onClick={onSave}>
                    <Save size={16} aria-hidden="true" />
                    <span>{saving ? 'Saving...' : 'Save Changes'}</span>
                </button>
            </div>
        </section>
    );
}
