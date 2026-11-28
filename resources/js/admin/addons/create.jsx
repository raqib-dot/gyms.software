import React from 'react';
import { createRoot } from 'react-dom/client';
import AddonCreatePage from './pages/AddonCreatePage';
import '../../../css/admin-addons.css';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-addon-create-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse admin add-on create payload.', error);
        return {};
    }
};

const mountAdminAddonCreate = (mountNode = document.getElementById('admin-addon-create-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AddonCreatePage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminAddonCreate());
} else {
    mountAdminAddonCreate();
}
