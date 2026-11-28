import { autoMount, createSidebarNavMount } from '../sidebar-nav/index.jsx';

// The storage prefix matches the keys the previous Alpine markup wrote, so a
// gym owner's collapsed/expanded sections survive the migration.
export const mountOwnerSidebarNav = createSidebarNavMount({
    rootId: 'owner-sidebar-nav-root',
    propsId: 'owner-sidebar-nav-props',
    storagePrefix: 'sb-sec-owner-',
    ariaLabel: 'Gym navigation',
});

autoMount(mountOwnerSidebarNav);
