import React, { useEffect, useRef, useState } from 'react';
import { LogOut, Shield, UserCircle } from 'lucide-react';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const signOut = () => {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = '/logout';

    const token = document.createElement('input');
    token.type = 'hidden';
    token.name = '_token';
    token.value = csrfToken();
    form.appendChild(token);

    document.body.appendChild(form);
    form.submit();
};

export default function ProfileDropdown({ user = {} }) {
    const [isOpen, setIsOpen] = useState(false);
    const rootRef = useRef(null);

    useEffect(() => {
        const onPointerDown = (event) => {
            if (!rootRef.current?.contains(event.target)) {
                setIsOpen(false);
            }
        };

        document.addEventListener('pointerdown', onPointerDown);

        return () => document.removeEventListener('pointerdown', onPointerDown);
    }, []);

    return (
        <div className="ad-menu-root" ref={rootRef}>
            <button
                type="button"
                className="ad-profile-button"
                onClick={() => setIsOpen((open) => !open)}
                aria-expanded={isOpen}
                aria-haspopup="menu"
            >
                <span>{user.initials ?? 'SA'}</span>
                <strong>{user.name ?? 'Software Admin'}</strong>
            </button>
            {isOpen && (
                <div className="ad-dropdown ad-profile-menu" role="menu">
                    <a className="ad-menu-item" role="menuitem" href="/profile">
                        <UserCircle size={16} aria-hidden="true" />
                        <span>Profile</span>
                    </a>
                    <a className="ad-menu-item" role="menuitem" href="/profile">
                        <UserCircle size={16} aria-hidden="true" />
                        <span>Account Settings</span>
                    </a>
                    <a className="ad-menu-item" role="menuitem" href="/profile#security">
                        <Shield size={16} aria-hidden="true" />
                        <span>Security</span>
                    </a>
                    <button type="button" className="ad-menu-item is-danger" role="menuitem" onClick={signOut}>
                        <LogOut size={16} aria-hidden="true" />
                        <span>Sign out</span>
                    </button>
                </div>
            )}
        </div>
    );
}
