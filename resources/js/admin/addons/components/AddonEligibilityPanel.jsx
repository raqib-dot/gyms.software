import React from 'react';

export default function AddonEligibilityPanel({ rules, features, selectedAddon }) {
    const accessAddonKeys = ['qr_access', 'fingerprint_access', 'rfid_access'];
    const selectedRules = rules.filter((rule) => (
        rule.key === selectedAddon?.key
        || (rule.key === 'access_methods' && accessAddonKeys.includes(selectedAddon?.key))
    ));
    const visibleRules = selectedRules.length > 0 ? selectedRules : rules;

    return (
        <section className="adm-addons-side-panel">
            <header>
                <h2>Eligibility Rules</h2>
                <button
                    type="button"
                    disabled={!features?.canEditEligibilityRules}
                    title={features?.canEditEligibilityRules ? 'Edit rules' : 'Eligibility rule editing requires the dynamic add-ons table.'}
                >
                    Edit Rules
                </button>
            </header>
            <div className="adm-addons-rules">
                {visibleRules.map((rule) => (
                    <div key={rule.key}>
                        <p>{rule.label}</p>
                        <strong>Read-only</strong>
                    </div>
                ))}
            </div>
        </section>
    );
}
