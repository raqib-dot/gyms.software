import React, { useLayoutEffect } from 'react';
import { createRoot } from 'react-dom/client';

function ReadyPage({ payload, Page, root, fallback }) {
    useLayoutEffect(() => {
        // Retain the fallback node for recovery without duplicating content/IDs in the DOM.
        fallback.remove();
        root.hidden = false;
        // The shared feature cards also work when this URL opens at an anchor.
        const target = document.getElementById(window.location.hash.slice(1));
        if (target && root.contains(target)) target.scrollIntoView();
    }, []);

    return <Page payload={payload} />;
}

export default function mountSolutionPage(key, Page) {
    const root = document.getElementById(`marketing-${key}-root`);
    const fallback = document.getElementById(`marketing-${key}-fallback`);
    const props = document.getElementById(`marketing-${key}-props`);
    if (!root || !fallback || !props) return;
    const restoreFallback = (error) => {
        root.hidden = true;
        root.after(fallback);
        fallback.hidden = false;
        console.error('Unable to load the solutions page.', error);
    };
    try {
        const payload = JSON.parse(props.textContent);
        createRoot(root, { onUncaughtError: restoreFallback }).render(<ReadyPage payload={payload} Page={Page} root={root} fallback={fallback} />);
    } catch (error) {
        restoreFallback(error);
    }
}
