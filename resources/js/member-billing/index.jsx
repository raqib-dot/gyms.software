import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/member-dashboard.css';
import '../../css/member-billing.css';
import MemberBillingApp from './MemberBillingApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-billing-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the member billing payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-billing-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberBillingApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
