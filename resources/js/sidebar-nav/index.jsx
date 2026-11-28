import React, { Suspense, lazy, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    Building2,
    Calendar,
    CreditCard,
    Download,
    Globe,
    HeartPulse,
    LineChart,
    MonitorSmartphone,
    Send,
    Settings,
    ShoppingBag,
    Target,
    Users,
} from 'lucide-react';
import '../../css/sidebar-nav.css';

// Loaded on first click, so the sidebar bundle stays small.
const InviteGymDialog = lazy(() => import('./InviteGymDialog.jsx'));

// Menu items with an `action` open one of these instead of going to a page.
const ACTION_DIALOGS = {
    'invite-gym': InviteGymDialog,
};

const SECTION_ICONS = {
    target: Target,
    building: Building2,
    calendar: Calendar,
    'credit-card': CreditCard,
    'heart-pulse': HeartPulse,
    'shopping-bag': ShoppingBag,
    send: Send,
    'chart-line': LineChart,
    download: Download,
    globe: Globe,
    monitor: MonitorSmartphone,
    settings: Settings,
    users: Users,
};

const storage = {
    get(key) {
        try {
            return window.localStorage.getItem(key);
        } catch {
            return null;
        }
    },
    set(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch {
            /* private mode / blocked storage */
        }
    },
};

const readPayload = (propsId) => {
    const node = document.getElementById(propsId);
    if (!node?.textContent) {
        return [];
    }

    try {
        const parsed = JSON.parse(node.textContent);
        return Array.isArray(parsed) ? parsed : [];
    } catch (error) {
        console.error(`Unable to parse sidebar nav payload (#${propsId}).`, error);
        return [];
    }
};

// A section starts open if the user previously opened it, or (with no stored
// preference) if it contains the active route.
const initialOpen = (section, storagePrefix) => {
    const stored = storage.get(storagePrefix + section.key);
    if (stored === '1') {
        return true;
    }
    if (stored === '0') {
        return false;
    }
    return Boolean(section.hasActive);
};

function ItemIcon({ icon }) {
    const paths = Array.isArray(icon) ? icon : [icon];
    return (
        <svg fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            {paths.map((d, index) => (
                <path
                    key={index}
                    strokeLinecap="round"
                    strokeLinejoin="round"
                    strokeWidth="2"
                    d={d}
                />
            ))}
        </svg>
    );
}

function NavLink({ item, tabIndex }) {
    return (
        <a
            href={item.disabled ? undefined : item.href}
            target={item.newTab ? '_blank' : undefined}
            rel={item.newTab ? 'noopener' : undefined}
            className={[
                'asn-link',
                item.active ? 'is-active' : '',
                item.disabled ? 'is-disabled' : '',
            ].filter(Boolean).join(' ')}
            aria-disabled={item.disabled ? 'true' : undefined}
            aria-current={item.active ? 'page' : undefined}
            tabIndex={tabIndex}
            onClick={item.disabled ? (event) => event.preventDefault() : undefined}
        >
            <ItemIcon icon={item.icon} />
            <span>{item.label}</span>
            {item.badge ? (
                <span className="asn-badge" data-testid={item.badgeTestId || undefined}>
                    {item.badge}
                </span>
            ) : null}
        </a>
    );
}

function NavAction({ item, tabIndex }) {
    const [open, setOpen] = useState(false);
    const buttonRef = useRef(null);
    const Dialog = ACTION_DIALOGS[item.action.kind];

    if (!Dialog) {
        return null;
    }

    return (
        <>
            <button
                ref={buttonRef}
                type="button"
                className="asn-link asn-link-btn"
                aria-haspopup="dialog"
                tabIndex={tabIndex}
                onClick={() => setOpen(true)}
            >
                <ItemIcon icon={item.icon} />
                <span>{item.label}</span>
            </button>

            {open ? (
                <Suspense fallback={null}>
                    <Dialog
                        action={item.action}
                        onClose={() => {
                            setOpen(false);
                            buttonRef.current?.focus();
                        }}
                    />
                </Suspense>
            ) : null}
        </>
    );
}

// An item with `children` is a drawer inside the section — used for the
// settings pages an owner opens now and then, so the everyday ones stay short.
function NavGroup({ item, storagePrefix, sectionOpen }) {
    const storageKey = `${storagePrefix}sub-${item.key ?? item.label}`;
    const [open, setOpen] = useState(() => {
        const stored = storage.get(storageKey);
        if (stored === '1') {
            return true;
        }
        if (stored === '0') {
            return false;
        }
        return item.children.some((child) => child.active);
    });

    const bodyId = `asn-sub-${item.key ?? item.label}`;

    return (
        <div className="asn-group" data-open={open ? 'true' : 'false'}>
            <button
                type="button"
                className={`asn-link asn-group-btn${item.children.some((child) => child.active) ? ' has-active' : ''}`}
                aria-expanded={open ? 'true' : 'false'}
                aria-controls={bodyId}
                tabIndex={sectionOpen ? undefined : -1}
                onClick={() => {
                    setOpen((previous) => {
                        const next = !previous;
                        storage.set(storageKey, next ? '1' : '0');
                        return next;
                    });
                }}
            >
                <ItemIcon icon={item.icon} />
                <span>{item.label}</span>
                <svg className="asn-sub-chevron" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5l7 7-7 7" />
                </svg>
            </button>

            <div className="asn-sub" id={bodyId} hidden={!open}>
                {item.children.map((child) => (
                    <NavLink
                        key={child.href + child.label}
                        item={child}
                        tabIndex={sectionOpen && open ? undefined : -1}
                    />
                ))}
            </div>
        </div>
    );
}

function NavSection({ section, storagePrefix }) {
    const [open, setOpen] = useState(() => initialOpen(section, storagePrefix));
    const SectionIcon = SECTION_ICONS[section.icon] || Target;
    const bodyId = `asn-body-${section.key}`;

    const toggle = () => {
        setOpen((previous) => {
            const next = !previous;
            storage.set(storagePrefix + section.key, next ? '1' : '0');
            return next;
        });
    };

    return (
        <div
            className="asn-card"
            style={{ '--asn-accent': section.color }}
            data-open={open ? 'true' : 'false'}
            data-has-active={section.hasActive ? 'true' : 'false'}
        >
            <button
                type="button"
                className="asn-btn"
                onClick={toggle}
                aria-expanded={open ? 'true' : 'false'}
                aria-controls={bodyId}
            >
                <span className="asn-icon">
                    <SectionIcon strokeWidth={2} aria-hidden="true" />
                </span>
                <span className="asn-label">{section.label}</span>
                <svg className="asn-chevron" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5l7 7-7 7" />
                </svg>
            </button>

            <div className="asn-body-wrap">
                <div className="asn-body" id={bodyId} role="region" aria-hidden={open ? 'false' : 'true'}>
                    <div className="asn-body-inner">
                        {section.items.map((item) => (
                            Array.isArray(item.children) && item.children.length > 0 ? (
                                <NavGroup
                                    key={`${item.key ?? item.label}-group`}
                                    item={item}
                                    storagePrefix={storagePrefix}
                                    sectionOpen={open}
                                />
                            ) : item.action ? (
                                <NavAction
                                    key={`${item.action.kind}-${item.label}`}
                                    item={item}
                                    tabIndex={open ? undefined : -1}
                                />
                            ) : (
                                <NavLink
                                    key={item.href + item.label}
                                    item={item}
                                    tabIndex={open ? undefined : -1}
                                />
                            )
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}

function SidebarNav({ sections, storagePrefix, ariaLabel }) {
    return (
        <nav className="asn" aria-label={ariaLabel}>
            {sections.map((section) => (
                <NavSection key={section.key} section={section} storagePrefix={storagePrefix} />
            ))}
        </nav>
    );
}

// Builds the island's mount function: reads the server-rendered JSON payload
// and renders it into the root node, once.
export const createSidebarNavMount = ({ rootId, propsId, storagePrefix, ariaLabel }) => (
    (mountNode = document.getElementById(rootId)) => {
        if (!mountNode || mountNode.dataset.reactMounted === 'true') {
            return;
        }

        const sections = readPayload(propsId);
        if (sections.length === 0) {
            return;
        }

        mountNode.dataset.reactMounted = 'true';
        createRoot(mountNode).render(
            <SidebarNav sections={sections} storagePrefix={storagePrefix} ariaLabel={ariaLabel} />
        );
    }
);

export const autoMount = (mount) => {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => mount());
    } else {
        mount();
    }
};
