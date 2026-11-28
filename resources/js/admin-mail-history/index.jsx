import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-mail-history.css';
import MailHistoryApp from './MailHistoryApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-mail-history-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse email history payload.', error);
        return null;
    }
};

export const mountAdminMailHistory = (mountNode = document.getElementById('admin-mail-history-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MailHistoryApp initialPayload={readPayload()} />);
};
