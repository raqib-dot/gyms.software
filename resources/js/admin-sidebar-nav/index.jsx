import { autoMount, createSidebarNavMount } from '../sidebar-nav/index.jsx';

export const mountAdminSidebarNav = createSidebarNavMount({
    rootId: 'admin-sidebar-nav-root',
    propsId: 'admin-sidebar-nav-props',
    storagePrefix: 'sb-sec-admin-',
    ariaLabel: 'Admin navigation',
});

autoMount(mountAdminSidebarNav);
