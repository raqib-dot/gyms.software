import React from 'react';
import { createRoot } from 'react-dom/client';
import HomePage from './HomePage';
import '../../css/marketing-home.css';
import '../../css/marketing-home-dark.css';

const root = document.getElementById('marketing-home-root');
const props = document.getElementById('marketing-home-props');

if (root && props) {
    try {
        const payload = JSON.parse(props.textContent);
        createRoot(root).render(<HomePage payload={payload} />);
    } catch (error) {
        // Keep the server-rendered content available if the payload cannot load.
        console.error('Unable to load the homepage.', error);
    }
}
