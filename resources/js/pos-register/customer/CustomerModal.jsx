// @ts-check
import React, { useEffect } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { useWedgeScan } from '../hooks/useWedgeScan.js';
import ScannerStatus from './ScannerStatus.jsx';
import { formatMoney } from '../util/money.js';

export default function CustomerModal() {
    const open = useStore((s) => s.customer.open);
    const search = useStore((s) => s.customer.search);
    const results = useStore(useShallow((s) => s.customer.results));
    const searching = useStore((s) => s.customer.searching);
    const searchError = useStore((s) => s.customer.searchError);
    const resultsMode = useStore((s) => s.customer.resultsMode);
    const quick = useStore(useShallow((s) => s.customer.quick));
    const quickBusy = useStore((s) => s.customer.quickBusy);
    const quickError = useStore((s) => s.customer.quickError);
    const quickDuplicates = useStore(useShallow((s) => s.customer.quickDuplicates));
    const quickDuplicatesLoading = useStore((s) => s.customer.quickDuplicatesLoading);
    const attachedCustomer = useStore(useShallow((s) => s.cart.customerSummary));
    const detail = useStore(useShallow((s) => s.customer.detail));
    const detailLoading = useStore((s) => s.customer.detailLoading);

    const setSearch = useStore((s) => s.customer.setSearch);
    const close = useStore((s) => s.customer.closeModal);
    const select = useStore((s) => s.customer.select);
    const clearSelection = useStore((s) => s.customer.clearSelection);
    const setQuickField = useStore((s) => s.customer.setQuickField);
    const submit = useStore((s) => s.customer.submitQuickCreate);
    const loadDetail = useStore((s) => s.customer.loadDetail);
    const clearDetail = useStore((s) => s.customer.clearDetail);
    const scanQr = useStore((s) => s.customer.scanQr);
    const scanQrBusy = useStore((s) => s.customer.scanQrBusy);
    const scanQrError = useStore((s) => s.customer.scanQrError);
    const reorderFromSale = useStore((s) => s.customer.reorderFromSale);
    const reorderBusy = useStore((s) => s.customer.reorderBusy);
    const reorderError = useStore((s) => s.customer.reorderError);
    const lastReorderSaleId = useStore((s) => s.customer.lastReorderSaleId);
    const saveDetails = useStore((s) => s.customer.saveDetails);
    const detailsBusy = useStore((s) => s.customer.detailsBusy);
    const detailsError = useStore((s) => s.customer.detailsError);

    // For "Their usual" tap-to-add: look up the live catalog product by
    // id and hand it to cart.addProduct so the tile behaves exactly like
    // any other product tile. Keeps a regular's favourites one tap away.
    const productsById = useStore(useShallow((s) => s.catalog?.productsById || {}));
    const addProduct = useStore((s) => s.cart?.addProduct);
    const [expandedOrderId, setExpandedOrderId] = React.useState(null);

    // The member card is read by a USB barcode reader and nothing else, so
    // there is no field to type into: the burst is captured off `window`.
    // Nothing holds focus, so a touch till can never raise its keyboard here.
    // Armed only while the modal is open and no member is attached yet.
    useWedgeScan(open && !attachedCustomer, React.useCallback((token) => {
        scanQr(token);
    }, [scanQr]));

    useEffect(() => {
        if (open && attachedCustomer?.id) {
            loadDetail?.(attachedCustomer.id);
        } else if (!open) {
            clearDetail?.();
        }
    }, [open, attachedCustomer?.id, loadDetail, clearDetail]);

    if (!open) return null;

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Attach member">
            <div className="pos-react-modal__backdrop" onClick={close} />
            <div className="pos-react-modal__panel pos-react-modal__panel--wide">
                <header className="pos-react-modal__header">
                    <h2>Member</h2>
                    <button type="button" onClick={close} aria-label="Close" className="pos-react-modal__close">✕</button>
                </header>

                {attachedCustomer && (
                    <section className="pos-react-customer__attached" aria-label="Attached member">
                        <div className="pos-react-customer__attached-head">
                            <div className="pos-react-customer__attached-avatar" aria-hidden="true">
                                {String(attachedCustomer.name ?? '?').slice(0, 1).toUpperCase()}
                            </div>
                            <div className="pos-react-customer__attached-body">
                                <strong>{attachedCustomer.name}</strong>
                                {(attachedCustomer.phone || attachedCustomer.email) && (
                                    <span>
                                        {attachedCustomer.phone}
                                        {attachedCustomer.phone && attachedCustomer.email ? ' · ' : ''}
                                        {attachedCustomer.email}
                                    </span>
                                )}
                                <span className="pos-react-customer__attached-status">Attached to this sale</span>
                            </div>
                            <button
                                type="button"
                                className="pos-react-btn"
                                onClick={() => clearSelection()}
                                title="Take this member off the sale"
                            >
                                Detach
                            </button>
                        </div>
                        {(attachedCustomer.total_spent != null || attachedCustomer.order_count != null) && (
                            <div className="pos-react-customer__stats">
                                {(detail?.order_count != null ? detail.order_count : attachedCustomer.order_count) != null && (
                                    <div className="pos-react-customer__stat">
                                        <span>Sales</span>
                                        <strong>{detail?.order_count ?? attachedCustomer.order_count}</strong>
                                    </div>
                                )}
                                {(detail?.total_spent != null ? detail.total_spent : attachedCustomer.total_spent) != null && (
                                    <div className="pos-react-customer__stat">
                                        <span>Lifetime</span>
                                        <strong>{formatMoney(Number(detail?.total_spent ?? attachedCustomer.total_spent))}</strong>
                                    </div>
                                )}
                                {(detail?.last_order_at ?? attachedCustomer.last_order_at) && (
                                    <div className="pos-react-customer__stat">
                                        <span>Last sale</span>
                                        <strong>{relativeFromIso(detail?.last_order_at ?? attachedCustomer.last_order_at)}</strong>
                                    </div>
                                )}
                            </div>
                        )}
                        {detailLoading && !detail && (
                            <div className="pos-react-customer__detail-loading">Loading this member’s history…</div>
                        )}

                        {/* Correct a member's name, phone or email without
                            leaving the sale. Opens on its own when the record
                            has no name on it yet. */}
                        <CustomerDetailsEditor
                            detail={detail}
                            attachedCustomer={attachedCustomer}
                            onSave={saveDetails}
                            busy={detailsBusy}
                            error={detailsError}
                        />

                        {/* Buy-again bar — the most prominent action when an
                            attached member has a past sale worth repeating.
                            The cashier attaches the member and the first
                            thing they see is what that member bought last
                            time. One tap rebuilds the sale and they're at
                            Pay. */}
                        {(() => {
                            const reorderable = (detail?.recent_orders || []).find((o) => o?.reorderable);
                            if (!reorderable) return null;
                            const items = Array.isArray(reorderable.items) ? reorderable.items : [];
                            const preview = items.slice(0, 3).map((it) => {
                                const q = Math.max(1, Number(it.quantity || 1));
                                return `${q}× ${it.product_name || it.sku || 'item'}`;
                            }).join(', ');
                            const extra = items.length > 3 ? ` +${items.length - 3} more` : '';
                            const isThisOne = reorderBusy && lastReorderSaleId === reorderable.id;
                            return (
                                <div className="pos-react-customer__reorder-cta">
                                    <div className="pos-react-customer__reorder-cta-body">
                                        <span className="pos-react-customer__reorder-cta-label">
                                            🔁 Same items as last time
                                        </span>
                                        <span className="pos-react-customer__reorder-cta-summary">
                                            {preview || 'last completed sale'}{extra}
                                        </span>
                                        <span className="pos-react-customer__reorder-cta-meta">
                                            #{reorderable.id} · {relativeFromIso(reorderable.completed_at)} · {formatMoney(reorderable.total)}
                                        </span>
                                    </div>
                                    <button
                                        type="button"
                                        className="pos-react-btn pos-react-btn--primary pos-react-customer__reorder-cta-btn"
                                        disabled={reorderBusy}
                                        onClick={() => reorderFromSale(reorderable.id)}
                                        title="Clear the current sale and load these items again"
                                    >
                                        {isThisOne ? 'Reordering…' : 'Use this'}
                                    </button>
                                </div>
                            );
                        })()}

                        {/* "Their usual" — top items by total quantity across
                            this member's completed sales. One-tap re-add for
                            regulars who buy the same few things over and
                            over. Server filters to products still on sale. */}
                        {Array.isArray(detail?.popular_items) && detail.popular_items.length > 0 && (
                            <div className="pos-react-customer__usual">
                                <h4 className="pos-react-section-title">
                                    Their usual — tap to add
                                </h4>
                                <ul className="pos-react-customer__usual-list" role="list">
                                    {detail.popular_items.map((p) => {
                                        const liveProduct = productsById[String(p.product_id)];
                                        const canAdd = !!(liveProduct && addProduct);
                                        return (
                                            <li key={p.product_id}>
                                                <button
                                                    type="button"
                                                    className="pos-react-customer__usual-tile"
                                                    disabled={!canAdd}
                                                    onClick={() => {
                                                        if (!canAdd) return;
                                                        addProduct(liveProduct);
                                                        // Tap feedback toast — same pattern as
                                                        // other quick-add paths. Doesn't close
                                                        // the modal so the cashier can keep
                                                        // tapping more "usual" items.
                                                        try {
                                                            window.__POS_REGISTER_STORE__?.getState?.()?.ui?.toast?.(
                                                                'success',
                                                                `Added ${p.product_name}.`,
                                                                1800,
                                                            );
                                                        } catch (_e) { /* noop */ }
                                                    }}
                                                    title={canAdd
                                                        ? `Add ${p.product_name} to the sale (bought ${p.order_count}× before)`
                                                        : 'This product is no longer on sale.'}
                                                >
                                                    <span className="pos-react-customer__usual-tile-name">
                                                        {p.product_name}
                                                    </span>
                                                    <span className="pos-react-customer__usual-tile-meta">
                                                        <span className="pos-react-customer__usual-tile-count">
                                                            bought {p.order_count}×
                                                        </span>
                                                        {p.avg_unit_price > 0 && (
                                                            <span className="pos-react-mono">
                                                                {formatMoney(p.avg_unit_price)}
                                                            </span>
                                                        )}
                                                    </span>
                                                </button>
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        )}

                        {detail?.recent_orders && detail.recent_orders.length > 0 && (
                            <div className="pos-react-customer__past-orders">
                                <h4 className="pos-react-section-title">
                                    Past sales <span className="pos-react-customer__past-orders-count">({detail.recent_orders.length})</span>
                                </h4>
                                {reorderError && (
                                    <div className="pos-react-modal__error" role="alert">{reorderError}</div>
                                )}
                                <ul className="pos-react-customer__past-orders-list">
                                    {detail.recent_orders.map((o) => {
                                        const isExpanded = expandedOrderId === o.id;
                                        const isReorderTarget = reorderBusy && lastReorderSaleId === o.id;
                                        const itemCount = Number(o.item_count || 0);
                                        const itemsPreview = itemCount > 0
                                            ? `${itemCount} item${itemCount === 1 ? '' : 's'}`
                                            : null;
                                        return (
                                            <li key={o.id} className={`pos-react-customer__past-order${isExpanded ? ' is-expanded' : ''}`}>
                                                <button
                                                    type="button"
                                                    className="pos-react-customer__past-order-head"
                                                    onClick={() => setExpandedOrderId(isExpanded ? null : o.id)}
                                                    aria-expanded={isExpanded}
                                                >
                                                    <div className="pos-react-customer__past-order-summary">
                                                        <span className="pos-react-customer__past-order-id">#{o.id}</span>
                                                        <span className={`pos-react-customer__touchpoint-status pos-react-customer__touchpoint-status--${o.status}`}>
                                                            {o.status}
                                                        </span>
                                                        <span className="pos-react-customer__past-order-time">
                                                            {relativeFromIso(o.completed_at)}
                                                        </span>
                                                    </div>
                                                    <div className="pos-react-customer__past-order-meta">
                                                        {itemsPreview && (
                                                            <span className="pos-react-customer__past-order-items-count">{itemsPreview}</span>
                                                        )}
                                                        <strong className="pos-react-customer__past-order-total">{formatMoney(o.total)}</strong>
                                                        <span className="pos-react-customer__past-order-chevron" aria-hidden="true">
                                                            {isExpanded ? '▾' : '▸'}
                                                        </span>
                                                    </div>
                                                </button>

                                                {isExpanded && (
                                                    <div className="pos-react-customer__past-order-body">
                                                        {Array.isArray(o.items) && o.items.length > 0 ? (
                                                            <ul className="pos-react-customer__past-order-items">
                                                                {o.items.map((it, idx) => (
                                                                    <li key={idx}>
                                                                        <span className="pos-react-customer__past-order-qty">{it.quantity}×</span>
                                                                        <span className="pos-react-customer__past-order-name">{it.product_name || it.sku || 'Item'}</span>
                                                                        <span className="pos-react-customer__past-order-price">{formatMoney(it.line_total ?? (it.unit_price * it.quantity))}</span>
                                                                    </li>
                                                                ))}
                                                            </ul>
                                                        ) : (
                                                            <div className="pos-react-customer__past-order-empty">
                                                                Items aren't available for this sale.
                                                            </div>
                                                        )}

                                                        <div className="pos-react-customer__past-order-actions">
                                                            <button
                                                                type="button"
                                                                className="pos-react-btn pos-react-btn--primary pos-react-customer__reorder-btn"
                                                                disabled={!o.reorderable || reorderBusy}
                                                                onClick={(e) => {
                                                                    e.stopPropagation();
                                                                    reorderFromSale(o.id);
                                                                }}
                                                                title={o.reorderable
                                                                    ? 'Clear the current sale and load these items again'
                                                                    : 'Nothing on this sale can be added again'}
                                                            >
                                                                {isReorderTarget ? 'Adding…' : '🔁 Add these again'}
                                                            </button>
                                                        </div>
                                                    </div>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        )}
                    </section>
                )}

                <section aria-label="Scan member card" className="pos-react-customer__scan">
                    <div className="pos-react-field__label">Scan member card</div>
                    <ScannerStatus />
                    {scanQrError && <div className="pos-react-modal__error" role="alert">{scanQrError}</div>}
                    {scanQrBusy && <div className="pos-react-customer__meta">Looking them up…</div>}
                </section>

                <CustomerSearchSection
                    search={search}
                    setSearch={setSearch}
                    results={results}
                    searching={searching}
                    searchError={searchError}
                    resultsMode={resultsMode}
                    select={select}
                />

                <hr className="pos-react-divider" />

                <section aria-label="Quick add" className="pos-react-customer__quick">
                    <header className="pos-react-customer__quick-head">
                        <h3 className="pos-react-section-title">Quick add a member</h3>
                        <p>Creates the member and attaches them to this sale.</p>
                    </header>
                    {quickError && <div className="pos-react-modal__error" role="alert">{quickError}</div>}

                    {/* Live duplicate sniffer — fires as the cashier types
                        phone / email / name. Tapping a match attaches the
                        member we already have instead of creating a second
                        record. Backend match-by-phone still catches
                        duplicates if the cashier ignores this and clicks
                        Save, but the banner makes the intent explicit. */}
                    {!quickDuplicatesLoading && quickDuplicates && quickDuplicates.length > 0 && (
                        <div className="pos-react-customer__dup-banner" role="alert">
                            <div className="pos-react-customer__dup-head">
                                <span aria-hidden="true">⚠</span>
                                <strong>
                                    {quickDuplicates.length === 1
                                        ? 'This member already exists — use this record?'
                                        : `${quickDuplicates.length} possible matches — use one of these?`}
                                </strong>
                            </div>
                            <ul className="pos-react-customer__dup-list" role="list">
                                {quickDuplicates.map((c) => (
                                    <li key={c.id}>
                                        <button
                                            type="button"
                                            className="pos-react-customer__dup-row"
                                            onClick={() => select(c)}
                                            title="Attach this member to the sale"
                                        >
                                            <span className="pos-react-customer__dup-row-body">
                                                <strong>{c.name}</strong>
                                                <span>
                                                    {c.phone && (
                                                        <span className="pos-react-mono">{c.phone}</span>
                                                    )}
                                                    {c.phone && c.email && ' · '}
                                                    {c.email}
                                                </span>
                                            </span>
                                            <span className="pos-react-customer__dup-row-cta">Use →</span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                            <p className="pos-react-customer__dup-foot">
                                Not the same person? Keep typing and tap “Add member” to create a new record.
                            </p>
                        </div>
                    )}
                    <div className="pos-react-form-grid">
                        <label className="pos-react-field">
                            <span>Name *</span>
                            <input value={quick.name} onChange={(e) => setQuickField('name', e.target.value)} />
                        </label>
                        <label className="pos-react-field">
                            <span>Phone</span>
                            <input value={quick.phone} onChange={(e) => setQuickField('phone', e.target.value)} />
                        </label>
                        <label className="pos-react-field">
                            <span>Email</span>
                            <input type="email" value={quick.email} onChange={(e) => setQuickField('email', e.target.value)} />
                        </label>
                    </div>
                    <div className="pos-react-modal__actions">
                        <button type="button" className="pos-react-btn" onClick={close}>Cancel</button>
                        <button
                            type="button"
                            className="pos-react-btn pos-react-btn--primary"
                            onClick={submit}
                            disabled={quickBusy}
                        >
                            {quickBusy ? 'Saving…' : 'Add member'}
                        </button>
                    </div>
                </section>
            </div>
        </div>
    );
}

function relativeFromIso(iso) {
    if (!iso) return '';
    const t = new Date(iso).getTime();
    if (!Number.isFinite(t)) return '';
    const diffMs = Date.now() - t;
    const days = Math.round(diffMs / (1000 * 60 * 60 * 24));
    if (days === 0) return 'today';
    if (days === 1) return 'yesterday';
    if (days < 14) return `${days}d ago`;
    if (days < 60) return `${Math.round(days / 7)}w ago`;
    return `${Math.round(days / 30)}mo ago`;
}

/**
 * Touch-friendly member search section.
 *
 * Designed for cashiers who are tapping rather than typing fluently:
 *  - Large search input with inputMode adapting to the chosen filter
 *    (numeric keypad for phone, default for name).
 *  - Filter chips ("Name", "Phone") that bias the input mode and
 *    placeholder; they don't restrict server-side matching so a cashier
 *    on "Phone" who types a name still gets matches.
 *  - When the search box is empty we render members who bought recently
 *    so a regular is one tap away — no typing required.
 *  - Each result card surfaces phone and email so the cashier can pick
 *    the right "John Smith" at a glance.
 */
function CustomerSearchSection({ search, setSearch, results, searching, searchError, resultsMode, select }) {
    const [filter, setFilter] = React.useState('name');
    const setQuickFieldFn = useStore((s) => s.customer.setQuickField);
    const inputMode = filter === 'phone' ? 'tel' : 'text';
    const placeholder = filter === 'phone'
        ? 'Type a phone number…'
        : 'Type a name, phone, or email…';
    const hasTerm = String(search || '').trim().length >= 2;
    const isRecentList = !hasTerm && resultsMode === 'recent';
    const showRecentLabel = isRecentList && results.length > 0;
    const showNoMatches = !searching && hasTerm && results.length === 0;
    const inputRef = React.useRef(null);

    // Best-guess at which quick-add field the cashier had in mind. The
    // chip filter is the strongest hint; otherwise infer from the value
    // (an "@" means email, all digits/spaces means phone, else name).
    const inferredField = (() => {
        if (filter === 'phone') return 'phone';
        const raw = String(search || '').trim();
        if (raw.includes('@')) return 'email';
        if (/^[\d\s+()-]+$/.test(raw) && raw.replace(/\D+/g, '').length >= 4) return 'phone';
        return 'name';
    })();
    const inferredLabel = inferredField === 'phone'
        ? 'phone number'
        : inferredField === 'email'
            ? 'email'
            : 'name';

    const seedQuickAdd = () => {
        const term = String(search || '').trim();
        if (!term) return;
        setQuickFieldFn(inferredField, term);
        // Scroll the quick-add form into view so the cashier doesn't have
        // to hunt for it — the modal is tall on small screens and the
        // form sits below the search results.
        try {
            const target = document.querySelector('.pos-react-customer__quick');
            if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            // Focus the Name field after a beat so the cashier can finish
            // entering details if they searched by phone.
            window.setTimeout(() => {
                try {
                    const nameInput = document.querySelector('.pos-react-customer__quick input');
                    if (nameInput && inferredField !== 'name') nameInput.focus();
                } catch (_e) { /* noop */ }
            }, 250);
        } catch (_e) { /* noop */ }
    };

    return (
        <section aria-label="Find member" className="pos-react-customer__search">
            <div className="pos-react-customer__filter-chips" role="tablist" aria-label="Search by">
                {[
                    { id: 'name', label: '👤 Name' },
                    { id: 'phone', label: '📞 Phone' },
                ].map((opt) => (
                    <button
                        key={opt.id}
                        type="button"
                        role="tab"
                        aria-selected={filter === opt.id}
                        className={`pos-react-customer__filter-chip${filter === opt.id ? ' is-active' : ''}`}
                        onClick={() => {
                            setFilter(opt.id);
                            // Refocus + soft-clear so the cashier can immediately
                            // start typing the new kind of value.
                            try { inputRef.current?.focus(); } catch (_e) { /* noop */ }
                        }}
                    >
                        {opt.label}
                    </button>
                ))}
            </div>

            <label className="pos-react-field pos-react-customer__search-field">
                <span className="pos-react-customer__search-label">Find member</span>
                <div className="pos-react-customer__search-input-wrap">
                    <span className="pos-react-customer__search-icon" aria-hidden="true">🔍</span>
                    <input
                        ref={inputRef}
                        type="search"
                        inputMode={inputMode}
                        autoComplete="off"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={placeholder}
                        className="pos-react-customer__search-input"
                    />
                    {search && (
                        <button
                            type="button"
                            className="pos-react-customer__search-clear"
                            onClick={() => setSearch('')}
                            aria-label="Clear search"
                        >
                            ✕
                        </button>
                    )}
                </div>
            </label>

            {searchError && <div className="pos-react-modal__error" role="alert">{searchError}</div>}

            {showRecentLabel && (
                <div className="pos-react-customer__results-eyebrow">Recent members — tap to attach</div>
            )}

            <div className="pos-react-customer__results pos-react-customer__results--touch" role="list">
                {searching && <div className="pos-react-customer__meta">Searching…</div>}
                {showNoMatches && (
                    <div className="pos-react-customer__no-matches">
                        <strong>No member matches “{search}”.</strong>
                        <span>Try a different field, or create a new record with this {inferredLabel}.</span>
                        <button
                            type="button"
                            className="pos-react-btn pos-react-btn--primary pos-react-customer__no-matches-cta"
                            onClick={seedQuickAdd}
                        >
                            + Create new with this {inferredLabel}
                        </button>
                    </div>
                )}
                {results.map((c) => (
                    <CustomerResultCard key={c.id} customer={c} onSelect={() => select(c)} />
                ))}
            </div>
        </section>
    );
}

/**
 * Big tap-target member card. Hierarchy is:
 *   1. Name (large)
 *   2. Phone (mono digits for fast scan) and email
 *   3. Lifetime stats (small, secondary)
 * Designed so a cashier can confirm the right member without leaning in.
 */
function CustomerResultCard({ customer, onSelect }) {
    const c = customer || {};
    const stats = [];
    if (c.order_count > 0) stats.push(`${c.order_count} sale${c.order_count === 1 ? '' : 's'}`);
    if (c.last_order_at) stats.push(`last ${relativeFromIso(c.last_order_at)}`);
    if (c.total_spent > 0) stats.push(`${formatMoney(Number(c.total_spent))} lifetime`);
    return (
        <button
            type="button"
            className="pos-react-customer__result pos-react-customer__result--touch"
            onClick={onSelect}
        >
            <div className="pos-react-customer__result-head">
                <strong className="pos-react-customer__result-name">{c.name || 'Member'}</strong>
            </div>
            <div className="pos-react-customer__result-contact">
                {c.phone && (
                    <span className="pos-react-customer__result-phone">
                        <span aria-hidden="true">📞</span> <span className="pos-react-mono">{c.phone}</span>
                    </span>
                )}
                {c.email && (
                    <span className="pos-react-customer__result-email">
                        <span aria-hidden="true">✉</span> {c.email}
                    </span>
                )}
            </div>
            {stats.length > 0 && (
                <div className="pos-react-customer__result-stats">{stats.join(' · ')}</div>
            )}
        </button>
    );
}

/**
 * Inline editor for the attached member's name, phone and email. Saves
 * straight onto the record (POST …/save-details) so the cashier can fix a
 * wrong number without leaving the sale. Collapsed behind a toggle for a
 * record that already has a name, open from the start for one that doesn't.
 */
function CustomerDetailsEditor({ detail, attachedCustomer, onSave, busy, error }) {
    const customerId = attachedCustomer?.id || detail?.id || null;
    const displayName = String(detail?.display_name || detail?.name || attachedCustomer?.name || '');
    const needsName = displayName.trim() === '';
    const [open, setOpen] = React.useState(needsName);
    const [form, setForm] = React.useState(null);
    // Once the cashier types, stop re-seeding from late-arriving detail so we
    // never clobber half-typed input. Reset whenever the attached member
    // changes.
    const dirtyRef = React.useRef(false);
    const contactSig = `${detail?.primary_phone || detail?.phone || ''}|${detail?.primary_email || detail?.email || ''}`;

    React.useEffect(() => {
        dirtyRef.current = false;
    }, [customerId]);

    // (Re)seed the form on attach and whenever the saved contact details
    // first arrive (loadDetail can resolve after the modal opens on an
    // already-attached member) — but only while the form is still pristine.
    React.useEffect(() => {
        if (dirtyRef.current) return;
        setForm({
            name: displayName,
            phone: String(detail?.primary_phone || detail?.phone || attachedCustomer?.phone || ''),
            email: String(detail?.primary_email || detail?.email || ''),
        });
        setOpen(displayName.trim() === '');
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [customerId, contactSig, displayName]);

    if (!customerId || !form) return null;

    const set = (k, v) => { dirtyRef.current = true; setForm((f) => ({ ...f, [k]: v })); };
    const canSave = ['name', 'phone', 'email'].some((k) => String(form[k] || '').trim() !== '');

    return (
        <div className="pos-react-customer__details-editor">
            <button
                type="button"
                className="pos-react-customer__details-toggle"
                onClick={() => setOpen((o) => !o)}
                aria-expanded={open}
            >
                <span>
                    {needsName ? '✏️ Add this member’s name' : 'Edit member details'}
                </span>
                <span aria-hidden="true">{open ? '▾' : '▸'}</span>
            </button>

            {open && (
                <div className="pos-react-customer__details-body">
                    {error && <div className="pos-react-modal__error" role="alert">{error}</div>}
                    <div className="pos-react-form-grid">
                        <label className="pos-react-field">
                            <span>Name</span>
                            <input value={form.name} onChange={(e) => set('name', e.target.value)} placeholder="Member name" />
                        </label>
                        <label className="pos-react-field">
                            <span>Phone</span>
                            <input value={form.phone} onChange={(e) => set('phone', e.target.value)} inputMode="tel" autoComplete="tel" />
                        </label>
                        <label className="pos-react-field">
                            <span>Email</span>
                            <input type="email" value={form.email} onChange={(e) => set('email', e.target.value)} autoComplete="email" />
                        </label>
                    </div>
                    <div className="pos-react-modal__actions">
                        <button
                            type="button"
                            className="pos-react-btn pos-react-btn--primary"
                            disabled={busy || !canSave}
                            onClick={() => onSave(form)}
                            title="Save these details onto the member record"
                        >
                            {busy ? 'Saving…' : 'Save details'}
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
