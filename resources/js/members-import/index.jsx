import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/members-import.css';
import MemberImportApp from './MemberImportApp';

const readPayload = () => {
    const payloadNode = document.getElementById('member-import-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the import-members payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('member-import-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MemberImportApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
