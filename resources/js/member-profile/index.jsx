import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/member-dashboard.css';
import '../../css/member-profile.css';
import MemberProfileApp from './MemberProfileApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-profile-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the member profile payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-profile-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberProfileApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
