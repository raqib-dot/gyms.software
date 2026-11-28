import './bootstrap';
import './webauthn-helper';
import './theme';
import './inline-actions';
import './kiosk-qr';
import './kiosk-sounds';
import './settings/website-media-studio';
import { initSidebarShell } from './sidebar-shell';

// type="module" scripts are always deferred, so the DOM is fully parsed when
// app.js executes. Start fetching the kiosk chunk immediately on kiosk pages so
// the network request runs in parallel with the synchronous setup below.
const _kioskModulePromise = document.getElementById('kiosk-react-root')
    ? import('./kiosk/index.tsx')
    : null;

const initMarketingMotion = () => {
    const body = document.body;
    const hasMarketingRoot = Boolean(
        (body && body.dataset.marketing === 'true') ||
        document.querySelector('[data-marketing-page="true"]')
    );

    if (!hasMarketingRoot) {
        return;
    }

    const revealElements = Array.from(document.querySelectorAll('[data-reveal]'));
    if (revealElements.length > 0) {
        if ('IntersectionObserver' in window) {
            const revealObserver = new IntersectionObserver((entries, observer) => {
                entries.forEach((entry) => {
                    if (!entry.isIntersecting) {
                        return;
                    }

                    entry.target.classList.add('is-visible');
                    observer.unobserve(entry.target);
                });
            }, { threshold: 0.16, rootMargin: '0px 0px -12% 0px' });

            revealElements.forEach((el) => revealObserver.observe(el));
        } else {
            revealElements.forEach((el) => el.classList.add('is-visible'));
        }
    }

    const spotlightTargets = Array.from(document.querySelectorAll('.card, .plan-card, .value-card, .faq-item'));
    spotlightTargets.forEach((target) => {
        target.setAttribute('data-spotlight', 'true');

        target.addEventListener('pointermove', (event) => {
            const rect = target.getBoundingClientRect();
            const x = event.clientX - rect.left;
            const y = event.clientY - rect.top;

            target.style.setProperty('--spotlight-x', `${x}px`);
            target.style.setProperty('--spotlight-y', `${y}px`);
        });
    });
};

const initMarketingLightbox = () => {
    const body = document.body;
    const hasMarketingRoot = Boolean(
        (body && body.dataset.marketing === 'true') ||
        document.querySelector('[data-marketing-page="true"]')
    );

    if (!hasMarketingRoot || !body) {
        return;
    }

    const triggers = Array.from(document.querySelectorAll('.mk-lightbox-trigger'));
    if (triggers.length === 0 || document.querySelector('[data-marketing-lightbox-root="1"]')) {
        return;
    }

    const lightboxRoot = document.createElement('div');
    lightboxRoot.className = 'mk-lightbox';
    lightboxRoot.hidden = true;
    lightboxRoot.dataset.marketingLightboxRoot = '1';
    lightboxRoot.setAttribute('aria-hidden', 'true');
    lightboxRoot.innerHTML = `
        <div class="mk-lightbox-panel" role="dialog" aria-modal="true" aria-label="Screenshot preview">
            <img class="mk-lightbox-image" alt="">
            <div class="mk-lightbox-meta">
                <p class="mk-lightbox-caption"></p>
                <button type="button" class="mk-lightbox-close" aria-label="Close preview">Close</button>
            </div>
        </div>
    `;

    body.appendChild(lightboxRoot);

    const panel = lightboxRoot.querySelector('.mk-lightbox-panel');
    const image = lightboxRoot.querySelector('.mk-lightbox-image');
    const caption = lightboxRoot.querySelector('.mk-lightbox-caption');
    const closeButton = lightboxRoot.querySelector('.mk-lightbox-close');

    if (
        !(panel instanceof HTMLElement) ||
        !(image instanceof HTMLImageElement) ||
        !(caption instanceof HTMLElement) ||
        !(closeButton instanceof HTMLButtonElement)
    ) {
        return;
    }

    let activeTrigger = null;

    const closeLightbox = () => {
        if (lightboxRoot.hidden) {
            return;
        }

        lightboxRoot.hidden = true;
        lightboxRoot.setAttribute('aria-hidden', 'true');
        body.classList.remove('mk-lightbox-open');
        image.removeAttribute('src');
        image.alt = '';
        caption.textContent = '';

        if (activeTrigger instanceof HTMLElement) {
            activeTrigger.focus();
        }
    };

    const openLightbox = (trigger) => {
        if (!(trigger instanceof HTMLElement)) {
            return;
        }

        const imageSource = trigger.dataset.lightboxImage || trigger.getAttribute('src') || '';
        if (imageSource === '') {
            return;
        }

        image.src = imageSource;
        image.alt = trigger.dataset.lightboxAlt || trigger.getAttribute('alt') || 'Screenshot preview';
        caption.textContent = trigger.dataset.lightboxCaption || '';

        activeTrigger = trigger;
        lightboxRoot.hidden = false;
        lightboxRoot.setAttribute('aria-hidden', 'false');
        body.classList.add('mk-lightbox-open');
        closeButton.focus();
    };

    triggers.forEach((trigger) => {
        if (!(trigger instanceof HTMLElement)) {
            return;
        }

        trigger.addEventListener('click', () => openLightbox(trigger));
        trigger.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' && event.key !== ' ') {
                return;
            }

            event.preventDefault();
            openLightbox(trigger);
        });
    });

    closeButton.addEventListener('click', closeLightbox);

    lightboxRoot.addEventListener('click', (event) => {
        if (event.target === lightboxRoot) {
            closeLightbox();
        }
    });

    panel.addEventListener('click', (event) => event.stopPropagation());

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeLightbox();
        }
    });
};

// Every button marked data-registration-waitlist opens the "Notify me when
// registration is open" form. The form downloads on first use, so a page where
// nobody opens it never loads it. The buttons Blade renders are links to the
// contact page, which is where they go without JavaScript.
const initRegistrationWaitlist = () => {
    if (!document.getElementById('registration-waitlist-props')) {
        return;
    }

    let formModule = null;
    const loadForm = () => {
        if (!formModule) {
            formModule = import('./registration-waitlist/index.jsx').catch((error) => {
                formModule = null;
                throw error;
            });
        }

        return formModule;
    };

    const openForm = (trigger = null) => loadForm()
        .then(({ openRegistrationWaitlist }) => openRegistrationWaitlist())
        .catch((error) => {
            console.error('Unable to open the registration waitlist form.', error);

            if (trigger instanceof HTMLAnchorElement) {
                window.location.assign(trigger.href);
            }
        });

    const triggerFor = (event) => (event.target instanceof Element
        ? event.target.closest('[data-registration-waitlist]')
        : null);

    // Start the download when the pointer or keyboard focus reaches a button,
    // so the form is usually ready by the time of the click.
    const preload = (event) => {
        if (triggerFor(event)) {
            loadForm().catch(() => {});
        }
    };

    document.addEventListener('pointerover', preload, { passive: true });
    document.addEventListener('focusin', preload);

    document.addEventListener('click', (event) => {
        const trigger = triggerFor(event);

        if (!trigger || event.defaultPrevented) {
            return;
        }

        // A modified click on one of the links still opens the contact page in a new tab.
        if (trigger instanceof HTMLAnchorElement && (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)) {
            return;
        }

        event.preventDefault();
        void openForm(trigger);
    });

    // A link ending in #registration-waitlist opens the form, whether it loads
    // the page or only changes the hash. Existing bookmarked links still work.
    const openFromHash = () => {
        if (window.location.hash === '#registration-waitlist') {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
            void openForm();
        }
    };

    openFromHash();
    window.addEventListener('hashchange', openFromHash);
};

const initTenantWebsiteNav = () => {
    const nav = document.querySelector('[data-public-nav="tenant-website"]');
    if (!(nav instanceof HTMLElement)) {
        return;
    }

    let ticking = false;

    const syncState = () => {
        nav.dataset.scrolled = window.scrollY > 8 ? 'true' : 'false';
    };

    syncState();

    window.addEventListener('scroll', () => {
        if (ticking) {
            return;
        }

        ticking = true;
        window.requestAnimationFrame(() => {
            syncState();
            ticking = false;
        });
    }, { passive: true });
};

const initCommandPaletteShortcut = () => {
    const searchInput = document.querySelector('[data-global-search-input]');
    if (!(searchInput instanceof HTMLInputElement)) {
        return;
    }

    window.addEventListener('keydown', (event) => {
        const isModifier = event.metaKey || event.ctrlKey;
        const isK = event.key.toLowerCase() === 'k';

        if (!isModifier || !isK) {
            return;
        }

        event.preventDefault();
        searchInput.focus();
        searchInput.select();
    });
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

const initGlobalHeaderSearch = () => {
    const searchForm = document.querySelector('[data-global-search-form]');
    const searchInput = document.querySelector('[data-global-search-input]');

    if (!(searchForm instanceof HTMLFormElement) || !(searchInput instanceof HTMLInputElement)) {
        return;
    }

    if (searchForm.dataset.globalSearchBound === '1') {
        return;
    }

    searchForm.dataset.globalSearchBound = '1';

    const searchTargets = {
        default: searchForm.dataset.searchDefaultUrl || searchForm.action || window.location.pathname,
        members: searchForm.dataset.searchMembersUrl || searchForm.dataset.searchDefaultUrl || searchForm.action,
        classes: searchForm.dataset.searchClassesUrl || '',
        plans: searchForm.dataset.searchPlansUrl || '',
    };

    searchForm.addEventListener('submit', (event) => {
        event.preventDefault();

        const rawQuery = searchInput.value.trim();
        if (rawQuery === '') {
            searchInput.focus();
            return;
        }

        const parsedQuery = parseGlobalSearchQuery(rawQuery);
        const baseUrl = searchTargets[parsedQuery.scope] || searchTargets.default;
        if (!baseUrl) {
            return;
        }

        const destination = new URL(baseUrl, window.location.origin);
        destination.searchParams.set('search', parsedQuery.query);
        window.location.assign(destination.toString());
    });
};

const initModernDashboard = async () => {
    const mountNode = document.getElementById('modern-dashboard-root');
    if (!mountNode) {
        return;
    }

    const { mountModernDashboard } = await import('./dashboard-modern.jsx');
    mountModernDashboard(mountNode);
};

const initMonitoringStation = async () => {
    const mountNode = document.getElementById('monitoring-station-root');
    if (!mountNode) return;
    const { mountMonitoringStation } = await import('./monitoring-station/index.jsx');
    mountMonitoringStation(mountNode);
};

const initReachMailWorkspace = async () => {
    const mountNode = document.getElementById('reach-mail-root');
    if (!mountNode) {
        return;
    }

    const { mountReachMailWorkspace } = await import('./reach-mail/index.tsx');
    mountReachMailWorkspace(mountNode);
};

const initAppHeader = async () => {
    const mountNode = document.getElementById('app-header-root');
    if (!mountNode) {
        return;
    }

    const { mountAppHeader } = await import('./app-header/index.jsx');
    mountAppHeader(mountNode);
};

const initAdminSidebarNav = async () => {
    const mountNode = document.getElementById('admin-sidebar-nav-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminSidebarNav } = await import('./admin-sidebar-nav/index.jsx');
    mountAdminSidebarNav(mountNode);
};

const initOwnerSidebarNav = async () => {
    const mountNode = document.getElementById('owner-sidebar-nav-root');
    if (!mountNode) {
        return;
    }

    const { mountOwnerSidebarNav } = await import('./owner-sidebar-nav/index.jsx');
    mountOwnerSidebarNav(mountNode);
};

const initAdminDashboard = async () => {
    const mountNode = document.getElementById('admin-dashboard-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminDashboard } = await import('./admin-dashboard/index.jsx');
    mountAdminDashboard();
};

const initAdminSupportCentre = async () => {
    const mountNode = document.getElementById('admin-support-centre-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminSupportCentre } = await import('./admin-support-centre/index.jsx');
    mountAdminSupportCentre();
};

const initAdminEnquiries = async () => {
    const mountNode = document.getElementById('admin-enquiries-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminEnquiries } = await import('./admin-enquiries/index.jsx');
    mountAdminEnquiries(mountNode);
};

const initContactPage = async () => {
    const mountNode = document.getElementById('contact-page-root');
    if (!mountNode) {
        return;
    }

    const { mountContactPage } = await import('./contact-page/index.jsx');
    mountContactPage(mountNode);
};

const initAdminGyms = async () => {
    const mountNode = document.getElementById('admin-gyms-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminGyms } = await import('./admin-gyms/index.jsx');
    mountAdminGyms(mountNode);
};

const initAdminNewGyms = async () => {
    const mountNode = document.getElementById('admin-new-gyms-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminNewGyms } = await import('./admin-new-gyms/index.jsx');
    mountAdminNewGyms(mountNode);
};

const initAdminUsers = async () => {
    const mountNode = document.getElementById('admin-users-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminUsers } = await import('./admin-users/index.jsx');
    mountAdminUsers(mountNode);
};

const initAdminAwaitingApproval = async () => {
    const mountNode = document.getElementById('admin-awaiting-approval-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminAwaitingApproval } = await import('./admin-awaiting-approval/index.jsx');
    mountAdminAwaitingApproval(mountNode);
};

const initAdminAwaitingOnboarding = async () => {
    const mountNode = document.getElementById('admin-awaiting-onboarding-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminAwaitingOnboarding } = await import('./admin-awaiting-onboarding/index.jsx');
    mountAdminAwaitingOnboarding(mountNode);
};

const initAdminPackages = async () => {
    const mountNode = document.getElementById('admin-packages-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminPackages } = await import('./admin-packages/index.jsx');
    mountAdminPackages(mountNode);
};

const initAdminPackageEdit = async () => {
    const mountNode = document.getElementById('admin-package-edit-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminPackageEdit } = await import('./admin-package-edit/index.jsx');
    mountAdminPackageEdit(mountNode);
};

const initAdminPackageCreate = async () => {
    const mountNode = document.getElementById('admin-package-create-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminPackageCreate } = await import('./admin-package-create/index.jsx');
    mountAdminPackageCreate(mountNode);
};

const initAdminSystemSettings = async () => {
    const mountNode = document.getElementById('admin-system-settings-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminSystemSettings } = await import('./admin-system-settings/index.jsx');
    mountAdminSystemSettings(mountNode);
};

const initAdminReachTemplates = async () => {
    const mountNode = document.getElementById('admin-reach-templates-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminReachTemplates } = await import('./admin-reach-templates/index.jsx');
    mountAdminReachTemplates(mountNode);
};

const initAdminReachCampaigns = async () => {
    const mountNode = document.getElementById('admin-reach-campaigns-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminReachCampaigns } = await import('./admin-reach-campaigns/index.jsx');
    mountAdminReachCampaigns(mountNode);
};

const initAdminEmailPackages = async () => {
    const mountNode = document.getElementById('admin-email-packages-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminEmailPackages } = await import('./admin-email-packages/index.jsx');
    mountAdminEmailPackages(mountNode);
};

const initAdminSmsPackages = async () => {
    const mountNode = document.getElementById('admin-sms-packages-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminSmsPackages } = await import('./admin-sms-packages/index.jsx');
    mountAdminSmsPackages(mountNode);
};

const initAdminPlatformBilling = async () => {
    const mountNode = document.getElementById('admin-platform-billing-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminPlatformBilling } = await import('./admin-platform-billing/index.jsx');
    mountAdminPlatformBilling(mountNode);
};

const initAdminAddons = async () => {
    const mountNode = document.getElementById('admin-addons-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminAddons } = await import('./admin/addons/index.jsx');
    mountAdminAddons(mountNode);
};

const initReachTemplates = async () => {
    const mountNode = document.getElementById('reach-templates-root');
    if (!mountNode) {
        return;
    }

    const { mountReachTemplates } = await import('./reach-templates/index.jsx');
    mountReachTemplates(mountNode);
};

const initReachAutomations = async () => {
    const mountNode = document.getElementById('reach-automations-root');
    if (!mountNode) {
        return;
    }

    const { mountReachAutomations } = await import('./reach-automations/index.jsx');
    mountReachAutomations(mountNode);
};

const initAdminGymView = async () => {
    const mountNode = document.getElementById('admin-gym-view-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminGymView } = await import('./admin-gym-view/index.jsx');
    mountAdminGymView(mountNode);
};

const initAdminGymEdit = async () => {
    const mountNode = document.getElementById('admin-gym-edit-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminGymEdit } = await import('./admin-gym-edit/index.jsx');
    mountAdminGymEdit(mountNode);
};

const initAdminGymCreate = async () => {
    const mountNode = document.getElementById('admin-gym-create-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminGymCreate } = await import('./admin-gym-create/index.jsx');
    mountAdminGymCreate(mountNode);
};

const initAdminUserEdit = async () => {
    const mountNode = document.getElementById('admin-user-edit-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminUserEdit } = await import('./admin-user-edit/index.jsx');
    mountAdminUserEdit(mountNode);
};

const initMemberView = async () => {
    const mountNode = document.getElementById('member-view-root');
    if (!mountNode) {
        return;
    }

    const { mountMemberView } = await import('./member-view/index.jsx');
    mountMemberView(mountNode);
};

const initAdminServerNodes = async () => {
    const mountNode = document.getElementById('admin-server-nodes-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminServerNodes } = await import('./admin-server-nodes/index.jsx');
    mountAdminServerNodes(mountNode);
};

const initAdminServerNodeView = async () => {
    const mountNode = document.getElementById('admin-server-node-view-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminServerNodeView } = await import('./admin-server-node-view/index.jsx');
    mountAdminServerNodeView(mountNode);
};

const initAdminServerNodeEdit = async () => {
    const mountNode = document.getElementById('admin-server-node-edit-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminServerNodeEdit } = await import('./admin-server-node-edit/index.jsx');
    mountAdminServerNodeEdit(mountNode);
};

const initAdminServerNodeCreate = async () => {
    const mountNode = document.getElementById('admin-server-node-create-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminServerNodeCreate } = await import('./admin-server-node-create/index.jsx');
    mountAdminServerNodeCreate(mountNode);
};

const initAdminServerLaunch = async () => {
    const mountNode = document.getElementById('admin-server-launch-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminServerLaunch } = await import('./admin-server-launch/index.jsx');
    mountAdminServerLaunch(mountNode);
};

const initAdminNodeLaunches = async () => {
    const mountNode = document.getElementById('admin-node-launches-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminNodeLaunches } = await import('./admin-node-launches/index.jsx');
    mountAdminNodeLaunches(mountNode);
};

const initAdminNodeLaunch = async () => {
    const mountNode = document.getElementById('admin-node-launch-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminNodeLaunch } = await import('./admin-node-launch/index.jsx');
    mountAdminNodeLaunch(mountNode);
};

const initAdminClusterSyncQueue = async () => {
    const mountNode = document.getElementById('admin-cluster-sync-queue-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminClusterSyncQueue } = await import('./admin-cluster-sync-queue/index.jsx');
    mountAdminClusterSyncQueue(mountNode);
};

const initAdminLoginAttempts = async () => {
    const mountNode = document.getElementById('admin-login-attempts-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminLoginAttempts } = await import('./admin-login-attempts/index.jsx');
    mountAdminLoginAttempts(mountNode);
};

const initAdminStripeConnect = async () => {
    const mountNode = document.getElementById('admin-stripe-connect-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminStripeConnect } = await import('./admin-stripe-connect/index.jsx');
    mountAdminStripeConnect(mountNode);
};

const initAdminGoCardless = async () => {
    const mountNode = document.getElementById('admin-gocardless-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminGoCardless } = await import('./admin-gocardless/index.jsx');
    mountAdminGoCardless(mountNode);
};

const initAdminGoCardlessWebhooks = async () => {
    const mountNode = document.getElementById('admin-gocardless-webhooks-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminGoCardlessWebhooks } = await import('./admin-gocardless-webhooks/index.jsx');
    mountAdminGoCardlessWebhooks(mountNode);
};

const initAdminMailHistory = async () => {
    const mountNode = document.getElementById('admin-mail-history-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminMailHistory } = await import('./admin-mail-history/index.jsx');
    mountAdminMailHistory(mountNode);
};

const initAdminMailQueue = async () => {
    const mountNode = document.getElementById('admin-mail-queue-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminMailQueue } = await import('./admin-mail-queue/index.jsx');
    mountAdminMailQueue(mountNode);
};

const initAdminSettingsIntegrations = async () => {
    const mountNode = document.getElementById('admin-settings-integrations-root');
    if (!mountNode) {
        return;
    }

    const { mountAdminSettingsIntegrations } = await import('./admin-settings-integrations/index.jsx');
    mountAdminSettingsIntegrations(mountNode);
};

const initSettingsOverview = async () => {
    const mountNode = document.getElementById('settings-overview-root');
    if (!mountNode) {
        return;
    }

    const { mountSettingsOverview } = await import('./settings-overview/index.jsx');
    mountSettingsOverview(mountNode);
};

const initSettingsGeneral = async () => {
    const mountNode = document.getElementById('settings-general-root');
    if (!mountNode) {
        return;
    }

    const { mountGeneralSettings } = await import('./settings-general/index.jsx');
    mountGeneralSettings(mountNode);
};

const initSettingsBilling = async () => {
    const mountNode = document.getElementById('settings-billing-root');
    if (!mountNode) {
        return;
    }

    const { mountBillingPayments } = await import('./settings-billing/index.jsx');
    mountBillingPayments(mountNode);
};

const initSettingsAccess = async () => {
    const mountNode = document.getElementById('settings-access-root');
    if (!mountNode) {
        return;
    }

    const { mountAccessSettings } = await import('./settings-access/index.jsx');
    mountAccessSettings(mountNode);
};

const initKioskAppDownloads = async () => {
    const mountNode = document.getElementById('kiosk-app-downloads-root');
    if (!mountNode) {
        return;
    }

    const { mountKioskAppDownloads } = await import('./kiosk-app-downloads/index.jsx');
    mountKioskAppDownloads(mountNode);
};

const initSettingsIntegrations = async () => {
    const mountNode = document.getElementById('settings-integrations-root');
    if (!mountNode) {
        return;
    }

    const { mountSettingsIntegrations } = await import('./settings-integrations/index.jsx');
    mountSettingsIntegrations(mountNode);
};

const initSettingsNotifications = async () => {
    const mountNode = document.getElementById('settings-notifications-root');
    if (!mountNode) {
        return;
    }

    const { mountNotificationSettings } = await import('./settings-notifications/index.jsx');
    mountNotificationSettings(mountNode);
};

const initSettingsLocalization = async () => {
    const mountNode = document.getElementById('settings-localization-root');
    if (!mountNode) {
        return;
    }

    const { mountLocalizationSettings } = await import('./settings-localization/index.jsx');
    mountLocalizationSettings(mountNode);
};

const initMembers = async () => {
    const mountNode = document.getElementById('members-root');
    if (!mountNode) {
        return;
    }

    const { mountMembers } = await import('./members/index.jsx');
    mountMembers(mountNode);
};

const initPlans = async () => {
    const mountNode = document.getElementById('plans-root');
    if (!mountNode) {
        return;
    }

    const { mountPlans } = await import('./plans/index.jsx');
    mountPlans(mountNode);
};

const initPayments = async () => {
    const mountNode = document.getElementById('payments-root');
    if (!mountNode) {
        return;
    }

    const { mountPayments } = await import('./payments/index.jsx');
    mountPayments(mountNode);
};

const initClasses = async () => {
    const mountNode = document.getElementById('classes-root');
    if (!mountNode) {
        return;
    }

    const { mountClasses } = await import('./classes/index.jsx');
    mountClasses(mountNode);
};

const initClassSchedule = async () => {
    const mountNode = document.getElementById('class-schedule-root');
    if (!mountNode) {
        return;
    }

    const { mountClassSchedule } = await import('./class-schedule/index.jsx');
    mountClassSchedule(mountNode);
};

const initTrainers = async () => {
    const mountNode = document.getElementById('trainers-root');
    if (!mountNode) {
        return;
    }

    const { mountTrainers } = await import('./trainers/index.jsx');
    mountTrainers(mountNode);
};

const initStaff = async () => {
    const mountNode = document.getElementById('staff-root');
    if (!mountNode) {
        return;
    }

    const { mountStaff } = await import('./staff/index.jsx');
    mountStaff(mountNode);
};

const initKioskReact = async () => {
    const mountNode = document.getElementById('kiosk-react-root');
    if (!mountNode) {
        return;
    }

    const { mountKioskReact } = await (_kioskModulePromise ?? import('./kiosk/index.tsx'));
    mountKioskReact(mountNode);
};

const initAppEnhancements = () => {
    initSidebarShell();
    initMarketingMotion();
    initMarketingLightbox();
    initRegistrationWaitlist();
    initTenantWebsiteNav();
    initGlobalHeaderSearch();
    initCommandPaletteShortcut();
    void initAppHeader();
    void initModernDashboard();
    void initMonitoringStation();
    void initReachMailWorkspace();
    void initAdminSidebarNav();
    void initOwnerSidebarNav();
    void initAdminDashboard();
    void initAdminSupportCentre();
    void initAdminEnquiries();
    void initContactPage();
    void initAdminGyms();
    void initAdminNewGyms();
    void initAdminUsers();
    void initAdminAwaitingApproval();
    void initAdminAwaitingOnboarding();
    void initAdminPackages();
    void initAdminPackageEdit();
    void initAdminPackageCreate();
    void initAdminSystemSettings();
    void initAdminReachTemplates();
    void initAdminReachCampaigns();
    void initAdminEmailPackages();
    void initAdminSmsPackages();
    void initAdminPlatformBilling();
    void initAdminAddons();
    void initReachTemplates();
    void initReachAutomations();
    void initAdminGymView();
    void initAdminGymEdit();
    void initAdminGymCreate();
    void initAdminUserEdit();
    void initMemberView();
    void initAdminServerNodes();
    void initAdminServerNodeView();
    void initAdminServerNodeEdit();
    void initAdminServerNodeCreate();
    void initAdminServerLaunch();
    void initAdminNodeLaunches();
    void initAdminNodeLaunch();
    void initAdminClusterSyncQueue();
    void initAdminLoginAttempts();
    void initAdminStripeConnect();
    void initAdminGoCardless();
    void initAdminGoCardlessWebhooks();
    void initAdminMailHistory();
    void initAdminMailQueue();
    void initAdminSettingsIntegrations();
    void initSettingsOverview();
    void initSettingsGeneral();
    void initSettingsBilling();
    void initSettingsAccess();
    void initKioskAppDownloads();
    void initSettingsIntegrations();
    void initSettingsNotifications();
    void initSettingsLocalization();
    void initMembers();
    void initPlans();
    void initPayments();
    void initClasses();
    void initClassSchedule();
    void initTrainers();
    void initStaff();
    void initKioskReact();
};

if (typeof window !== 'undefined') {
    window.__appBundleReady = true;

    if (typeof window.__startDeferredAlpine === 'function') {
        window.__startDeferredAlpine();
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAppEnhancements);
} else {
    initAppEnhancements();
}
