import React from 'react';

export default function AddonPopularBundlesPanel({ bundles }) {
    return (
        <section className="adm-addons-side-panel">
            <header><h2>Popular Bundles</h2></header>
            {bundles.length === 0 ? (
                <div className="adm-addons-empty">
                    Bundle analytics will appear once package/add-on usage is tracked.
                </div>
            ) : (
                <div className="adm-addons-side-list">
                    {bundles.map((bundle) => (
                        <div className="adm-addons-bundle-row" key={bundle.name}>
                            <strong>{bundle.name}</strong>
                            <span>{bundle.gyms} gyms</span>
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}
