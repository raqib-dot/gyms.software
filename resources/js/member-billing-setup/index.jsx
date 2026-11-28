import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/member-dashboard.css';
import '../../css/member-profile.css';
import '../../css/member-billing-setup.css';
import MemberBillingSetupApp from './MemberBillingSetupApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-billing-setup-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the billing setup payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-billing-setup-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberBillingSetupApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
