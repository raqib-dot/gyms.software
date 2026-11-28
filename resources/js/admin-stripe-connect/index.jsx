import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-stripe-connect.css';
import StripeConnectApp from './StripeConnectApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-stripe-connect-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse Stripe partner overview payload.', error);
        return null;
    }
};

export const mountAdminStripeConnect = (mountNode = document.getElementById('admin-stripe-connect-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<StripeConnectApp initialPayload={readPayload()} />);
};
