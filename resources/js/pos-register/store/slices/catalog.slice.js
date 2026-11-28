// @ts-check
import { setTillCurrency } from '../../util/money.js';

/**
 * Catalog slice — hydrated from the bootstrap snapshot.
 *
 * The snapshot ships the gym's own rows: `products` (id, name, price, sku,
 * barcode, tax_rate, stock, member pricing, image_url, product_category_id,
 * display_order) and `product_categories` (id, name, slug, color,
 * display_order). This slice normalises them once per snapshot — Eloquent
 * serialises decimal columns as strings, so every numeric field is coerced
 * here rather than in each component — resolves the tile colour from the
 * product's category, and builds the two lookups the grid reads:
 * `productsById` and `productsByCategory`.
 */

// Neutral tile colour, used for products with no category (and for a
// category whose `color` column is empty or unreadable). Matches the
// product_categories.color default so an uncategorised product looks
// like an untinted one rather than a random colour.
const NEUTRAL_CATEGORY_COLOR = '#6b7280';

// The chip that narrows the grid to membership plans. Not a product category
// row, so it carries a word instead of an id and can never collide with one.
export const MEMBERSHIPS_CATEGORY_ID = 'memberships';

// Every membership tile and the Memberships chip share the brand blue.
const MEMBERSHIP_COLOR = '#006bff';

export function createCatalogSlice(set, get, _store) {
    return {
        ready: false,
        loading: false,
        error: null,
        products: [],
        productsById: {},
        productsByCategory: {},    // { [catId]: Product[] } — O(1) category filter
        categories: [],
        // The memberships the desk can sell (snapshot `membership_plans`).
        membershipPlans: [],
        membershipPalette: paletteFromColor(MEMBERSHIP_COLOR),
        // The server's stamp on the catalogue this slice is holding. The
        // catalogue watcher compares it with the live one and re-fetches the
        // snapshot when they differ — see services/catalogWatch.js.
        catalogVersion: '',
        search: '',
        activeCategoryId: '',
        snapshotCursor: 0,
        lastBootstrapAt: 0,
        hydratedFromCache: false,  // true if first paint came from localStorage
        snapshot: null,            // full bootstrap snapshot — kept for debug only

        // Cashier-pinned favourite products — pure client-side, persisted
        // in localStorage under `pos.react.catalog.favoriteProductIds`.
        // Renders in a FavoritesTray at the top of the grid for one-tap
        // access to the cashier's most-used items (drinks, supplements, etc.)
        // without scrolling the catalog.
        favoriteProductIds: [],

        toggleFavoriteProduct(productId) {
            const id = Number(productId);
            if (!id) return;
            set((state) => {
                const cur = new Set((state.catalog.favoriteProductIds || []).map((n) => Number(n)));
                if (cur.has(id)) cur.delete(id);
                else cur.add(id);
                state.catalog.favoriteProductIds = Array.from(cur);
            });
            try {
                localStorage.setItem(
                    'pos.react.catalog.favoriteProductIds',
                    JSON.stringify(get().catalog.favoriteProductIds)
                );
            } catch (_e) { /* private mode */ }
        },

        hydrateFavorites() {
            try {
                const raw = localStorage.getItem('pos.react.catalog.favoriteProductIds');
                if (!raw) return;
                const parsed = JSON.parse(raw);
                if (!Array.isArray(parsed)) return;
                set((state) => {
                    state.catalog.favoriteProductIds = parsed
                        .map((n) => Number(n))
                        .filter((n) => n > 0);
                });
            } catch (_e) { /* ignore */ }
        },

        setSearch(query) {
            set((state) => {
                state.catalog.search = String(query ?? '');
            });
        },

        setCategory(categoryId) {
            set((state) => {
                state.catalog.activeCategoryId = String(categoryId ?? '');
            });
        },

        applySnapshot(snapshot, { fromCache = false } = {}) {
            // The snapshot names the gym's currency too. A till that booted
            // from a cached page picks it up here.
            if (snapshot?.currency || snapshot?.gym?.currency) {
                setTillCurrency(snapshot.currency || snapshot.gym.currency);
            }

            // Categories first — each product's tile colour is read off its
            // category, so the palette map has to exist before the products
            // are normalised.
            const categories = buildCategories(snapshot?.categories);
            const paletteByCategoryId = {};
            for (const cat of categories) {
                paletteByCategoryId[cat.id] = cat.palette;
            }

            const rawProducts = Array.isArray(snapshot?.products) ? snapshot.products : [];
            const products = rawProducts
                .filter((p) => p && p.id != null)
                .map((p) => normalizeProduct(p, paletteByCategoryId))
                // The owner's order from products.display_order, name as the
                // tie-break so two products on the same rank never swap
                // places between snapshots.
                .sort((a, b) => (a.display_order - b.display_order) || a.name.localeCompare(b.name));

            const productsById = {};
            const productsByCategory = {};
            for (const p of products) {
                productsById[String(p.id)] = p;
                const key = p.product_category_id != null ? String(p.product_category_id) : null;
                if (key != null) {
                    (productsByCategory[key] ??= []).push(p);
                }
            }

            const membershipPalette = paletteFromColor(MEMBERSHIP_COLOR);
            const membershipPlans = (Array.isArray(snapshot?.membership_plans) ? snapshot.membership_plans : [])
                .filter((plan) => plan && plan.id != null)
                .map((plan) => normalizePlan(plan, membershipPalette))
                .sort((a, b) => (a.display_order - b.display_order) || a.name.localeCompare(b.name));

            set((state) => {
                state.catalog.snapshot = snapshot || null;
                state.catalog.membershipPlans = membershipPlans;
                // A snapshot from a server that does not stamp its catalogue
                // leaves the old stamp alone rather than blanking it.
                if (snapshot?.catalog_version) {
                    state.catalog.catalogVersion = String(snapshot.catalog_version);
                }
                state.catalog.products = products;
                state.catalog.productsById = productsById;
                state.catalog.productsByCategory = productsByCategory;
                state.catalog.categories = categories;
                state.catalog.hydratedFromCache = !!fromCache;

                // Hydrate cashier-pinned favourites from localStorage on
                // the same beat as the snapshot so the FavoritesTray
                // paints with the correct set on first render. Skipped
                // when no entries persisted yet — empty array stands in
                // as the empty-state until the cashier stars something.
                try {
                    const raw = localStorage.getItem('pos.react.catalog.favoriteProductIds');
                    if (raw) {
                        const parsed = JSON.parse(raw);
                        if (Array.isArray(parsed)) {
                            state.catalog.favoriteProductIds = parsed
                                .map((n) => Number(n))
                                .filter((n) => n > 0);
                        }
                    }
                } catch (_e) { /* private mode */ }

                // Drop a stale active category that no longer exists in the
                // new snapshot's set (e.g. the category was deleted or
                // deactivated) so the grid never shows an empty list for a
                // category the cashier can no longer see.
                const stillThere = state.catalog.activeCategoryId === MEMBERSHIPS_CATEGORY_ID
                    ? membershipPlans.length > 0
                    : state.catalog.categories.some((c) => c.id === state.catalog.activeCategoryId);
                if (state.catalog.activeCategoryId && !stillThere) {
                    state.catalog.activeCategoryId = '';
                }

                state.catalog.snapshotCursor = snapshot?.cursor ?? state.catalog.snapshotCursor;
                state.catalog.lastBootstrapAt = Date.now();
                state.catalog.ready = true;
                state.catalog.loading = false;
                state.catalog.error = null;
            });

            // A membership already on the sale follows its plan's price: the
            // server rings that line at the figure the till sends, so an old
            // figure left on the cart is what the member would be charged.
            // A product line follows its product the same way: the server
            // rings it at the product's price and refuses a sale whose total
            // is different, after the card has been charged.
            if (!fromCache) {
                try {
                    get().cart?.repriceMembershipLines?.(membershipPlans);
                    get().cart?.repriceProductLines?.(productsById);
                } catch (_e) { /* the next snapshot tries again */ }
            }

            // Seed the operations summary from the bootstrap snapshot.
            // Cross-slice writes happen outside the `set` body — immer
            // drafts are scoped to catalog only. Skipped when the snapshot
            // came from cache (a fresh fetch is coming any moment; better
            // to wait for live numbers than paint stale ones from yesterday).
            if (!fromCache && snapshot?.operations_summary && typeof snapshot.operations_summary === 'object') {
                try {
                    const summary = snapshot.operations_summary;
                    get().printJobs?.applySummary?.(summary.print_jobs);
                    get().stockAlerts?.applySummary?.(summary.stock_alerts);
                } catch (_e) { /* ignore — badges are advisory */ }
            }
        },

        setCatalogVersion(version) {
            set((state) => {
                state.catalog.catalogVersion = String(version ?? '');
            });
        },

        setLoading(loading) {
            set((state) => {
                state.catalog.loading = !!loading;
            });
        },

        setError(error) {
            set((state) => {
                state.catalog.error = error ? String(error) : null;
                state.catalog.loading = false;
            });
        },
    };
}

function toNumber(value) {
    const n = Number(value);
    return Number.isFinite(n) ? n : 0;
}

// Boolean columns arrive as 1/0, true/false or "1"/"0" depending on the
// driver. A missing key falls back to the column's own default rather than
// to false — a snapshot that omits `eligible_for_member_discount` must not
// quietly turn member pricing off.
function toBool(value, fallback = false) {
    if (value == null || value === '') return fallback;
    return value === true || value === 1 || value === '1';
}

/**
 * Snapshot row → the shape the grid and the cart read. Spreads the row so
 * nothing is lost, then coerces the columns that arrive as strings and
 * attaches the tile colour resolved from the product's category.
 */
function normalizeProduct(raw, paletteByCategoryId) {
    const categoryKey = raw.product_category_id != null ? String(raw.product_category_id) : null;
    // The member price arrives in the same money as `unit_price` — the shelf
    // price on a tax-inclusive product — because that is what the server
    // charges a member. Null means the product has no member price of its own
    // and a percentage decides it instead.
    const memberPrice = raw.member_price == null || raw.member_price === ''
        ? null
        : toNumber(raw.member_price);
    const memberDiscount = raw.member_discount_percentage == null || raw.member_discount_percentage === ''
        ? null
        : toNumber(raw.member_discount_percentage);

    return {
        ...raw,
        id: Number(raw.id),
        name: String(raw.name ?? ''),
        price: toNumber(raw.price),
        tax_rate: toNumber(raw.tax_rate),
        // Both publishers always send this; the fallback is the products
        // column's own default, so a row that somehow arrives without it is
        // read the way the database would read it.
        price_includes_tax: toBool(raw.price_includes_tax, true),
        eligible_for_member_discount: toBool(raw.eligible_for_member_discount, true),
        member_price: memberPrice,
        member_discount_percentage: memberDiscount,
        track_inventory: toBool(raw.track_inventory),
        stock_quantity: toNumber(raw.stock_quantity),
        low_stock_threshold: toNumber(raw.low_stock_threshold),
        allow_backorder: toBool(raw.allow_backorder),
        display_order: toNumber(raw.display_order),
        tile_palette: (categoryKey && paletteByCategoryId[categoryKey])
            || paletteFromColor(NEUTRAL_CATEGORY_COLOR),
    };
}

/**
 * Snapshot `membership_plans` row → the shape the grid and the cart read.
 * `kind` is what tells a plan tile from a product tile where the two share a
 * list: their ids come from different tables and can be the same number.
 */
function normalizePlan(raw, palette) {
    return {
        ...raw,
        kind: 'membership',
        id: Number(raw.id),
        name: String(raw.name ?? ''),
        price: toNumber(raw.price),
        unit_price: toNumber(raw.unit_price ?? raw.price),
        billing_description: String(raw.billing_description ?? ''),
        audience_label: String(raw.audience_label ?? ''),
        display_order: toNumber(raw.display_order),
        tile_palette: palette,
    };
}

/**
 * Snapshot `categories` → the chip list the CategoryRail renders, in the
 * owner's display_order. Ids are strings throughout so they compare
 * directly against `activeCategoryId` and the productsByCategory keys.
 */
function buildCategories(rows) {
    if (!Array.isArray(rows)) return [];
    return rows
        .filter((c) => c && c.id != null)
        .map((c) => ({
            id: String(c.id),
            name: String(c.name ?? '') || `Category ${c.id}`,
            slug: String(c.slug ?? ''),
            color: String(c.color ?? '') || NEUTRAL_CATEGORY_COLOR,
            display_order: toNumber(c.display_order),
            // The chip and every product tile in the category share this
            // palette, derived from the category's own colour.
            palette: paletteFromColor(c.color),
        }))
        .sort((a, b) => (a.display_order - b.display_order) || a.name.localeCompare(b.name));
}

/**
 * Category colour (`product_categories.color`, a #rrggbb string) → the seven
 * CSS custom properties a tile and a category chip need: an accent, plus a
 * background/text/sub-text pair for the light and dark themes. Tints towards
 * white for backgrounds and darkens for text so any colour the owner picks
 * stays readable in both themes.
 */
function paletteFromColor(color) {
    const rgb = parseHexColor(color) || parseHexColor(NEUTRAL_CATEGORY_COLOR);
    return {
        accent: toHexColor(rgb),
        light_bg: toHexColor(lighten(rgb, 0.86, 0.88)),
        light_text: toHexColor(darken(rgb, 0.28, 0.45)),
        light_sub: toHexColor(darken(rgb, 0.46, 0.34)),
        dark_bg: toHexColor(darken(rgb, 0.24, 0.45)),
        dark_text: '#FFFFFF',
        dark_sub: toHexColor(lighten(rgb, 0.72, 0.72)),
    };
}

// Perceived brightness, 0 (black) to 1 (white).
function luminance({ r, g, b }) {
    return (0.299 * r + 0.587 * g + 0.114 * b) / 255;
}

/**
 * Mix towards white by at least `weight`, going further if that is still
 * too dark to sit behind dark text. Keeps a near-black category colour from
 * producing an unreadable chip.
 */
function lighten(rgb, weight, minLuminance) {
    let w = Math.min(Math.max(weight, 0), 1);
    let out = tint(rgb, w);
    while (w < 1 && luminance(out) < minLuminance) {
        w = Math.min(1, w + 0.06);
        out = tint(rgb, w);
    }
    return out;
}

/**
 * Mix towards black by at least `weight`, going further if that is still
 * too light to read as text. Keeps a near-white category colour from
 * producing invisible text.
 */
function darken(rgb, weight, maxLuminance) {
    let w = Math.min(Math.max(weight, 0), 1);
    let out = shade(rgb, w);
    while (w < 1 && luminance(out) > maxLuminance) {
        w = Math.min(1, w + 0.06);
        out = shade(rgb, w);
    }
    return out;
}

function parseHexColor(value) {
    const raw = String(value ?? '').trim().replace(/^#/, '');
    const hex = raw.length === 3
        ? raw.split('').map((ch) => ch + ch).join('')
        : raw;
    if (!/^[0-9a-fA-F]{6}$/.test(hex)) return null;
    return {
        r: parseInt(hex.slice(0, 2), 16),
        g: parseInt(hex.slice(2, 4), 16),
        b: parseInt(hex.slice(4, 6), 16),
    };
}

// Mix towards white by `weight` (0 = unchanged, 1 = white).
function tint({ r, g, b }, weight) {
    const w = Math.min(Math.max(weight, 0), 1);
    return {
        r: r + (255 - r) * w,
        g: g + (255 - g) * w,
        b: b + (255 - b) * w,
    };
}

// Mix towards black by `weight` (0 = unchanged, 1 = black).
function shade({ r, g, b }, weight) {
    const w = Math.min(Math.max(weight, 0), 1);
    return { r: r * (1 - w), g: g * (1 - w), b: b * (1 - w) };
}

function toHexColor({ r, g, b }) {
    const channel = (n) => Math.round(Math.min(Math.max(n, 0), 255))
        .toString(16)
        .padStart(2, '0')
        .toUpperCase();
    return `#${channel(r)}${channel(g)}${channel(b)}`;
}

// Set of favourite product ids (as Numbers) for O(1) membership tests from the
// product tiles. Cached on the favoriteProductIds ARRAY REFERENCE — rebuilt only
// when favourites actually change, so every tile's `.has(id)` is a cache hit
// instead of re-running an O(favourites) Array.includes on every store tick
// (cart updates, toasts, offline state). Mirrors selectCartQtyByProductId.
const EMPTY_FAVORITE_SET = Object.freeze(new Set());
let _favCacheArr = null;
let _favCacheSet = EMPTY_FAVORITE_SET;
export function selectFavoriteProductIdSet(state) {
    const ids = state.catalog.favoriteProductIds;
    if (ids === _favCacheArr) return _favCacheSet;
    if (!Array.isArray(ids) || ids.length === 0) {
        _favCacheArr = ids;
        _favCacheSet = EMPTY_FAVORITE_SET;
        return _favCacheSet;
    }
    _favCacheArr = ids;
    _favCacheSet = new Set(ids.map((n) => Number(n)));
    return _favCacheSet;
}
