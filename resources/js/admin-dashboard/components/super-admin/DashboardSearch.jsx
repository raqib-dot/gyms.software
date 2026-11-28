import React from 'react';
import { Search, X } from 'lucide-react';
import { titleize } from './formatters';

export default function DashboardSearch({ search }) {
    return (
        <>
            <button type="button" className="ad-search-trigger" onClick={search.open} aria-label="Open global search">
                <Search size={17} aria-hidden="true" />
                <span>Search gyms, users, invoices, reports...</span>
                <kbd>Ctrl K</kbd>
            </button>
            {search.isOpen && (
                <div className="ad-search-overlay" role="dialog" aria-modal="true" aria-label="Global search">
                    <div className="ad-search-modal">
                        <div className="ad-search-box">
                            <Search size={18} aria-hidden="true" />
                            <input
                                ref={search.inputRef}
                                value={search.query}
                                onChange={(event) => search.setQuery(event.target.value)}
                                onKeyDown={search.onKeyDown}
                                placeholder="Search gyms, users, invoices, payments, support tickets, reports..."
                                aria-label="Search platform"
                            />
                            <button type="button" className="ad-icon-button" onClick={search.close} aria-label="Close search">
                                <X size={17} aria-hidden="true" />
                            </button>
                        </div>
                        <div className="ad-search-results">
                            {search.isLoading ? (
                                <div className="ad-empty">Searching...</div>
                            ) : search.error ? (
                                <div className="ad-empty">Search is unavailable right now.</div>
                            ) : search.query.trim().length < 2 ? (
                                <div className="ad-empty">Type at least two characters to search the platform.</div>
                            ) : search.results.length === 0 ? (
                                <div className="ad-empty">No matching gyms, users, invoices, or tickets found.</div>
                            ) : (
                                Object.entries(search.groupedResults).map(([type, items]) => (
                                    <div className="ad-search-group" key={type}>
                                        <h3>{titleize(type)}</h3>
                                        {items.map((item) => {
                                            const flatIndex = search.results.indexOf(item);

                                            return (
                                                <a
                                                    href={item.route}
                                                    className={`ad-search-result ${flatIndex === search.selectedIndex ? 'is-selected' : ''}`}
                                                    key={`${item.type}-${item.title}-${item.route}`}
                                                    onMouseEnter={() => search.setSelectedIndex(flatIndex)}
                                                >
                                                    <strong>{item.title}</strong>
                                                    <span>{item.subtitle}</span>
                                                </a>
                                            );
                                        })}
                                    </div>
                                ))
                            )}
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}
