// @ts-check
import React, { memo, useEffect, useMemo, useRef, useState } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { formatMoney } from '../util/money.js';
import { tilePaletteFor } from '../util/tilePalette.js';
import { selectCartQtyByProductId } from '../store/slices/cart.slice.js';
import { selectFavoriteProductIdSet, MEMBERSHIPS_CATEGORY_ID } from '../store/slices/catalog.slice.js';

// Stable empty reference for the category selector below. A category with
// no products in it has no bucket in productsByCategory, and an inline
// `|| []` would hand zustand a brand-new array on every render — which it
// reads as a change, and re-renders forever (React error #185).
const EMPTY_PRODUCTS = Object.freeze([]);

export default function ProductGrid() {
    const productsLoading = useStore((s) => s.catalog.loading);
    // Read the activeCategoryId's product list directly from the pre-built
    // index when a category is selected; otherwise fall back to the flat
    // `products` array. This keeps the no-search common case O(1).
    const activeCategoryId = useStore((s) => s.catalog.activeCategoryId);
    const products = useStore((s) => {
        if (activeCategoryId === MEMBERSHIPS_CATEGORY_ID) return EMPTY_PRODUCTS;
        if (activeCategoryId && s.catalog.productsByCategory) {
            return s.catalog.productsByCategory[activeCategoryId] || EMPTY_PRODUCTS;
        }
        return s.catalog.products;
    });
    const plans = useStore((s) => s.catalog.membershipPlans || EMPTY_PRODUCTS);
    const search = useStore((s) => s.catalog.search);
    const imageMode = useStore((s) => s.ui.imageMode);
    // Cashier-pinned favourites — shown in a tray above the grid for
    // one-tap access. Empty array means no tray rendered.
    const favoriteIds = useStore(useShallow((s) => s.catalog.favoriteProductIds || []));
    const allProducts = useStore((s) => s.catalog.products);
    // Scroll container ref — drives the floating "back to top" button.
    const gridRef = useRef(null);

    const filtered = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (!q) return products;
        return products.filter((p) => {
            const name = String(p.name ?? '').toLowerCase();
            if (name.includes(q)) return true;
            const sku = String(p.sku ?? '').toLowerCase();
            if (sku.includes(q)) return true;
            const barcode = String(p.barcode ?? '').toLowerCase();
            return barcode.includes(q);
        });
    }, [products, search]);

    // Resolve favourite IDs → product objects, dropping any that have
    // been removed from the catalog. Only show the tray when the
    // cashier isn't actively searching (search results take priority).
    const favoriteProducts = useMemo(() => {
        if (search.trim() || !favoriteIds.length) return [];
        const byId = new Map(allProducts.map((p) => [Number(p.id), p]));
        return favoriteIds
            .map((id) => byId.get(Number(id)))
            .filter(Boolean);
    }, [favoriteIds, allProducts, search]);

    // Membership plans show under their own chip and at the end of "All". A
    // product category never lists them. Search covers them wherever they show.
    const filteredPlans = useMemo(() => {
        if (activeCategoryId !== '' && activeCategoryId !== MEMBERSHIPS_CATEGORY_ID) return EMPTY_PRODUCTS;
        const q = search.trim().toLowerCase();
        if (!q) return plans;
        return plans.filter((plan) => String(plan.name ?? '').toLowerCase().includes(q));
    }, [plans, search, activeCategoryId]);

    if (productsLoading && products.length === 0 && filteredPlans.length === 0) {
        return <div className="pos-react-grid__empty">Loading products…</div>;
    }

    if (filtered.length === 0 && filteredPlans.length === 0) {
        return (
            <div className="pos-react-grid__empty">
                {search.trim()
                    ? 'Nothing matches your search.'
                    : activeCategoryId
                        ? 'Nothing in this category.'
                        : 'No products available for this register.'}
            </div>
        );
    }

    return (
        <>
            {favoriteProducts.length > 0 && (
                <FavoritesTray products={favoriteProducts} imageMode={imageMode} />
            )}
            <div ref={gridRef} className={`pos-react-grid ${imageMode === 'off' ? 'is-compact-grid' : ''}`} role="list">
                {filtered.map((product) => (
                    <ProductTileConnected key={product.id} product={product} />
                ))}
                {filteredPlans.map((plan) => (
                    // Plan ids and product ids come from different tables and
                    // can be the same number, so the key says which it is.
                    <MembershipPlanTile key={`plan-${plan.id}`} plan={plan} />
                ))}
            </div>
            <CatalogScrollTop targetRef={gridRef} />
        </>
    );
}

/**
 * Floating "back to top" button for the product grid. Appears only
 * once the cashier has scrolled a screenful into a long category, and
 * smooth-scrolls the grid back to the first row. Anchored to the
 * catalog column (bottom-right) so it never collides with the
 * cart-side bulk-quantity pill on the opposite edge.
 */
function CatalogScrollTop({ targetRef }) {
    const [visible, setVisible] = useState(false);
    useEffect(() => {
        const el = targetRef.current;
        if (!el) return undefined;
        let raf = null;
        const onScroll = () => {
            if (raf) return;
            raf = requestAnimationFrame(() => {
                raf = null;
                setVisible(el.scrollTop > 360);
            });
        };
        el.addEventListener('scroll', onScroll, { passive: true });
        onScroll();
        return () => {
            el.removeEventListener('scroll', onScroll);
            if (raf) cancelAnimationFrame(raf);
        };
    }, [targetRef]);

    if (!visible) return null;
    const toTop = () => {
        const el = targetRef.current;
        if (!el) return;
        try { el.scrollTo({ top: 0, behavior: 'smooth' }); }
        catch (_e) { el.scrollTop = 0; }
    };
    return (
        <button
            type="button"
            className="pos-react-catalog-scrolltop"
            onClick={toTop}
            aria-label="Scroll back to the top of the products"
            title="Back to top"
        >
            ↑
        </button>
    );
}

/**
 * FavoritesTray — single-row scroll strip above the grid. Holds the
 * cashier-starred products for one-tap access (drinks, day passes, the
 * SKUs that sell all day). Compact tiles even in image-on mode so the
 * tray takes only one row regardless of the grid density setting.
 */
function FavoritesTray({ products, imageMode }) {
    const addProduct = useStore((s) => s.cart.addProduct);
    return (
        <div className="pos-react-favorites" role="region" aria-label="Pinned products">
            <span className="pos-react-favorites__label">★ Favourites</span>
            <div className="pos-react-favorites__scroll">
                {products.map((p) => (
                    <FavoriteChip key={p.id} product={p} onAdd={addProduct} imageMode={imageMode} />
                ))}
            </div>
        </div>
    );
}

const FavoriteChip = memo(function FavoriteChip({ product, onAdd, imageMode }) {
    const toggleFavorite = useStore((s) => s.catalog.toggleFavoriteProduct);
    const palette = product.tile_palette || tilePaletteFor(product.name || '');
    const imageUrl = imageMode === 'off' ? null : (product.image_url || null);
    const style = {
        '--tile-accent': palette.accent,
        '--tile-bg-dark': palette.dark_bg,
        '--tile-text-dark': palette.dark_text,
        '--tile-bg-light': palette.light_bg,
        '--tile-text-light': palette.light_text,
    };
    return (
        <div className="pos-react-favorites__item" style={style}>
            <button
                type="button"
                className="pos-react-favorites__tile"
                onClick={() => onAdd(product)}
                title={product.name}
            >
                {imageUrl ? (
                    <span className="pos-react-favorites__thumb">
                        <img src={imageUrl} alt="" loading="lazy" decoding="async" />
                    </span>
                ) : null}
                <span className="pos-react-favorites__name">{product.name}</span>
                <span className="pos-react-favorites__price">
                    {formatMoney(product.price)}
                </span>
            </button>
            <button
                type="button"
                className="pos-react-favorites__unpin"
                onClick={(e) => { e.stopPropagation(); toggleFavorite(product.id); }}
                title="Remove from favourites"
                aria-label="Remove from favourites"
            >
                ✕
            </button>
        </div>
    );
});

/**
 * A membership plan, as a tile. Same frame as a product tile so the grid
 * stays one grid, with the things a plan has no use for left off: no stock,
 * no favourite star, no image. Under the name it says how the plan is billed
 * ("monthly") and, for a women-only or men-only plan, who it is for.
 */
const MembershipPlanTile = memo(function MembershipPlanTile({ plan }) {
    const addMembershipPlan = useStore((s) => s.cart.addMembershipPlan);
    const compactMode = useStore((s) => s.ui.imageMode) === 'off';
    const inCart = useStore((s) => (s.cart.lines || []).some(
        (line) => Number(line.membershipPlanId) === Number(plan.id),
    ));

    const palette = plan.tile_palette || tilePaletteFor(plan.name || '');
    const tileStyle = useMemo(() => ({
        '--tile-accent': palette.accent,
        '--tile-bg-light': palette.light_bg,
        '--tile-text-light': palette.light_text,
        '--tile-sub-light': palette.light_sub,
        '--tile-bg-dark': palette.dark_bg,
        '--tile-text-dark': palette.dark_text,
        '--tile-sub-dark': palette.dark_sub,
    }), [palette]);

    const terms = [plan.billing_description, plan.audience_label].filter(Boolean).join(' · ');

    return (
        <button
            type="button"
            role="listitem"
            className={`pos-react-grid__tile pos-react-grid__tile--membership ${compactMode ? 'is-compact' : ''} ${inCart ? 'is-in-cart' : ''}`}
            onClick={() => addMembershipPlan(plan)}
            title={plan.description || plan.name}
            style={tileStyle}
        >
            {inCart && (
                <span className="pos-react-grid__tile-in-cart" aria-label="On the current order">
                    ×1
                </span>
            )}
            {!compactMode && (
                <span className="pos-react-grid__tile-media" aria-hidden="true">
                    <span className="pos-react-grid__tile-media-placeholder">
                        {String(plan.name ?? '?').slice(0, 1).toUpperCase()}
                    </span>
                </span>
            )}
            <span className="pos-react-grid__tile-body">
                <span className="pos-react-grid__tile-name">{plan.name}</span>
                {/* The no-image tile is a fixed 100px: no room for a line of its
                    own, so how the plan is billed takes the corner instead. */}
                {!compactMode && terms && <span className="pos-react-grid__tile-terms">{terms}</span>}
                <span className="pos-react-grid__tile-foot">
                    <span className="pos-react-grid__tile-price">
                        {formatMoney(plan.price)}
                    </span>
                    <span className="pos-react-grid__tile-stock-mini">
                        {compactMode ? (plan.billing_description || 'Membership') : 'Membership'}
                    </span>
                </span>
            </span>
        </button>
    );
});

/**
 * Subscribes to `addProduct` from the cart slice. Zustand action references
 * are stable so this hook returns the same function across renders — the
 * inner ProductTile can stay memoized.
 */
const ProductTileConnected = memo(function ProductTileConnected({ product }) {
    const addProduct = useStore((s) => s.cart.addProduct);
    const imageMode = useStore((s) => s.ui.imageMode);
    // Quantity of THIS product already in the cart. Reads a primitive
    // out of the content-cached map, so the tile only re-renders when
    // its own quantity changes — not on every unrelated cart mutation.
    const cartQty = useStore((s) => selectCartQtyByProductId(s)[product.id] || 0);
    return (
        <ProductTile
            product={product}
            onAdd={addProduct}
            imageMode={imageMode}
            cartQty={cartQty}
        />
    );
});

/**
 * Memoized so the grid only diffs tiles whose product object actually
 * changed. Typing in the search bar narrows the filtered list — tiles that
 * stay in the list skip render entirely.
 */
const ProductTile = memo(function ProductTile({ product, onAdd, imageMode = 'on', cartQty = 0 }) {
    const isFavorite = useStore((s) => selectFavoriteProductIdSet(s).has(Number(product.id)));
    const toggleFavorite = useStore((s) => s.catalog.toggleFavoriteProduct);
    const imageUrl = imageMode === 'off' ? null : (product.image_url || null);
    const compactMode = imageMode === 'off';
    // Stock comes straight off the product row: nothing is shown for a
    // product that isn't stock-tracked, "Low · N" once it reaches the
    // owner's low-stock threshold, "Out" at zero. A product that allows
    // backorders still sells at zero, so it shows the badge without the
    // tile being disabled.
    const isTracked = product.track_inventory === true;
    const stockQuantity = Number(product.stock_quantity ?? 0);
    const lowStockThreshold = Number(product.low_stock_threshold ?? 0);
    const isOut = isTracked && stockQuantity <= 0;
    const isLow = isTracked && stockQuantity > 0
        && lowStockThreshold > 0 && stockQuantity <= lowStockThreshold;
    const blocked = isOut && product.allow_backorder !== true;
    const stockBadge = isOut
        ? { tone: 'out', label: 'Out' }
        : isLow
            ? { tone: 'low', label: `Low · ${stockQuantity}` }
            : null;

    const [touched, setTouched] = React.useState(false);
    const handleClick = () => {
        if (blocked) return; // refuse direct-add for out-of-stock products
        setTouched(true);
        // Reset after the animation completes; useRef + timeout if reduced motion is on.
        setTimeout(() => setTouched(false), 400);
        onAdd(product);
    };

    // Category palette → CSS variables: each tile carries the colour of its
    // category (product_categories.color, turned into the light/dark pairs
    // in catalog.slice) so the no-image grid stays readable and tap-targets
    // are colour-coded by section. Falls back to a client-side derivation
    // (CRC32 of the product name) for a cached snapshot that predates the
    // palette. Memoised on the product so the 7-entry style object isn't
    // reallocated on every re-render (e.g. a cartQty tick).
    const palette = React.useMemo(
        () => product.tile_palette || tilePaletteFor(product.name || ''),
        [product],
    );
    const tileStyle = React.useMemo(() => ({
        '--tile-accent': palette.accent,
        '--tile-bg-light': palette.light_bg,
        '--tile-text-light': palette.light_text,
        '--tile-sub-light': palette.light_sub,
        '--tile-bg-dark': palette.dark_bg,
        '--tile-text-dark': palette.dark_text,
        '--tile-sub-dark': palette.dark_sub,
    }), [palette]);

    return (
        <button
            type="button"
            role="listitem"
            className={`pos-react-grid__tile ${imageUrl ? 'has-image' : ''} ${compactMode ? 'is-compact' : ''} ${blocked ? 'is-out' : ''} ${cartQty > 0 ? 'is-in-cart' : ''} ${touched ? 'is-touched' : ''}`}
            onClick={handleClick}
            disabled={blocked}
            title={isOut ? `${product.name} — out of stock` : product.name}
            aria-disabled={blocked}
            style={tileStyle}
        >
            {cartQty > 0 && (
                <span
                    className="pos-react-grid__tile-in-cart"
                    aria-label={`${cartQty} in current order`}
                    title={`${cartQty} already in the order`}
                >
                    ×{cartQty}
                </span>
            )}
            {!compactMode && (
                <span className="pos-react-grid__tile-media" aria-hidden="true">
                    {imageUrl ? (
                        <img src={imageUrl} alt="" loading="lazy" decoding="async" />
                    ) : (
                        <span className="pos-react-grid__tile-media-placeholder">
                            {String(product.name ?? '?').slice(0, 1).toUpperCase()}
                        </span>
                    )}
                    {stockBadge && (
                        <span className={`pos-react-grid__tile-stock pos-react-grid__tile-stock--${stockBadge.tone}`}>
                            {stockBadge.label}
                        </span>
                    )}
                </span>
            )}
            <span className="pos-react-grid__tile-body">
                <span className="pos-react-grid__tile-name">{product.name}</span>
                <span className="pos-react-grid__tile-foot">
                    <span className="pos-react-grid__tile-price">
                        {formatMoney(product.price)}
                    </span>
                    {/* No-image tiles: the stock badge lives in a quiet flex
                        cluster to the RIGHT of the price. The price keeps its
                        full width — so nothing can ever overlap it (the old
                        absolute badge did). */}
                    {compactMode
                        ? stockBadge && (
                            <span className="pos-react-grid__tile-meta">
                                <span className={`pos-react-grid__tile-stock pos-react-grid__tile-stock--${stockBadge.tone}`}>
                                    {stockBadge.label}
                                </span>
                            </span>
                        )
                        : (isTracked && !isOut && !isLow && (
                            <span className="pos-react-grid__tile-stock-mini" title={`Stock ${stockQuantity}`}>
                                ×{stockQuantity}
                            </span>
                        ))}
                </span>
            </span>
            {touched && <span className="pos-react-grid__tile-ripple" aria-hidden="true" />}
            {/* Favourite star — stop-propagation so tapping the star
                doesn't also add the product to the cart. Lives outside
                the main click target so it has its own focus ring. */}
            <span
                role="checkbox"
                tabIndex={0}
                aria-checked={isFavorite}
                aria-label={isFavorite ? 'Remove from favourites' : 'Add to favourites'}
                title={isFavorite ? 'Remove from favourites' : 'Pin to favourites tray'}
                className={`pos-react-grid__tile-fav ${isFavorite ? 'is-active' : ''}`}
                onClick={(e) => { e.stopPropagation(); toggleFavorite(product.id); }}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        e.stopPropagation();
                        toggleFavorite(product.id);
                    }
                }}
            >
                {isFavorite ? '★' : '☆'}
            </span>
        </button>
    );
});
