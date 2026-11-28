import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/member-dashboard.css';
import '../../css/member-classes.css';
import MemberClassesApp from './MemberClassesApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-classes-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the member classes payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-classes-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberClassesApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
