import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/pos-settings.css';
import '../../css/pos-products.css';
import PosProductsApp from './PosProductsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('pos-products-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the products payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('pos-products-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<PosProductsApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
