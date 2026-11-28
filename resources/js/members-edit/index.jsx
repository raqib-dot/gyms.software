import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/members-create.css';
import '../../css/members-edit.css';
import MemberEditApp from './MemberEditApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-edit-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the edit-member payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-edit-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberEditApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
