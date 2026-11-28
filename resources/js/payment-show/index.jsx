import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/payment-show.css';
import PaymentShowApp from './PaymentShowApp';

const readPayload = () => {
    const payloadNode = document.getElementById('payment-show-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the payment detail payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('payment-show-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<PaymentShowApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
