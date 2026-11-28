import React from 'react';
import { t } from '../marketing-i18n/translate';

// Uses the shared app.js listener and the homepage button stylesheet.
export default function RegistrationWaitlistButton({ className = '', children = 'Notify me when registration is open', ...props }) {
    return <button {...props} type="button" className={`registration-waitlist-button ${className}`.trim()} data-registration-waitlist aria-haspopup="dialog">
        <span>{t(children)}</span>
        <svg className="registration-waitlist-icon" width="19" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M4 12h16m-6-6 6 6-6 6" /></svg>
    </button>;
}
