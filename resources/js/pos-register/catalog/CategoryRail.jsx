// @ts-check
import React from 'react';
import { useStore } from '../hooks/useStore.js';
import { tilePaletteFor } from '../util/tilePalette.js';
import { MEMBERSHIPS_CATEGORY_ID } from '../store/slices/catalog.slice.js';

export default function CategoryRail() {
    const categories = useStore((s) => s.catalog.categories);
    const hasPlans = useStore((s) => (s.catalog.membershipPlans || []).length > 0);
    const membershipPalette = useStore((s) => s.catalog.membershipPalette);
    const activeId = useStore((s) => s.catalog.activeCategoryId);
    const setCategory = useStore((s) => s.catalog.setCategory);

    if ((!categories || categories.length === 0) && !hasPlans) {
        return null;
    }

    return (
        <div className="pos-react-categories" role="tablist" aria-label="Product categories">
            <button
                type="button"
                role="tab"
                aria-selected={activeId === ''}
                className={`pos-react-categories__chip ${activeId === '' ? 'is-active' : ''}`}
                onClick={() => setCategory('')}
            >
                All
            </button>
            {/* Memberships sit next to All, ahead of the shop's own
                categories: it is the one chip every gym has, so it keeps the
                same place on every till. Only shown when there is a plan to
                sell. */}
            {hasPlans && (
                <button
                    type="button"
                    role="tab"
                    aria-selected={activeId === MEMBERSHIPS_CATEGORY_ID}
                    className={`pos-react-categories__chip has-palette ${activeId === MEMBERSHIPS_CATEGORY_ID ? 'is-active' : ''}`}
                    onClick={() => setCategory(MEMBERSHIPS_CATEGORY_ID)}
                    style={{
                        '--chip-accent': membershipPalette.accent,
                        '--chip-bg-light': membershipPalette.light_bg,
                        '--chip-text-light': membershipPalette.light_text,
                        '--chip-bg-dark': membershipPalette.dark_bg,
                        '--chip-text-dark': membershipPalette.dark_sub,
                    }}
                >
                    Memberships
                </button>
            )}
            {(categories || []).map((cat) => {
                // Tint each chip with a softer version of the category's own
                // colour (product_categories.color) — the same colour every
                // product tile in the category carries, but as a tinted
                // background + accent left-border so the chip is a subtle
                // identifier rather than a competing visual element. Falls
                // back to a client-side palette derivation so the colour
                // shows even on a stale snapshot that has no palette.
                const p = cat.palette || tilePaletteFor(cat.name);
                const style = {
                    '--chip-accent': p.accent,
                    '--chip-bg-light': p.light_bg,
                    '--chip-text-light': p.light_text,
                    '--chip-bg-dark': p.dark_bg,
                    '--chip-text-dark': p.dark_sub,
                };
                return (
                    <button
                        key={cat.id}
                        type="button"
                        role="tab"
                        aria-selected={activeId === cat.id}
                        className={`pos-react-categories__chip has-palette ${activeId === cat.id ? 'is-active' : ''}`}
                        onClick={() => setCategory(cat.id)}
                        style={style}
                    >
                        {cat.name}
                    </button>
                );
            })}
        </div>
    );
}
