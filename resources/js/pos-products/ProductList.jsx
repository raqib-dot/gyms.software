import React, { useEffect, useRef, useState } from 'react';
import { Barcode, Image as ImageIcon, Plus, Search, Settings2, Tag } from 'lucide-react';
import { Banner, Button, Card, Empty, Pill, Select } from '../pos-settings/components/bits';
import { getJson } from '../pos-settings/api';
import CategoriesDrawer from './CategoriesDrawer';

const money = (gym, value) => `${gym.currencySymbol}${Number(value || 0).toFixed(2)}`;

function StockCell({ product }) {
    if (!product.tracksStock) {
        return <span className="pp-stock pp-stock--untracked">Not counted</span>;
    }

    if (product.isOutOfStock) {
        return <span className="pp-stock pp-stock--out">None left</span>;
    }

    if (product.isLowStock) {
        return <span className="pp-stock pp-stock--low">{product.stockQuantity} left</span>;
    }

    return <span className="pp-stock">{product.stockQuantity}</span>;
}

export default function ProductList({ payload, onPayload, onToast }) {
    const [search, setSearch] = useState(payload.filters.search);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [categoriesOpen, setCategoriesOpen] = useState(false);
    const firstRun = useRef(true);

    const load = async (next) => {
        const filters = { ...payload.filters, ...next };
        const params = new URLSearchParams();
        if (filters.search) params.set('search', filters.search);
        if (filters.categoryId) params.set('category_id', String(filters.categoryId));
        if (filters.status && filters.status !== 'all') params.set('status', filters.status);
        if (filters.page && filters.page > 1) params.set('page', String(filters.page));

        setLoading(true);
        setError(null);

        try {
            const response = await getJson(`${payload.urls.data}?${params.toString()}`);
            onPayload(response.payload);
        } catch (failure) {
            setError(failure.message);
        } finally {
            setLoading(false);
        }
    };

    // Typing in the search box waits a moment so every keystroke is not a
    // request of its own.
    useEffect(() => {
        if (firstRun.current) {
            firstRun.current = false;
            return undefined;
        }

        const timer = setTimeout(() => load({ search, page: 1 }), 350);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const { pagination, summary } = payload;
    const canManage = payload.permissions.canManage;

    return (
        <>
            <header className="ps-head">
                <div>
                    <h1 className="ps-title">Products</h1>
                    <p className="ps-sub">What the till sells, what it costs, and how much is left.</p>
                </div>
                <div className="pp-head-actions">
                    <Button icon={Tag} onClick={() => setCategoriesOpen(true)}>Categories</Button>
                    <a className="ps-btn ps-btn--plain" href={payload.urls.settings}>
                        <Settings2 size={15} aria-hidden="true" />
                        <span>Till settings</span>
                    </a>
                    {canManage && (
                        <a className="ps-btn ps-btn--primary" href={payload.urls.create}>
                            <Plus size={15} aria-hidden="true" />
                            <span>Add a product</span>
                        </a>
                    )}
                </div>
            </header>

            <div className="pp-summary">
                <div className="pp-summary-tile">
                    <strong>{summary.onPos}</strong>
                    <span>On the till</span>
                </div>
                <div className="pp-summary-tile">
                    <strong>{summary.total}</strong>
                    <span>Products</span>
                </div>
                <div className={`pp-summary-tile${summary.lowStock > 0 ? ' is-warn' : ''}`}>
                    <strong>{summary.lowStock}</strong>
                    <span>Running low</span>
                </div>
                <div className="pp-summary-tile">
                    <strong>{summary.archived}</strong>
                    <span>Archived</span>
                </div>
            </div>

            <Card>
                <div className="pp-filters">
                    <div className="pp-search">
                        <Search size={15} aria-hidden="true" />
                        <input
                            className="ps-input"
                            type="search"
                            value={search}
                            placeholder="Search by name, code or barcode"
                            aria-label="Search products"
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </div>
                    <Select
                        id="pp-filter-category"
                        value={payload.filters.categoryId ?? ''}
                        onChange={(value) => load({ categoryId: value === '' ? null : Number(value), page: 1 })}
                        placeholder="All categories"
                        options={payload.categories.map((category) => ({ value: category.id, label: category.name }))}
                    />
                    <Select
                        id="pp-filter-status"
                        value={payload.filters.status}
                        onChange={(value) => load({ status: value, page: 1 })}
                        options={payload.statusOptions}
                    />
                </div>

                {error && <Banner tone="error">{error}</Banner>}

                {payload.products.length === 0 ? (
                    <Empty title="Nothing to show.">
                        {payload.filters.search || payload.filters.status !== 'all' || payload.filters.categoryId
                            ? 'Nothing matches that. Clear the filters to see everything.'
                            : 'Add what you sell at the desk — drinks, bars, shakers — and it appears on the till.'}
                    </Empty>
                ) : (
                    <div className={`pp-table-wrap${loading ? ' is-loading' : ''}`}>
                        <table className="pp-table">
                            <thead>
                                <tr>
                                    <th scope="col">Product</th>
                                    <th scope="col">Category</th>
                                    <th scope="col" className="pp-num">Price</th>
                                    <th scope="col" className="pp-num">Stock</th>
                                    <th scope="col">On the till</th>
                                    <th scope="col"><span className="ps-sr">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {payload.products.map((product) => (
                                    <tr key={product.id} className={product.isArchived ? 'is-archived' : ''}>
                                        <th scope="row">
                                            <div className="pp-product">
                                                <span className="pp-thumb" aria-hidden="true">
                                                    {product.imageUrl
                                                        ? <img src={product.imageUrl} alt="" />
                                                        : <ImageIcon size={15} />}
                                                </span>
                                                <span className="pp-product-copy">
                                                    <span className="pp-product-name">{product.name}</span>
                                                    <span className="pp-product-meta">
                                                        {product.sku && <span>{product.sku}</span>}
                                                        {product.barcode && (
                                                            <span className="pp-barcode">
                                                                <Barcode size={12} aria-hidden="true" />
                                                                {product.barcode}
                                                            </span>
                                                        )}
                                                    </span>
                                                </span>
                                            </div>
                                        </th>
                                        <td>{product.categoryName || <span className="ps-hint">None</span>}</td>
                                        <td className="pp-num">
                                            {money(payload.gym, product.price)}
                                            {product.memberPrice !== null && (
                                                <span className="pp-member-price">
                                                    members {money(payload.gym, product.memberPrice)}
                                                </span>
                                            )}
                                        </td>
                                        <td className="pp-num"><StockCell product={product} /></td>
                                        <td>
                                            {product.isArchived
                                                ? <Pill tone="muted">Archived</Pill>
                                                : product.showOnPos && product.isActive
                                                    ? <Pill tone="green">Yes</Pill>
                                                    : <Pill tone="muted">No</Pill>}
                                        </td>
                                        <td className="pp-row-actions">
                                            <a className="ps-btn ps-btn--plain" href={product.editUrl}>Edit</a>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {pagination.lastPage > 1 && (
                    <nav className="pp-pager" aria-label="Pages">
                        <Button
                            disabled={pagination.page <= 1}
                            onClick={() => load({ page: pagination.page - 1 })}
                        >
                            Back
                        </Button>
                        <span className="ps-hint">Page {pagination.page} of {pagination.lastPage}</span>
                        <Button
                            disabled={pagination.page >= pagination.lastPage}
                            onClick={() => load({ page: pagination.page + 1 })}
                        >
                            Next
                        </Button>
                    </nav>
                )}
            </Card>

            {categoriesOpen && (
                <CategoriesDrawer
                    payload={payload}
                    onClose={() => setCategoriesOpen(false)}
                    onCategories={(categories) => onPayload({ ...payload, categories })}
                    onToast={onToast}
                />
            )}
        </>
    );
}
