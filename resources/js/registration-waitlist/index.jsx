import React, { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import RegistrationWaitlistDialog from './RegistrationWaitlistDialog';
import '../../css/registration-waitlist.css';

// Set once the form has mounted, to open it again after it has been closed.
let reopen = null;
let mounted = false;

function RegistrationWaitlist({ waitlist }) {
    // The form mounts on its first use, so it starts open.
    const [open, setOpen] = useState(true);

    useEffect(() => {
        reopen = () => setOpen(true);

        return () => {
            reopen = null;
        };
    }, []);

    return <RegistrationWaitlistDialog open={open} onClose={() => setOpen(false)} waitlist={waitlist} />;
}

/**
 * Opens the "Notify me when registration is open" form. Its settings come
 * from the registration-waitlist-props script the server puts on the page.
 */
export function openRegistrationWaitlist() {
    if (reopen) {
        reopen();
        return;
    }

    const props = document.getElementById('registration-waitlist-props');

    if (mounted || !props) {
        return;
    }

    const waitlist = JSON.parse(props.textContent);
    const container = document.createElement('div');

    mounted = true;
    document.body.appendChild(container);
    createRoot(container).render(<RegistrationWaitlist waitlist={waitlist} />);
}
