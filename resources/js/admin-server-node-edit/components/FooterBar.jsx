import React from 'react';
import { LoaderCircle, Save, ShieldCheck } from 'lucide-react';

export default function FooterBar({
    saving,
    dirty,
    cancelHref,
    submitLabel = 'Save Changes',
    savingLabel = 'Saving…',
    hint = 'Your changes are validated and applied securely. This action is logged for audit purposes.',
    icon: Icon = Save,
}) {
    return (
        <div className="sne-footer">
            <div className="sne-footer-copy">
                <span className="sne-footer-icon" aria-hidden="true"><ShieldCheck size={18} /></span>
                <div>
                    <p className="sne-footer-title">Safe &amp; Secure</p>
                    <p className="sne-footer-hint">{hint}</p>
                </div>
            </div>
            <div className="sne-footer-actions">
                {dirty ? <span className="sne-unsaved" role="status">Unsaved changes</span> : null}
                <a className="sne-btn sne-btn-outline" href={cancelHref}>Cancel</a>
                <button type="submit" className="sne-btn sne-btn-primary" disabled={saving}>
                    {saving ? <LoaderCircle size={15} className="sne-spin" aria-hidden="true" /> : <Icon size={15} aria-hidden="true" />}
                    {saving ? savingLabel : submitLabel}
                </button>
            </div>
        </div>
    );
}
