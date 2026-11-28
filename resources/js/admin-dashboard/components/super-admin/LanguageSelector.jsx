import React, { useEffect, useRef, useState } from 'react';
import { Languages } from 'lucide-react';

const submitLocaleChange = (localeUpdateUrl, code) => {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = localeUpdateUrl;

    const fields = {
        _token: token,
        locale: code,
        redirect_to: `${window.location.pathname}${window.location.search}`,
    };

    Object.entries(fields).forEach(([name, value]) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.appendChild(input);
    });

    document.body.appendChild(form);
    form.submit();
};

export default function LanguageSelector({ locale = 'en', languages = [], localeUpdateUrl = '/locale' }) {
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

    const options = languages.length > 0 ? languages : [{ code: 'en', label: 'English' }];

    return (
        <div className="ad-menu-root" ref={rootRef}>
            <button
                type="button"
                className="ad-shell-button"
                onClick={() => setIsOpen((open) => !open)}
                aria-expanded={isOpen}
                aria-haspopup="menu"
            >
                <Languages size={16} aria-hidden="true" />
                {String(locale).slice(0, 2).toUpperCase()}
            </button>
            {isOpen && (
                <div className="ad-dropdown ad-language-menu" role="menu">
                    {options.map((language) => {
                        const isSelected = language.code === locale;

                        return (
                            <button
                                key={language.code}
                                type="button"
                                className={`ad-menu-item${isSelected ? ' is-selected' : ''}`}
                                role="menuitemradio"
                                aria-checked={isSelected}
                                onClick={() => {
                                    setIsOpen(false);
                                    if (!isSelected) {
                                        submitLocaleChange(localeUpdateUrl, language.code);
                                    }
                                }}
                            >
                                <span>{language.label}</span>
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
