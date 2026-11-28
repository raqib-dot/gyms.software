import React, { useCallback, useEffect, useState } from 'react';
import ProductForm from './ProductForm';
import ProductList from './ProductList';

/**
 * The shop screens.
 *
 * One entry, two shapes: the list of what is for sale, and the form for one
 * product. The server says which one it sent.
 */
export default function PosProductsApp({ payload: initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [toast, setToast] = useState(null);

    const showToast = useCallback((tone, message) => {
        setToast({ tone, message, at: Date.now() });
    }, []);

    useEffect(() => {
        if (!toast) {
            return undefined;
        }

        const timer = setTimeout(() => setToast(null), 4000);

        return () => clearTimeout(timer);
    }, [toast]);

    if (!payload) {
        return (
            <div className="app-card">
                <h1 className="app-page-title">Products</h1>
                <p className="app-page-sub">This page could not be loaded. Reload and try again.</p>
            </div>
        );
    }

    return (
        <div className="pos-settings pos-products">
            {payload.mode === 'form' ? (
                <ProductForm payload={payload} onPayload={setPayload} onToast={showToast} />
            ) : (
                <ProductList payload={payload} onPayload={setPayload} onToast={showToast} />
            )}

            {toast && (
                <div className={`ps-toast ps-toast--${toast.tone}`} role="status" aria-live="polite">
                    {toast.message}
                </div>
            )}
        </div>
    );
}
