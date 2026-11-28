import React from 'react';

export default function CategoryTabs({ tabs = [], active = '', onSelect }) {
    if (tabs.length < 2) {
        return null;
    }

    return (
        <div className="tpl-tabs" role="tablist" aria-label="Template categories">
            {tabs.map((tab) => (
                <button
                    key={tab.key || 'all'}
                    type="button"
                    role="tab"
                    aria-selected={tab.key === active}
                    className={tab.key === active ? 'tpl-tab is-active' : 'tpl-tab'}
                    onClick={() => onSelect(tab.key)}
                >
                    {tab.label}
                    <span className="tpl-tab-count">{tab.count}</span>
                </button>
            ))}
        </div>
    );
}
