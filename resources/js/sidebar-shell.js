const SIDEBAR_COLLAPSED_STORAGE_KEY = 'dashboard.sidebar.collapsed';
const DESKTOP_MEDIA_QUERY = '(min-width: 1024px)';

let initialized = false;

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
            // Ignore storage write failures (private mode, blocked storage, etc.)
        }
    },
    remove(key) {
        try {
            window.localStorage.removeItem(key);
        } catch {
            // Ignore storage write failures (private mode, blocked storage, etc.)
        }
    },
};

const hideOverlay = (overlay) => {
    if (!overlay) {
        return;
    }

    overlay.classList.add('hidden');
    overlay.style.display = 'none';
};

const showOverlay = (overlay) => {
    if (!overlay) {
        return;
    }

    overlay.classList.remove('hidden');
    overlay.style.display = '';
};

const setMobileSidebarOpen = (sidebar, overlay, isOpen) => {
    if (!sidebar) {
        return;
    }

    sidebar.classList.toggle('-translate-x-full', !isOpen);
    sidebar.style.translate = isOpen ? '0 0' : '-100% 0';
    sidebar.style.transform = isOpen ? 'translateX(0)' : 'translateX(-100%)';

    if (!overlay) {
        return;
    }

    if (isOpen) {
        showOverlay(overlay);
        return;
    }

    hideOverlay(overlay);
};

const forceDesktopSidebarOpen = (root, sidebar) => {
    if (!root || !sidebar) {
        return;
    }

    root.classList.add('sidebar-force-open');
    root.classList.remove('sidebar-collapsed');
    storage.remove(SIDEBAR_COLLAPSED_STORAGE_KEY);

    // Keep desktop navigation visible even when stale utility CSS or legacy state classes are cached.
    sidebar.classList.remove('-translate-x-full');
    sidebar.style.translate = '0 0';
    sidebar.style.transform = 'translateX(0)';
    sidebar.style.visibility = 'visible';
    sidebar.style.opacity = '1';
};

// Used by the React header's hamburger button; elements are resolved at call
// time because the header mounts after initSidebarShell has run.
export const toggleMobileSidebar = () => {
    const sidebar = document.getElementById('sidebar');
    if (!sidebar || window.matchMedia(DESKTOP_MEDIA_QUERY).matches) {
        return;
    }

    const overlay = document.getElementById('sidebar-overlay');
    const shouldOpen = sidebar.classList.contains('-translate-x-full');
    setMobileSidebarOpen(sidebar, overlay, shouldOpen);
};

export const initSidebarShell = () => {
    if (initialized || typeof window === 'undefined' || typeof document === 'undefined') {
        return;
    }

    const mobileMenuToggle = document.getElementById('mobile-menu-toggle');
    const sidebarCollapseToggle = document.getElementById('sidebar-collapse-toggle');
    const sidebar = document.getElementById('sidebar');
    const sidebarOverlay = document.getElementById('sidebar-overlay');

    if (!sidebar) {
        return;
    }

    initialized = true;

    const desktopMq = window.matchMedia(DESKTOP_MEDIA_QUERY);
    const root = document.documentElement;
    storage.remove(SIDEBAR_COLLAPSED_STORAGE_KEY);

    const syncSidebarMode = () => {
        if (desktopMq.matches) {
            hideOverlay(sidebarOverlay);
            forceDesktopSidebarOpen(root, sidebar);
            return;
        }

        root.classList.remove('sidebar-force-open');
        root.classList.remove('sidebar-collapsed');
        setMobileSidebarOpen(sidebar, sidebarOverlay, false);
    };

    if (sidebarCollapseToggle) {
        sidebarCollapseToggle.setAttribute('aria-hidden', 'true');
        sidebarCollapseToggle.tabIndex = -1;
        sidebarCollapseToggle.style.display = 'none';
    }

    syncSidebarMode();

    if (desktopMq.addEventListener) {
        desktopMq.addEventListener('change', syncSidebarMode);
    } else if (desktopMq.addListener) {
        desktopMq.addListener(syncSidebarMode);
    }

    if (mobileMenuToggle) {
        mobileMenuToggle.addEventListener('click', () => {
            if (desktopMq.matches) {
                return;
            }

            const shouldOpen = sidebar.classList.contains('-translate-x-full');
            setMobileSidebarOpen(sidebar, sidebarOverlay, shouldOpen);
        });
    }

    if (sidebarOverlay) {
        sidebarOverlay.addEventListener('click', () => {
            setMobileSidebarOpen(sidebar, sidebarOverlay, false);
        });
    }
};
