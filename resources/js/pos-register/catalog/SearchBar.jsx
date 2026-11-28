// @ts-check
import React, { useEffect, useRef, useState } from 'react';
import { useStore } from '../hooks/useStore.js';

/**
 * Local state holds the displayed input. The store's `search` is committed
 * on a trailing 150ms debounce so the ProductGrid only re-filters once the
 * user pauses typing — large catalogs no longer feel laggy per-keystroke.
 *
 * If `setSearch` is called from elsewhere (e.g. barcode scan), `useEffect`
 * pulls that back into the local state so the input mirrors the store.
 */
export default function SearchBar() {
    const storeValue = useStore((s) => s.catalog.search);
    const setSearch = useStore((s) => s.catalog.setSearch);
    // Bumped by the UI slice whenever the bar should grab focus (the
    // bar was just toggled on, or `/` was pressed). Drives the focus
    // effect so a barcode wedge scanner types straight in.
    const focusNonce = useStore((s) => s.ui.searchFocusNonce);

    const [value, setValue] = useState(storeValue);
    const timerRef = useRef(null);
    const lastStoreValueRef = useRef(storeValue);
    const inputRef = useRef(null);

    // Focus on mount (bar just shown) and on each focus request.
    // Deferred a frame so the input is laid out before we focus it.
    useEffect(() => {
        const el = inputRef.current;
        if (!el) return undefined;
        const id = requestAnimationFrame(() => {
            try { el.focus({ preventScroll: true }); } catch (_e) { el.focus(); }
        });
        return () => cancelAnimationFrame(id);
    }, [focusNonce]);

    // Sync from store → local when the store changes from outside (e.g. a
    // category chip clears the search, or an external action).
    useEffect(() => {
        if (storeValue !== lastStoreValueRef.current) {
            lastStoreValueRef.current = storeValue;
            setValue(storeValue);
        }
    }, [storeValue]);

    const commit = (next) => {
        if (timerRef.current) clearTimeout(timerRef.current);
        timerRef.current = setTimeout(() => {
            lastStoreValueRef.current = next;
            setSearch(next);
        }, 150);
    };

    const onChange = (e) => {
        const next = e.target.value;
        setValue(next);
        commit(next);
    };

    const clear = () => {
        if (timerRef.current) clearTimeout(timerRef.current);
        setValue('');
        lastStoreValueRef.current = '';
        setSearch('');
    };

    // Escape clears the search and blurs — a fast "back to the full
    // grid" gesture without reaching for the ✕. Only acts when there's
    // something to clear so Escape can still bubble to close a modal
    // when the field is already empty.
    const onKeyDown = (e) => {
        if (e.key === 'Escape' && value) {
            e.preventDefault();
            e.stopPropagation();
            clear();
            e.currentTarget.blur();
        }
    };

    useEffect(() => () => {
        if (timerRef.current) clearTimeout(timerRef.current);
    }, []);

    return (
        <div className="pos-react-search">
            <input
                ref={inputRef}
                type="search"
                className="pos-react-search__input"
                placeholder="Search products, SKU, or barcode…"
                value={value}
                onChange={onChange}
                onKeyDown={onKeyDown}
                aria-label="Search products"
            />
            {value && (
                <button
                    type="button"
                    className="pos-react-search__clear"
                    onClick={clear}
                    aria-label="Clear search"
                >
                    ✕
                </button>
            )}
        </div>
    );
}
