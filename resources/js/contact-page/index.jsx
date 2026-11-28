import React from 'react';
import { createRoot } from 'react-dom/client';
import ContactPage from './ContactPage';

const readPayload = () => {
    const node = document.getElementById('contact-page-props');

    if (!node?.textContent) {
        return null;
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse contact page payload.', error);
        return null;
    }
};

export const mountContactPage = (mountNode = document.getElementById('contact-page-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    const payload = readPayload();

    if (!payload) {
        // Leave the server-rendered noscript form as the only thing on screen
        // rather than replacing it with an empty React tree.
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ContactPage payload={payload} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountContactPage());
} else {
    mountContactPage();
}
