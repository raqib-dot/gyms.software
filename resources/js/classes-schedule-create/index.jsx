import React from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/classes-schedule-create.css';
import ScheduleCreateApp from './ScheduleCreateApp';

const readPayload = () => {
    const payloadNode = document.getElementById('schedule-create-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse the schedule-create payload.', error);
        return null;
    }
};

const mount = () => {
    const mountNode = document.getElementById('schedule-create-root');
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ScheduleCreateApp payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
