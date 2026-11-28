import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-login-attempts.css';
import LoginAttemptsApp from './LoginAttemptsApp';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-login-attempts-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse login attempts payload.', error);
        return null;
    }
};

export const mountAdminLoginAttempts = (mountNode = document.getElementById('admin-login-attempts-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<LoginAttemptsApp initialPayload={readPayload()} />);
};
