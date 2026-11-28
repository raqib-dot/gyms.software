import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/schedule-show.css';
import ScheduleShowApp from './ScheduleShowApp';

const readPayload = () => {
    const payloadNode = document.getElementById('schedule-show-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the session detail payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('schedule-show-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ScheduleShowApp initialPayload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
