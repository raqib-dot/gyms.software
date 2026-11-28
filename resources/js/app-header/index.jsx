import React, { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toggleMobileSidebar } from '../sidebar-shell';

const MENU_SHADOW = 'rgba(19, 19, 22, 0.7) 0px 1px 5px -4px, rgba(34, 42, 53, 0.08) 0px 0px 0px 1px, rgba(34, 42, 53, 0.05) 0px 4px 8px 0px';

const readPayload = () => {
    const payloadNode = document.getElementById('app-header-props');
    if (!payloadNode?.textContent) {
        return null;
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse app header payload.', error);
        return null;
    }
};

const csrfToken = () =>
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

// Programmatic POST via a throwaway form so server-side redirects work
// the same as a native form submission.
const postForm = (action, fields) => {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = action;
    form.style.display = 'none';

    Object.entries({ _token: csrfToken(), ...fields }).forEach(([name, value]) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.appendChild(input);
    });

    document.body.appendChild(form);
    form.submit();
};

const parseGlobalSearchQuery = (rawQuery) => {
    const query = String(rawQuery || '').trim();
    if (query === '') {
        return { scope: 'default', query: '' };
    }

    const scopePrefixMatch = query.match(/^(members?|m|classes?|c|plans?|memberships?)\s*:\s*(.+)$/i);
    if (!scopePrefixMatch) {
        return { scope: 'default', query };
    }

    const scopeToken = scopePrefixMatch[1].toLowerCase();
    const scopedQuery = scopePrefixMatch[2].trim();
    if (scopedQuery === '') {
        return { scope: 'default', query };
    }

    if (scopeToken.startsWith('class') || scopeToken === 'c') {
        return { scope: 'classes', query: scopedQuery };
    }

    if (scopeToken.startsWith('plan') || scopeToken.startsWith('membership')) {
        return { scope: 'plans', query: scopedQuery };
    }

    return { scope: 'members', query: scopedQuery };
};

// Shared open/close state for the topbar dropdowns: closes on outside
// pointer-down and on Escape.
const useDropdown = () => {
    const [open, setOpen] = useState(false);
    const containerRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const onPointerDown = (event) => {
            if (containerRef.current && !containerRef.current.contains(event.target)) {
                setOpen(false);
            }
        };

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', onPointerDown);
        document.addEventListener('keydown', onKeyDown);

        return () => {
            document.removeEventListener('mousedown', onPointerDown);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [open]);

    return { open, setOpen, containerRef };
};

const CONTROL_CLASS = 'app-icon-btn app-topbar-control inline-flex items-center justify-center rounded-lg border border-neutral-200 bg-white p-2 text-neutral-700 transition hover:bg-neutral-50 dark:border-white/10 dark:bg-white/5 dark:text-neutral-200 dark:hover:bg-white/10';
const MENU_ITEM_CLASS = 'block px-4 py-2 text-sm text-neutral-700 transition hover:bg-neutral-100 dark:text-neutral-200 dark:hover:bg-white/5';

// Emoji flags don't render on Windows, so locale flags are drawn as tiny
// inline SVGs.
const FLAG_VIEWBOX = '0 0 24 16';

const LOCALE_FLAGS = {
    en: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#b22234" />
            {[1, 3, 5].map((i) => (
                <rect key={i} y={i * (16 / 7)} width="24" height={16 / 7} fill="#ffffff" />
            ))}
            <rect width="10" height={16 * (4 / 7)} fill="#3c3b6e" />
            {[2, 4, 6, 8].flatMap((x) => [1.6, 4.3, 7].map((y) => (
                <circle key={`${x}-${y}`} cx={x} cy={y} r="0.55" fill="#ffffff" />
            )))}
        </svg>
    ),
    es: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#aa151b" />
            <rect y="4" width="24" height="8" fill="#f1bf00" />
        </svg>
    ),
    pt_BR: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#009c3b" />
            <path d="M12 2 22 8 12 14 2 8Z" fill="#ffdf00" />
            <circle cx="12" cy="8" r="3.2" fill="#002776" />
        </svg>
    ),
    fr: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="8" height="16" fill="#002395" />
            <rect x="8" width="8" height="16" fill="#ffffff" />
            <rect x="16" width="8" height="16" fill="#ed2939" />
        </svg>
    ),
    de: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="5.33" fill="#000000" />
            <rect y="5.33" width="24" height="5.33" fill="#dd0000" />
            <rect y="10.66" width="24" height="5.34" fill="#ffce00" />
        </svg>
    ),
    it: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="8" height="16" fill="#009246" />
            <rect x="8" width="8" height="16" fill="#ffffff" />
            <rect x="16" width="8" height="16" fill="#ce2b37" />
        </svg>
    ),
    nl: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="5.33" fill="#ae1c28" />
            <rect y="5.33" width="24" height="5.33" fill="#ffffff" />
            <rect y="10.66" width="24" height="5.34" fill="#21468b" />
        </svg>
    ),
    ja: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#ffffff" />
            <circle cx="12" cy="8" r="4.5" fill="#bc002d" />
        </svg>
    ),
    ko: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#ffffff" />
            <circle cx="12" cy="8" r="4" fill="#cd2e3a" />
            <path d="M8 8a4 4 0 0 0 8 0 2 2 0 0 0-4 0 2 2 0 0 1-4 0Z" fill="#0047a0" />
        </svg>
    ),
    zh_CN: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#de2910" />
            <circle cx="5" cy="5" r="2.2" fill="#ffde00" />
            {[[9.5, 2], [11, 4], [11, 6.5], [9.5, 8.5]].map(([x, y]) => (
                <circle key={`${x}-${y}`} cx={x} cy={y} r="0.7" fill="#ffde00" />
            ))}
        </svg>
    ),
    zh_TW: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#fe0000" />
            <rect width="12" height="8" fill="#000095" />
            <circle cx="6" cy="4" r="2.2" fill="#ffffff" />
        </svg>
    ),
    hi: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="5.33" fill="#ff9933" />
            <rect y="5.33" width="24" height="5.33" fill="#ffffff" />
            <rect y="10.66" width="24" height="5.34" fill="#138808" />
            <circle cx="12" cy="8" r="1.8" fill="none" stroke="#000080" strokeWidth="0.6" />
        </svg>
    ),
    th: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#a51931" />
            <rect y="2.67" width="24" height="10.66" fill="#f4f5f8" />
            <rect y="5.33" width="24" height="5.34" fill="#2d2a4a" />
        </svg>
    ),
    vi: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#da251d" />
            <path d="M12 3.5 13.3 7.2 17.2 7.2 14 9.5 15.2 13.2 12 10.9 8.8 13.2 10 9.5 6.8 7.2 10.7 7.2Z" fill="#ffff00" />
        </svg>
    ),
    id: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="8" fill="#ce1126" />
            <rect y="8" width="24" height="8" fill="#ffffff" />
        </svg>
    ),
    ms: (
        <svg viewBox={FLAG_VIEWBOX} aria-hidden="true">
            <rect width="24" height="16" fill="#ffffff" />
            {[0, 2, 4, 6].map((i) => (
                <rect key={i} y={i * (16 / 7)} width="24" height={16 / 7} fill="#cc0001" />
            ))}
            <rect width="12" height={16 * (4 / 7)} fill="#010066" />
            <circle cx="5" cy="4.5" r="2.4" fill="#ffcc00" />
            <circle cx="5.9" cy="4.5" r="2" fill="#010066" />
        </svg>
    ),
};

function LocaleFlag({ code }) {
    const flag = LOCALE_FLAGS[code];
    if (!flag) {
        return (
            <svg viewBox={FLAG_VIEWBOX} aria-hidden="true" className="h-3 w-[18px]">
                <rect width="24" height="16" fill="#94a3b8" />
            </svg>
        );
    }

    return (
        <span className="inline-flex h-3 w-[18px] shrink-0 overflow-hidden rounded-[2px] ring-1 ring-black/10 dark:ring-white/20 [&>svg]:h-full [&>svg]:w-full">
            {flag}
        </span>
    );
}

function Chevron({ className = 'h-3.5 w-3.5' }) {
    return (
        <svg className={className} fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 9l-7 7-7-7" />
        </svg>
    );
}

function MenuPanel({ width = 'w-72', className = '', children }) {
    return (
        <div
            className={`app-topbar-menu absolute right-0 z-[var(--z-dropdown)] mt-2 ${width} overflow-hidden rounded-xl border border-neutral-200 bg-white py-1 dark:border-white/10 dark:bg-neutral-900/95 ${className}`}
            style={{ boxShadow: MENU_SHADOW }}
        >
            {children}
        </div>
    );
}

function GlobalSearch({ search, strings }) {
    const inputRef = useRef(null);
    const [isMac] = useState(() => /mac/i.test(navigator.platform || navigator.userAgent));

    useEffect(() => {
        const onKeyDown = (event) => {
            if (!(event.metaKey || event.ctrlKey) || event.key.toLowerCase() !== 'k') {
                return;
            }

            event.preventDefault();
            inputRef.current?.focus();
            inputRef.current?.select();
        };

        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, []);

    const onSubmit = (event) => {
        event.preventDefault();

        const rawQuery = inputRef.current?.value.trim() ?? '';
        if (rawQuery === '') {
            inputRef.current?.focus();
            return;
        }

        const parsed = parseGlobalSearchQuery(rawQuery);
        const searchTargets = {
            default: search.defaultUrl,
            members: search.membersUrl || search.defaultUrl,
            classes: search.classesUrl,
            plans: search.plansUrl,
        };
        const baseUrl = searchTargets[parsed.scope] || searchTargets.default;
        if (!baseUrl) {
            return;
        }

        const destination = new URL(baseUrl, window.location.origin);
        destination.searchParams.set('search', parsed.query);
        window.location.assign(destination.toString());
    };

    return (
        <form
            action={search.defaultUrl}
            method="GET"
            className="app-search app-topbar-search relative hidden min-w-0 flex-1 max-w-sm md:flex"
            onSubmit={onSubmit}
            role="search"
        >
            <svg className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-500 dark:text-neutral-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
            <input
                ref={inputRef}
                type="search"
                name="search"
                placeholder={search.placeholder}
                title={strings.searchHint}
                aria-label={strings.searchAction}
                className="app-topbar-search-input w-full rounded-lg border border-neutral-200 bg-white py-2 pl-10 pr-20 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-neutral-400 focus:outline-none focus:ring-2 focus:ring-neutral-400/20 dark:border-white/10 dark:bg-white/5 dark:text-neutral-100 dark:placeholder:text-neutral-500"
            />
            <span className="app-topbar-kbd pointer-events-none absolute right-2 top-1/2 hidden -translate-y-1/2 rounded-md border border-neutral-300 bg-white px-2 py-0.5 text-[11px] text-neutral-500 sm:inline-flex dark:border-white/10 dark:bg-black/40 dark:text-neutral-400">
                {isMac ? '⌘ K' : 'Ctrl / K'}
            </span>
        </form>
    );
}

function LanguageSwitcher({ locale, strings }) {
    const { open, setOpen, containerRef } = useDropdown();

    if (!locale.options.length) {
        return null;
    }

    const current = locale.options.find((option) => option.code === locale.current) ?? locale.options[0];

    const selectLocale = (code) => {
        setOpen(false);
        if (code === locale.current) {
            return;
        }

        postForm(locale.updateUrl, { locale: code, redirect_to: locale.redirectTo });
    };

    return (
        <div className="relative" ref={containerRef}>
            <button
                type="button"
                className="app-topbar-lang inline-flex min-h-10 items-center gap-2 whitespace-nowrap rounded-lg border border-neutral-200 bg-white px-3 text-xs font-semibold text-neutral-700 transition hover:bg-neutral-50 dark:border-white/10 dark:bg-white/5 dark:text-neutral-200 dark:hover:bg-white/10"
                onClick={() => setOpen((previous) => !previous)}
                aria-label={strings.language}
                aria-haspopup="listbox"
                aria-expanded={open}
            >
                <LocaleFlag code={current.code} />
                <span className="hidden lg:inline">{current.label}</span>
                <Chevron className="h-3 w-3 text-neutral-500 dark:text-neutral-400" />
            </button>

            {open && (
                <MenuPanel width="w-56">
                    {locale.options.map((option) => (
                        <button
                            key={option.code}
                            type="button"
                            className={`${MENU_ITEM_CLASS} flex w-full items-center gap-2.5 text-left ${option.code === locale.current ? 'font-semibold' : ''}`}
                            onClick={() => selectLocale(option.code)}
                            aria-current={option.code === locale.current ? 'true' : undefined}
                        >
                            <LocaleFlag code={option.code} />
                            <span className="flex-1">{option.label}</span>
                            {option.code === locale.current && (
                                <svg className="h-4 w-4 text-primary-600 dark:text-primary-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M5 13l4 4L19 7" />
                                </svg>
                            )}
                        </button>
                    ))}
                </MenuPanel>
            )}
        </div>
    );
}

function ThemeToggle({ strings }) {
    return (
        <button
            type="button"
            className={CONTROL_CLASS}
            onClick={() => window.ThemeManager?.toggle()}
            aria-label={strings.ariaToggleTheme}
        >
            <svg className="hidden h-5 w-5 dark:block" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z" />
            </svg>
            <svg className="block h-5 w-5 dark:hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z" />
            </svg>
        </button>
    );
}

function NotificationsMenu({ notifications, strings }) {
    const { open, setOpen, containerRef } = useDropdown();

    return (
        <div className="relative" ref={containerRef}>
            <button
                type="button"
                className={`${CONTROL_CLASS} relative`}
                onClick={() => setOpen((previous) => !previous)}
                aria-label={strings.notificationsTitle}
                aria-haspopup="true"
                aria-expanded={open}
            >
                <svg className="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                </svg>
                {notifications.count > 0 && (
                    <span className="absolute -right-1 -top-1 inline-flex min-w-[18px] items-center justify-center rounded-full bg-error-500 px-1 text-[11px] font-semibold leading-[18px] text-white">
                        {notifications.countLabel}
                    </span>
                )}
            </button>

            {open && (
                <MenuPanel>
                    <div className="border-b border-neutral-200 px-4 py-3 dark:border-white/10">
                        <p className="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{strings.notificationsTitle}</p>
                        <p className="text-xs text-neutral-500 dark:text-neutral-400">{notifications.subtitle}</p>
                    </div>
                    {notifications.links.map((link) => (
                        <a key={link.href + link.label} href={link.href} className={MENU_ITEM_CLASS}>
                            {link.label}
                        </a>
                    ))}
                </MenuPanel>
            )}
        </div>
    );
}

function QuickAddMenu({ items, strings }) {
    const { open, setOpen, containerRef } = useDropdown();

    if (!items.length) {
        return null;
    }

    const fireEvent = (eventName) => {
        setOpen(false);
        window.dispatchEvent(new CustomEvent(eventName));
    };

    return (
        <div className="relative" ref={containerRef}>
            <button
                type="button"
                className="app-topbar-quick-add inline-flex items-center gap-2 whitespace-nowrap rounded-lg bg-primary-600 px-3 py-2 text-sm font-semibold text-white transition hover:bg-primary-700 active:bg-primary-800"
                style={{ boxShadow: 'rgba(255,255,255,0.15) 0px 2px 0px inset, rgba(34,42,53,0.08) 0px 0px 0px 1px' }}
                onClick={() => setOpen((previous) => !previous)}
                aria-label={strings.quickAddLabel}
                aria-haspopup="true"
                aria-expanded={open}
            >
                <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 4v16m8-8H4" />
                </svg>
                <span className="hidden lg:inline">{strings.quickAddLabel}</span>
            </button>

            {open && (
                <MenuPanel>
                    {items.map((item) => (
                        item.type === 'event' ? (
                            <button
                                key={item.label}
                                type="button"
                                className={`${MENU_ITEM_CLASS} w-full text-left`}
                                onClick={() => fireEvent(item.event)}
                            >
                                {item.label}
                            </button>
                        ) : (
                            <a key={item.href + item.label} href={item.href} className={MENU_ITEM_CLASS}>
                                {item.label}
                            </a>
                        )
                    ))}
                </MenuPanel>
            )}
        </div>
    );
}

function UserMenu({ user, strings }) {
    const { open, setOpen, containerRef } = useDropdown();

    return (
        <div className="relative" ref={containerRef}>
            <button
                type="button"
                className="app-topbar-user inline-flex items-center gap-2 rounded-lg border border-neutral-200 bg-white p-1.5 pr-2 text-left text-neutral-900 transition hover:bg-neutral-50 dark:border-white/10 dark:bg-white/5 dark:text-neutral-100 dark:hover:bg-white/10"
                onClick={() => setOpen((previous) => !previous)}
                aria-haspopup="true"
                aria-expanded={open}
            >
                <div className="app-avatar app-topbar-avatar flex h-9 w-9 items-center justify-center rounded-full bg-neutral-100 text-sm font-semibold text-neutral-800 ring-1 ring-neutral-300 dark:bg-neutral-700 dark:text-neutral-200 dark:ring-neutral-600">
                    {user.initials}
                </div>
                <div className="hidden whitespace-nowrap lg:block">
                    <p className="text-sm font-semibold leading-tight">{user.displayName}</p>
                    <p className="flex items-center gap-1 text-[11px] text-neutral-500 dark:text-neutral-400">
                        {user.roleLabel}
                        <Chevron className="h-3 w-3 shrink-0" />
                    </p>
                </div>
            </button>

            {open && (
                <MenuPanel width="w-56" className="app-topbar-user-menu">
                    <a href={user.profileUrl} className={MENU_ITEM_CLASS}>{strings.myProfile}</a>
                    {user.settingsUrl && (
                        <a href={user.settingsUrl} className={MENU_ITEM_CLASS}>{strings.settings}</a>
                    )}
                    <div className="border-t border-neutral-200 dark:border-white/10">
                        <button
                            type="button"
                            className="block w-full px-4 py-2 text-left text-sm text-error-500 transition hover:bg-error-50 dark:text-error-400 dark:hover:bg-error-900/20"
                            onClick={() => postForm(user.logoutUrl, {})}
                        >
                            {strings.signOut}
                        </button>
                    </div>
                </MenuPanel>
            )}
        </div>
    );
}

function AppHeader({ payload }) {
    const { user, search, notifications, quickAddItems, locale, strings } = payload;

    return (
        <>
            <div className="flex min-w-0 flex-1 items-center gap-2 sm:gap-3">
                <button
                    type="button"
                    id="mobile-menu-toggle"
                    className={`${CONTROL_CLASS} lg:hidden`}
                    onClick={toggleMobileSidebar}
                    aria-label={strings.ariaToggleNavigation}
                >
                    <svg className="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 6h16M4 12h16M4 18h16" />
                    </svg>
                </button>

                <GlobalSearch search={search} strings={strings} />
            </div>

            <div className="app-topbar-actions flex shrink-0 items-center gap-2 sm:gap-3">
                <LanguageSwitcher locale={locale} strings={strings} />
                <ThemeToggle strings={strings} />
                <NotificationsMenu notifications={notifications} strings={strings} />
                <QuickAddMenu items={quickAddItems} strings={strings} />
                <UserMenu user={user} strings={strings} />
            </div>
        </>
    );
}

export const mountAppHeader = (mountNode = document.getElementById('app-header-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    const payload = readPayload();
    if (!payload) {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AppHeader payload={payload} />);
};
