// @ts-check
import React from 'react';
import { useStore } from '../hooks/useStore.js';
import SearchBar from './SearchBar.jsx';
import CategoryRail from './CategoryRail.jsx';
import ProductGrid from './ProductGrid.jsx';
import BulkQuantityIndicator from './BulkQuantityIndicator.jsx';
import RecentProductsTray from './RecentProductsTray.jsx';

export default function LeftPanel() {
    // Both the search bar and recent-products tray are per-device
    // layout toggles (UI slice, persisted). Default: search ON
    // (barcode-scan target), recent OFF (keeps the grid uncluttered).
    const showSearchBar = useStore((s) => s.ui.showSearchBar);
    const showRecentProducts = useStore((s) => s.ui.showRecentProducts);

    return (
        <section className="pos-react-leftpanel" aria-label="Product browsing">
            {showSearchBar && <SearchBar />}
            {showRecentProducts && <RecentProductsTray />}
            <CategoryRail />
            <ProductGrid />
            <BulkQuantityIndicator />
        </section>
    );
}
