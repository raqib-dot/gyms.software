import React from 'react';
import AddonRow from './AddonRow';

export default function AddonTable({
    addons,
    savedAddonsByKey,
    selectedAddonKey,
    dirtyKeys,
    onSelectAddon,
    onStripeChange,
    onAnnualStripeChange,
    onAmountChange,
    onAnnualAmountChange,
    onCopy,
    onResetRow,
    onDelete,
    deletingKey,
}) {
    return (
        <section className="adm-addons-table-panel">
            <div className="adm-addons-table-scroll">
                <table className="adm-addons-table">
                    <thead>
                        <tr>
                            <th className="adm-addons-name-col">Add-on</th>
                            <th>Category</th>
                            <th>Billing Type</th>
                            <th>Stripe Price IDs (monthly / yearly)</th>
                            <th>Price (monthly / yearly)</th>
                            <th>Used By</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {addons.map((addon) => (
                            <AddonRow
                                key={addon.key}
                                addon={addon}
                                dirty={dirtyKeys.includes(addon.key)}
                                selected={selectedAddonKey === addon.key}
                                savedAddon={savedAddonsByKey.get(addon.key)}
                                onSelect={onSelectAddon}
                                onStripeChange={onStripeChange}
                                onAnnualStripeChange={onAnnualStripeChange}
                                onAmountChange={onAmountChange}
                                onAnnualAmountChange={onAnnualAmountChange}
                                onCopy={onCopy}
                                onReset={onResetRow}
                                onDelete={onDelete}
                                deleting={deletingKey === addon.key}
                            />
                        ))}
                    </tbody>
                </table>
            </div>
            <footer className="adm-addons-table-footer">
                Showing {addons.length} {addons.length === 1 ? 'add-on' : 'add-ons'}
            </footer>
        </section>
    );
}
