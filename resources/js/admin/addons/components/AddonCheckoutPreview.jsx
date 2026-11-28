import React from 'react';
import { ShieldCheck } from 'lucide-react';
import { AddonIcon } from './AddonIcons';
import { formatPence } from '../lib/addonPayload';

export default function AddonCheckoutPreview({ selectedAddon }) {
    if (!selectedAddon) {
        return (
            <section className="adm-addons-side-panel">
                <header><h2>Checkout Experience Preview</h2></header>
                <p className="adm-addons-empty">Select an add-on to preview how it will appear during package checkout.</p>
            </section>
        );
    }

    return (
        <section className="adm-addons-side-panel">
            <header><h2>Checkout Experience Preview</h2></header>
            <div className="adm-addons-checkout-preview">
                <div className={`adm-addons-preview-icon tone-${selectedAddon.tone || 'blue'}`}>
                    <AddonIcon icon={selectedAddon.icon} size={28} />
                </div>
                <div className="adm-addons-checkout-copy">
                    <strong>{selectedAddon.name}</strong>
                    <p>{selectedAddon.description}</p>
                    <div>
                        <span>{formatPence(selectedAddon.amount_pence)} {selectedAddon.unitLabel}</span>
                        <span><ShieldCheck size={13} aria-hidden="true" /> Stripe powered</span>
                    </div>
                    <button type="button" disabled title="Checkout preview only">
                        Add to package preview
                    </button>
                </div>
            </div>
        </section>
    );
}
