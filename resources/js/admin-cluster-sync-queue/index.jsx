import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-cluster-sync-queue.css';
import SyncQueueApp from './SyncQueueApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-cluster-sync-queue-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse sync queue payload.', error);
        return null;
    }
};

export const mountAdminClusterSyncQueue = (mountNode = document.getElementById('admin-cluster-sync-queue-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<SyncQueueApp initialPayload={readPayload()} />);
};
