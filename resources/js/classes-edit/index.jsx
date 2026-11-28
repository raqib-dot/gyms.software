import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/classes-create.css';
import '../../css/classes-edit.css';
import ClassEditApp from './ClassEditApp';

const readPayload = () => {
    const payloadNode = document.getElementById('class-edit-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the edit-class payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('class-edit-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ClassEditApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
