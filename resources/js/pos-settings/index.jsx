import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/pos-settings.css';
import PosSettingsApp from './PosSettingsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('pos-settings-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the till settings payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('pos-settings-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<PosSettingsApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
