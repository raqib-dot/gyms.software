import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-enquiries.css';
import EnquiriesApp from './EnquiriesApp';

const readPayload = () => {
    const node = document.getElementById('admin-enquiries-props');

    if (!node?.textContent) {
        return null;
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse enquiries payload.', error);
        return null;
    }
};

export const mountAdminEnquiries = (mountNode = document.getElementById('admin-enquiries-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<EnquiriesApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminEnquiries());
} else {
    mountAdminEnquiries();
}
