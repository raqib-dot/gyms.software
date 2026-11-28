import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-mail-queue.css';
import MailQueueApp from './MailQueueApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-mail-queue-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse mail queue payload.', error);
        return null;
    }
};

export const mountAdminMailQueue = (mountNode = document.getElementById('admin-mail-queue-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MailQueueApp initialPayload={readPayload()} />);
};
