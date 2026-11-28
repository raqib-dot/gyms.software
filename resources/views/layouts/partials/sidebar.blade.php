@php
    $sidebarUser = auth()->user();
    $sidebarGym = $sidebarUser?->gym;
    $sidebarIsSoftwareAdmin = $sidebarUser?->isSoftwareAdmin() ?? false;
    $sidebarNoCurrentPlan = !$sidebarIsSoftwareAdmin && $sidebarGym?->isNoCurrentPlan();
    $sidebarIsSignupFlow = (bool) (
        $sidebarUser?->isGymOwner()
        && (
            $sidebarUser->isPreOnboarding()
            || $sidebarUser->isOnboarding()
            || request()->routeIs('register.*')
            || request()->routeIs('owner.onboarding.*')
        )
    );
    $ownerSupportUnreadCount = 0;
    $adminSupportUnreadCount = 0;
    $gymMemberSupportUnreadCount = 0;

    if ($sidebarUser?->isGymOwner()) {
        $ownerSupportUnreadCount = $sidebarUser->unreadNotifications()
            ->whereIn('type', [
                \App\Notifications\SupportTicketRepliedNotification::class,
                \App\Notifications\SupportTicketStatusChangedNotification::class,
            ])
            ->count();
    }

    if ($sidebarUser?->isGymOwner() || $sidebarUser?->isGymAdmin() || $sidebarUser?->isFrontDesk()) {
        $gymMemberSupportUnreadCount = $sidebarUser->unreadNotifications()
            ->whereIn('type', [
                \App\Notifications\MemberSupportCaseCreatedNotification::class,
                \App\Notifications\MemberSupportCaseRepliedNotification::class,
                \App\Notifications\MemberSupportCaseStatusChangedNotification::class,
            ])
            ->count();
    }

    $adminEnquiriesNewCount = 0;

    if ($sidebarIsSoftwareAdmin) {
        $adminSupportUnreadCount = $sidebarUser->unreadNotifications()
            ->where('type', \App\Notifications\SupportTicketOwnerMessageNotification::class)
            ->count();

        // This badge counts the queue itself rather than notifications: every
        // enquiry whose sender is waiting on us, whether that is a brand new
        // submission or a reply to an email we already sent.
        $adminEnquiriesNewCount = \Illuminate\Support\Facades\Schema::hasTable('enquiries')
            && \Illuminate\Support\Facades\Schema::hasColumn('enquiries', 'awaiting_reply_at')
                ? \App\Models\Enquiry::query()->awaitingReply()->count()
                : 0;
    }

    $defaultLogoRelativePath = 'images/logo-black.png';
    $defaultLogoAbsolutePath = public_path($defaultLogoRelativePath);

    $defaultLogoVersion = is_file($defaultLogoAbsolutePath) ? filemtime($defaultLogoAbsolutePath) : null;
    $defaultLogoSrc = asset($defaultLogoRelativePath) . ($defaultLogoVersion ? ('?v=' . $defaultLogoVersion) : '');

    $sidebarBrandTagline = $sidebarIsSoftwareAdmin
        ? __('owner_sidebar.brand.software_admin')
        : __('owner_sidebar.brand.gym_software');
    $sidebarBrandName = $sidebarIsSoftwareAdmin
        ? config('app.name', 'Gyms Software')
        : ($sidebarGym?->name ?: config('app.name', 'Gyms Software'));
@endphp

{{-- Sidebar Navigation --}}
<aside class="app-sidebar @if(!$sidebarIsSoftwareAdmin && $sidebarGym?->logo_url) sidebar-has-gym-logo @endif"
       id="sidebar"
       @if($sidebarIsSoftwareAdmin)
       {{-- Shorter brand header for software admin: logo only, no tagline/name (the height variable also drives the nav offset in layouts/app.blade.php). --}}
       style="--sidebar-brand-header-height: 7rem"
       @endif
       aria-label="{{ __('owner_sidebar.aria.main_navigation') }}">

    {{-- Logo --}}
    <div class="app-brand app-sidebar-brand sidebar-brand-header h-[208px] px-5 py-6">
        <a href="{{ route('dashboard') }}" class="sidebar-brand-link group flex h-full flex-col items-center justify-center gap-3.5 text-center">
            @if(!$sidebarIsSoftwareAdmin && $sidebarGym?->logo_url)
                <div class="app-brand-badge sidebar-brand-badge sidebar-brand-badge-gym relative flex items-center justify-center overflow-hidden rounded-2xl border border-neutral-200 bg-white p-2 transition-all duration-300 group-hover:-translate-y-0.5" style="box-shadow: rgba(19, 19, 22, 0.7) 0px 1px 5px -4px, rgba(34, 42, 53, 0.08) 0px 0px 0px 1px, rgba(34, 42, 53, 0.05) 0px 4px 8px 0px;">
                    <img
                        src="{{ $sidebarGym->logo_url }}?v={{ $sidebarGym->updated_at?->timestamp }}"
                        alt="{{ $sidebarGym->name }}"
                        @class([
                            'sidebar-brand-logo sidebar-gym-logo block h-auto w-[165px] max-h-[150px] max-w-[165px] object-contain transition-all duration-300 group-hover:scale-[1.03]',
                            'sidebar-gym-logo-for-light' => $sidebarGym->logo_light_path,
                        ])
                    />
                    @if($sidebarGym->logo_light_path)
                        {{-- The badge turns near-black in dark mode, so the light logo takes over there. --}}
                        <img
                            src="{{ $sidebarGym->light_logo_url }}?v={{ $sidebarGym->updated_at?->timestamp }}"
                            alt="{{ $sidebarGym->name }}"
                            class="sidebar-brand-logo sidebar-gym-logo sidebar-gym-logo-for-dark h-auto w-[165px] max-h-[150px] max-w-[165px] object-contain transition-all duration-300 group-hover:scale-[1.03]"
                        />
                    @endif
                </div>
            @elseif($sidebarIsSoftwareAdmin)
                {{-- Software admin: frameless logo (no badge classes, so the #sidebar badge overrides in layouts/app.blade.php don't apply). --}}
                <div class="flex h-[5.75rem] w-[11.5rem] items-center justify-center px-3 transition-all duration-300 group-hover:-translate-y-0.5">
                    <img
                        src="{{ $defaultLogoSrc }}"
                        alt="{{ config('app.name', 'Gyms Software') }}"
                        class="sidebar-brand-logo sidebar-platform-logo h-auto w-auto max-h-[3.85rem] max-w-full object-contain transition-all duration-300"
                    />
                </div>
            @else
                <div class="app-brand-badge sidebar-brand-badge sidebar-brand-badge-platform flex h-[5.75rem] w-[11.5rem] items-center justify-center rounded-2xl border border-neutral-200 bg-white px-3 transition-all duration-300 group-hover:-translate-y-0.5" style="box-shadow: rgba(19, 19, 22, 0.7) 0px 1px 5px -4px, rgba(34, 42, 53, 0.08) 0px 0px 0px 1px, rgba(34, 42, 53, 0.05) 0px 4px 8px 0px;">
                    <img
                        src="{{ $defaultLogoSrc }}"
                        alt="{{ config('app.name', 'Gyms Software') }}"
                        class="sidebar-brand-logo sidebar-platform-logo h-auto w-auto max-h-[3.85rem] max-w-full object-contain transition-all duration-300"
                    />
                </div>
            @endif
            @unless($sidebarIsSoftwareAdmin)
                <div class="sidebar-brand-copy space-y-0.5">
                    <p class="app-brand-tagline text-[10px] uppercase tracking-[0.22em] text-neutral-400 transition-colors duration-300">{{ $sidebarBrandTagline }}</p>
                    <p class="app-brand-name max-w-[15rem] truncate text-base leading-tight font-semibold text-neutral-900 transition-colors duration-300">{{ $sidebarBrandName }}</p>
                </div>
            @endunless
        </a>
    </div>

    {{-- Navigation --}}
    <nav id="sidebar-nav" class="app-sidebar-nav h-[calc(100vh-208px)] space-y-2">
        <div class="flex-1 w-full">
        @if($sidebarIsSoftwareAdmin)
            {{-- Cluster Node Indicator --}}
            @php
                $nodeRole = config('cluster.node_role', 'admin');
                $isAdminNode = $nodeRole === 'admin';
                $nodeId = config('cluster.node_id');
            @endphp
            <div class="mb-4 mx-2 rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2.5">
                <div class="flex items-center gap-2">
                    <span class="flex h-2 w-2 rounded-full {{ $isAdminNode ? 'bg-neutral-800' : 'bg-warning-500' }}"></span>
                    <span class="text-xs font-semibold uppercase tracking-wider text-neutral-700">
                        {{ $isAdminNode ? __('owner_sidebar.cluster.admin_node') : __('owner_sidebar.cluster.client_node') }}
                    </span>
                </div>
                @if(!$isAdminNode)
                    <p class="mt-1 text-[11px] text-neutral-500 leading-tight truncate" title="{{ config('cluster.admin_url') }}">
                        {{ __('owner_sidebar.cluster.admin_prefix') }}: {{ config('cluster.admin_url') }}
                    </p>
                @endif
                @if($nodeId)
                    <p class="mt-0.5 text-[10px] text-neutral-400 dark:text-neutral-600 font-mono truncate" title="{{ $nodeId }}">
                        {{ Str::limit($nodeId, 18) }}
                    </p>
                @endif
            </div>

            {{-- Software Admin Navigation (React island: collapsible, color-coded per section).
                 Replaces the previous Alpine markup, whose @click/x-data expressions were
                 silently disabled by the CSP hardening (script-src without 'unsafe-eval'). --}}
            @php
                $iconGear = [
                    'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z',
                    'M15 12a3 3 0 11-6 0 3 3 0 016 0z',
                ];

                $adminNav = [
                    [
                        'key' => 'main',
                        'label' => 'MAIN',
                        'icon' => 'target',
                        'color' => '#2563eb',
                        'hasActive' => request()->routeIs('dashboard', 'admin.support-tickets.*', 'admin.enquiries.*'),
                        'items' => [
                            [
                                'label' => __('owner_sidebar.items.dashboard'),
                                'href' => route('dashboard'),
                                'active' => request()->routeIs('dashboard'),
                                'icon' => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6',
                            ],
                            [
                                'label' => __('owner_sidebar.items.support_tickets'),
                                'href' => route('admin.support-tickets.index'),
                                'active' => request()->routeIs('admin.support-tickets.*'),
                                'icon' => 'M18.364 5.636l-1.414 1.414M7.05 16.95l-1.414 1.414M5.636 5.636l1.414 1.414m9.9 9.9l1.414 1.414M9 12h6m-6 3h4m-5 7h8a2 2 0 002-2V8l-6-6H8a2 2 0 00-2 2v16a2 2 0 002 2z',
                                'badge' => $adminSupportUnreadCount > 0 ? ($adminSupportUnreadCount > 99 ? '99+' : (string) $adminSupportUnreadCount) : null,
                            ],
                            [
                                'label' => __('owner_sidebar.items.enquiries'),
                                'href' => route('admin.enquiries.index'),
                                'active' => request()->routeIs('admin.enquiries.*'),
                                'icon' => 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z',
                                'badge' => $adminEnquiriesNewCount > 0 ? ($adminEnquiriesNewCount > 99 ? '99+' : (string) $adminEnquiriesNewCount) : null,
                                'badgeTestId' => 'admin-enquiries-new-badge',
                            ],
                        ],
                    ],
                    [
                        'key' => 'gyms',
                        'label' => 'GYMS',
                        'icon' => 'building',
                        'color' => '#7c3aed',
                        'hasActive' => request()->routeIs('admin.gyms.*', 'admin.users.*'),
                        'items' => [
                            [
                                'label' => __('owner_sidebar.items.all_gyms'),
                                'href' => route('admin.gyms.index'),
                                'active' => request()->routeIs('admin.gyms.index') || request()->routeIs('admin.gyms.show') || request()->routeIs('admin.gyms.edit') || request()->routeIs('admin.gyms.create'),
                                'icon' => 'M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4',
                            ],
                            [
                                // Opens the Invite a gym dialog instead of a page.
                                'label' => 'Invite Gym',
                                'icon' => 'M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z',
                                'action' => [
                                    'kind' => 'invite-gym',
                                    'optionsUrl' => route('admin.gyms.invitations.options'),
                                    'storeUrl' => route('admin.gyms.invitations.store'),
                                ],
                            ],
                            [
                                'label' => __('owner_sidebar.items.all_users'),
                                'href' => route('admin.users.index'),
                                'active' => request()->routeIs('admin.users.index') || request()->routeIs('admin.users.show') || request()->routeIs('admin.users.edit'),
                                'icon' => 'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z',
                            ],
                            [
                                'label' => __('owner_sidebar.items.new_gyms'),
                                'href' => route('admin.gyms.new'),
                                'active' => request()->routeIs('admin.gyms.new'),
                                'icon' => 'M12 6v6m0 0v6m0-6h6m-6 0H6',
                            ],
                            [
                                'label' => __('owner_sidebar.items.awaiting_onboarding'),
                                'href' => route('admin.gyms.awaiting-onboarding'),
                                'active' => request()->routeIs('admin.gyms.awaiting-onboarding'),
                                'icon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4',
                            ],
                            [
                                'label' => __('owner_sidebar.items.awaiting_approval'),
                                'href' => route('admin.users.awaiting-approval'),
                                'active' => request()->routeIs('admin.users.awaiting-approval'),
                                'icon' => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
                            ],
                        ],
                    ],
                    [
                        'key' => 'billing',
                        'label' => 'BILLING',
                        'icon' => 'credit-card',
                        'color' => '#059669',
                        'hasActive' => request()->routeIs('admin.packages.*', 'admin.addons.*', 'admin.email-packages.*', 'admin.sms-packages.*', 'admin.billing.*'),
                        'items' => [
                            [
                                'label' => 'Gym Packages',
                                'href' => route('admin.packages.index'),
                                'active' => request()->routeIs('admin.packages.*'),
                                'icon' => 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4',
                            ],
                            [
                                'label' => 'Addons',
                                'href' => route('admin.addons.index'),
                                'active' => request()->routeIs('admin.addons.*'),
                                'icon' => 'M12 6v12m6-6H6m15 0a9 9 0 11-18 0 9 9 0 0118 0z',
                            ],
                            [
                                'label' => 'Email Packages',
                                'href' => route('admin.email-packages.index'),
                                'active' => request()->routeIs('admin.email-packages.*'),
                                'icon' => 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z',
                            ],
                            [
                                'label' => 'SMS Packages',
                                'href' => route('admin.sms-packages.index'),
                                'active' => request()->routeIs('admin.sms-packages.*'),
                                'icon' => 'M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z',
                            ],
                            [
                                'label' => 'Platform Billing',
                                'href' => route('admin.billing.payments'),
                                'active' => request()->routeIs('admin.billing.payments'),
                                'icon' => 'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z',
                            ],
                            [
                                'label' => 'Stripe Connect',
                                'href' => route('admin.billing.stripe-connect'),
                                'active' => request()->routeIs('admin.billing.stripe-connect*'),
                                'icon' => 'M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2z',
                            ],
                            [
                                'label' => 'GoCardless',
                                'href' => route('admin.billing.gocardless'),
                                'active' => request()->routeIs('admin.billing.gocardless*'),
                                'icon' => 'M3 10h18M3 14h18m-9-4v8m-7 0h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z',
                            ],
                        ],
                    ],
                    [
                        'key' => 'shop',
                        'label' => 'SHOP',
                        'icon' => 'shopping-bag',
                        'color' => '#ea580c',
                        'hasActive' => request()->routeIs('admin.shop.hardware.*', 'admin.shop.orders.*'),
                        'items' => [
                            [
                                'label' => 'Hardware',
                                'href' => route('admin.shop.hardware.index'),
                                'active' => request()->routeIs('admin.shop.hardware.*'),
                                'icon' => 'M9 3H5a2 2 0 00-2 2v4m6-6h10a2 2 0 012 2v4M9 3v18m0 0h10a2 2 0 002-2V9M9 21H5a2 2 0 01-2-2V9m0 0h18',
                            ],
                            [
                                'label' => 'Orders',
                                'href' => route('admin.shop.orders.index'),
                                'active' => request()->routeIs('admin.shop.orders.*'),
                                'icon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2',
                            ],
                        ],
                    ],
                    [
                        'key' => 'reach',
                        'label' => 'REACH',
                        'icon' => 'send',
                        'color' => '#db2777',
                        'hasActive' => request()->routeIs('admin.reach.*'),
                        'items' => [
                            [
                                'label' => __('owner_sidebar.items.conversations'),
                                'href' => route('admin.reach.conversations.index'),
                                'active' => request()->routeIs('admin.reach.conversations.*'),
                                'icon' => 'M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.77 9.77 0 01-4-.8L3 20l1.2-3.6A7.95 7.95 0 013 12c0-4.418 4.03-8 9-8s9 3.582 9 8z',
                            ],
                            [
                                'label' => __('owner_sidebar.items.campaigns'),
                                'href' => route('admin.reach.campaigns.index'),
                                'active' => request()->routeIs('admin.reach.campaigns.*'),
                                'icon' => 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8m-18 8h18V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z',
                            ],
                            [
                                'label' => __('owner_sidebar.items.automations'),
                                'href' => route('admin.reach.automations.index'),
                                'active' => request()->routeIs('admin.reach.automations.*'),
                                'icon' => 'M13 10V3L4 14h7v7l9-11h-7z',
                            ],
                            [
                                'label' => __('owner_sidebar.items.templates'),
                                'href' => route('admin.reach.templates.index'),
                                'active' => request()->routeIs('admin.reach.templates.*'),
                                'icon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
                            ],
                            [
                                'label' => __('owner_sidebar.items.push_notifications'),
                                'href' => route('admin.reach.push.index'),
                                'active' => request()->routeIs('admin.reach.push.*'),
                                'icon' => 'M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V4a2 2 0 10-4 0v1.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9',
                            ],
                            [
                                'label' => 'Send Email',
                                'href' => route('admin.reach.send-email.index'),
                                'active' => request()->routeIs('admin.reach.send-email.*'),
                                'icon' => 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z',
                            ],
                            [
                                'label' => 'Send SMS',
                                'href' => route('admin.reach.sms.index'),
                                'active' => request()->routeIs('admin.reach.sms.*'),
                                'icon' => 'M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z',
                            ],
                        ],
                    ],
                    [
                        'key' => 'reports',
                        'label' => 'REPORTS',
                        'icon' => 'chart-line',
                        'color' => '#0891b2',
                        'hasActive' => request()->routeIs('admin.reports.*'),
                        'items' => [
                            [
                                'label' => __('owner_sidebar.items.system_reports'),
                                'href' => route('admin.reports.index'),
                                'active' => request()->routeIs('admin.reports.*') && ! request()->routeIs('admin.reports.gyms*') && ! request()->routeIs('admin.reports.users*') && ! request()->routeIs('admin.reports.revenue') && ! request()->routeIs('admin.reports.errors*') && ! request()->routeIs('admin.reports.servers*'),
                                'icon' => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z',
                            ],
                            [
                                'label' => __('owner_sidebar.items.gym_reports'),
                                'href' => route('admin.reports.gyms'),
                                'active' => request()->routeIs('admin.reports.gyms*'),
                                'icon' => 'M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4',
                            ],
                            [
                                'label' => __('owner_sidebar.items.user_reports'),
                                'href' => route('admin.reports.users'),
                                'active' => request()->routeIs('admin.reports.users*'),
                                'icon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z',
                            ],
                            [
                                'label' => 'Revenue Reports',
                                'href' => route('admin.reports.revenue'),
                                'active' => request()->routeIs('admin.reports.revenue'),
                                'icon' => 'M9 17v-5m3 5V7m3 10v-3m3 7H6a2 2 0 01-2-2V6a2 2 0 012-2h8.586a1 1 0 01.707.293l2.414 2.414a1 1 0 01.293.707V20a2 2 0 01-2 2z',
                            ],
                            [
                                'label' => 'Server Reports',
                                'href' => route('admin.reports.servers'),
                                'active' => request()->routeIs('admin.reports.servers*'),
                                'icon' => 'M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2',
                            ],
                            [
                                'label' => 'Error Reports',
                                'href' => route('admin.reports.errors'),
                                'active' => request()->routeIs('admin.reports.errors*'),
                                'icon' => 'M12 9v2m0 4h.01M5.07 19h13.86c1.54 0 2.5-1.67 1.73-3L13.73 4c-.77-1.33-2.69-1.33-3.46 0L3.34 16c-.77 1.33.19 3 1.73 3z',
                            ],
                        ],
                    ],
                    [
                        'key' => 'infra',
                        'label' => 'INFRASTRUCTURE',
                        'icon' => 'globe',
                        'color' => '#4f46e5',
                        'hasActive' => request()->routeIs('admin.servers.*', 'admin.cluster-sync-jobs.*', 'admin.login-attempts.*', 'admin.mail-history.*', 'admin.mail-queue.*'),
                        'items' => [
                            [
                                'label' => __('owner_sidebar.items.server_nodes'),
                                'href' => route('admin.servers.index'),
                                'active' => request()->routeIs('admin.servers.*') && ! request()->routeIs('admin.servers.launches.*') && ! request()->routeIs('admin.servers.launch.*'),
                                'icon' => 'M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2',
                            ],
                            [
                                'label' => 'Node Launches',
                                'href' => route('admin.servers.launches.index'),
                                'active' => request()->routeIs('admin.servers.launches.*', 'admin.servers.launch.*'),
                                'icon' => [
                                    'M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z',
                                    'M12 15l-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z',
                                    'M9 12H4s.55-3.03 2-4c1.62-1.08 5 0 5 0M12 15v5s3.03-.55 4-2c1.08-1.62 0-5 0-5',
                                ],
                            ],
                            [
                                'label' => __('owner_sidebar.items.sync_queue'),
                                'href' => route('admin.cluster-sync-jobs.index'),
                                'active' => request()->routeIs('admin.cluster-sync-jobs.*'),
                                'icon' => 'M9 12h6m-6 4h6m-7 4h8a2 2 0 002-2V6l-4-4H8a2 2 0 00-2 2v14a2 2 0 002 2z',
                            ],
                            [
                                'label' => __('owner_sidebar.items.login_attempts'),
                                'href' => route('admin.login-attempts.index'),
                                'active' => request()->routeIs('admin.login-attempts.*'),
                                'icon' => 'M12 11c0 .69-.56 1.25-1.25 1.25S9.5 11.69 9.5 11s.56-1.25 1.25-1.25S12 10.31 12 11zm0 0V8m0 8.5a6.5 6.5 0 100-13 6.5 6.5 0 000 13zM5 20h14',
                            ],
                            [
                                'label' => __('owner_sidebar.items.mail_history'),
                                'href' => route('admin.mail-history.index'),
                                'active' => request()->routeIs('admin.mail-history.*'),
                                'icon' => 'M3 8l7.2 4.8a3 3 0 003.2 0L21 8m-16 9h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z',
                            ],
                            [
                                'label' => __('owner_sidebar.items.mail_queue'),
                                'href' => route('admin.mail-queue.index'),
                                'active' => request()->routeIs('admin.mail-queue.*'),
                                'icon' => 'M8 7h8m-8 4h8m-8 4h5m-8 5h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
                            ],
                        ],
                    ],
                    [
                        'key' => 'settings',
                        'label' => 'SETTINGS',
                        'icon' => 'settings',
                        'color' => '#0d9488',
                        'hasActive' => request()->routeIs('admin.settings.*', 'admin.kiosk-app.*'),
                        'items' => [
                            [
                                'label' => __('owner_sidebar.items.system_settings'),
                                'href' => route('admin.settings.index'),
                                'active' => request()->routeIs('admin.settings.index', 'admin.settings.test-integration', 'admin.settings.purge-soft-deletes'),
                                'icon' => $iconGear,
                            ],
                            [
                                'label' => 'Integrations',
                                'href' => route('admin.settings.integrations'),
                                'active' => request()->routeIs('admin.settings.integrations', 'admin.settings.integrations.*'),
                                'icon' => 'M8 9h8M8 13h6m-7 8h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z',
                            ],
                            [
                                'label' => 'Kiosk App',
                                'href' => route('admin.kiosk-app.index'),
                                'active' => request()->routeIs('admin.kiosk-app.*'),
                                'icon' => 'M12 18h.01M8 21h8a1 1 0 001-1V4a1 1 0 00-1-1H8a1 1 0 00-1 1v16a1 1 0 001 1z',
                            ],
                        ],
                    ],
                ];
            @endphp

            <script @cspNonce type="application/json" id="admin-sidebar-nav-props">{!! json_encode($adminNav, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
            <div id="admin-sidebar-nav-root"></div>
        @else
            {{-- Gym owner / staff navigation (React island: collapsible, color-coded
                 per section). Same island as the software-admin menu above; the
                 Alpine markup it replaces was silently disabled by the CSP
                 hardening (script-src without 'unsafe-eval'). --}}
            @php
                $ownerIcons = [
                    'dashboard' => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6',
                    'monitoring' => 'M3 12h4l3 7 4-14 3 7h4',
                    'ticket' => 'M18.364 5.636l-1.414 1.414M7.05 16.95l-1.414 1.414M5.636 5.636l1.414 1.414m9.9 9.9l1.414 1.414M9 12h6m-6 3h4m-5 7h8a2 2 0 002-2V8l-6-6H8a2 2 0 00-2 2v16a2 2 0 002 2z',
                    'chat' => 'M17 8h2a2 2 0 012 2v8a2 2 0 01-2 2H7l-4 4V6a2 2 0 012-2h8',
                    'speech' => 'M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z',
                    'members' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z',
                    'staff' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0z',
                    'classes' => 'M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10',
                    'schedule' => 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
                    'plans' => 'M15 5v2m0 4v2m0 4v2M5 5a2 2 0 00-2 2v3a2 2 0 110 4v3a2 2 0 002 2h14a2 2 0 002-2v-3a2 2 0 110-4V7a2 2 0 00-2-2H5z',
                    'payments' => 'M3 10h18M7 15h2m2 0h6M5 6h14a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2z',
                    'conversations' => 'M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.77 9.77 0 01-4-.8L3 20l1.2-3.6A7.95 7.95 0 013 12c0-4.418 4.03-8 9-8s9 3.582 9 8z',
                    'campaigns' => 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8m-18 8h18V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z',
                    'automations' => 'M13 10V3L4 14h7v7l9-11h-7z',
                    'templates' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
                    'push' => 'M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V4a2 2 0 10-4 0v1.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9',
                    'reports' => 'M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
                    'hardware' => [
                        'M9.75 17L9 20l3.5-1 6.86-6.86a2.121 2.121 0 10-3-3L9.75 17z',
                        'M15 5H6a2 2 0 00-2 2v11a2 2 0 002 2h5',
                    ],
                    'email' => 'M3 8l7.2 4.8a3 3 0 003.2 0L21 8m-16 9h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z',
                    'gear' => [
                        'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z',
                        'M15 12a3 3 0 11-6 0 3 3 0 016 0z',
                    ],
                    'integrations' => 'M8 9h8M8 13h6m-7 8h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z',
                    'overview' => 'M4 6a2 2 0 012-2h3a2 2 0 012 2v3a2 2 0 01-2 2H6a2 2 0 01-2-2V6zm9 0a2 2 0 012-2h3a2 2 0 012 2v3a2 2 0 01-2 2h-3a2 2 0 01-2-2V6zM4 15a2 2 0 012-2h3a2 2 0 012 2v3a2 2 0 01-2 2H6a2 2 0 01-2-2v-3zm9 0a2 2 0 012-2h3a2 2 0 012 2v3a2 2 0 01-2 2h-3a2 2 0 01-2-2v-3z',
                    'bell' => 'M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V4a2 2 0 10-4 0v1.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9',
                    'shield' => 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z',
                    'database' => 'M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4',
                    'more' => 'M6 12a1 1 0 11-2 0 1 1 0 012 0zm7 0a1 1 0 11-2 0 1 1 0 012 0zm7 0a1 1 0 11-2 0 1 1 0 012 0z',
                    'gocardless' => 'M17 9V7a5 5 0 00-10 0v2M5 9h14a1 1 0 011 1v9a1 1 0 01-1 1H5a1 1 0 01-1-1v-9a1 1 0 011-1z',
                    'terminals' => 'M13.828 10.172a4 4 0 010 5.656l-1.414 1.414a4 4 0 01-5.656-5.656l1.414-1.414m6.364-1.414l1.414-1.414a4 4 0 015.656 5.656l-1.414 1.414',
                    'kiosk_app' => 'M12 18h.01M8 21h8a1 1 0 001-1V4a1 1 0 00-1-1H8a1 1 0 00-1 1v16a1 1 0 001 1z',
                    'products' => 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4',
                    'website' => 'M4 6h16M4 12h16M4 18h10',
                    'website_classic' => 'M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z',
                    'website_preview' => [
                        'M15 12a3 3 0 11-6 0 3 3 0 016 0z',
                        'M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z',
                    ],
                    'localization' => 'M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
                    'subscription' => 'M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16l3.5-2 3.5 2 3.5-2 3.5 2z',
                ];

                $ownerBadge = fn (int $count) => $count > 0 ? ($count > 99 ? '99+' : (string) $count) : null;

                $ownerDashboardItem = [
                    'label' => __('owner_sidebar.items.dashboard'),
                    'href' => route('dashboard'),
                    'active' => request()->routeIs('dashboard'),
                    'icon' => $ownerIcons['dashboard'],
                ];

                $ownerMonitoringItem = [
                    'label' => __('owner_sidebar.items.monitoring_station'),
                    'href' => route('dashboard.monitoring'),
                    'active' => request()->routeIs('dashboard.monitoring'),
                    'icon' => $ownerIcons['monitoring'],
                ];

                $ownerMemberSupportItem = [
                    'label' => __('owner_sidebar.items.member_support'),
                    'href' => route('gym.support.members.index'),
                    'active' => request()->routeIs('gym.support.members.*'),
                    'icon' => $ownerIcons['chat'],
                    'badge' => $ownerBadge($gymMemberSupportUnreadCount),
                    'badgeTestId' => 'gym-member-support-unread-badge',
                ];

                $ownerFeedbackItem = [
                    'label' => __('owner_sidebar.items.feedback'),
                    'href' => route('feedback.index'),
                    'active' => request()->routeIs('feedback.*'),
                    'icon' => $ownerIcons['speech'],
                ];

                $ownerNav = [];

                if ($sidebarIsSignupFlow) {
                    $ownerNav[] = [
                        'key' => 'main',
                        'label' => __('owner_sidebar.sections.main'),
                        'icon' => 'target',
                        'color' => '#2563eb',
                        'hasActive' => request()->routeIs('dashboard'),
                        'items' => [$ownerDashboardItem],
                    ];

                    $ownerNav[] = [
                        'key' => 'communication',
                        'label' => __('owner_sidebar.sections.communication'),
                        'icon' => 'send',
                        'color' => '#db2777',
                        'hasActive' => request()->routeIs('support-tickets.*', 'gym.support.members.*'),
                        'items' => [
                            [
                                'label' => __('owner_sidebar.items.support_tickets'),
                                'href' => route('support-tickets.index'),
                                'active' => request()->routeIs('support-tickets.*'),
                                'icon' => $ownerIcons['ticket'],
                                'badge' => $ownerBadge($ownerSupportUnreadCount),
                                'badgeTestId' => 'owner-support-unread-badge',
                            ],
                            $ownerMemberSupportItem,
                        ],
                    ];
                } elseif ($sidebarNoCurrentPlan) {
                    $ownerNav[] = [
                        'key' => 'main',
                        'label' => __('owner_sidebar.sections.main'),
                        'icon' => 'target',
                        'color' => '#2563eb',
                        'hasActive' => request()->routeIs('dashboard', 'dashboard.monitoring'),
                        'items' => [$ownerDashboardItem, $ownerMonitoringItem],
                    ];

                    $ownerNav[] = [
                        'key' => 'settings',
                        'label' => __('owner_sidebar.sections.settings'),
                        'icon' => 'settings',
                        'color' => '#0d9488',
                        'hasActive' => request()->routeIs('settings.*'),
                        'items' => [
                            [
                                'label' => __('owner_sidebar.items.settings'),
                                'href' => url('/settings'),
                                'active' => request()->routeIs('settings.*'),
                                'icon' => $ownerIcons['gear'],
                            ],
                        ],
                    ];

                    if ($sidebarUser->isGymOwner()) {
                        $ownerNav[] = [
                            'key' => 'support',
                            'label' => __('owner_sidebar.sections.support'),
                            'icon' => 'heart-pulse',
                            'color' => '#4f46e5',
                            'hasActive' => request()->routeIs('gym.support.members.*', 'feedback.*'),
                            'items' => [$ownerMemberSupportItem, $ownerFeedbackItem],
                        ];
                    }
                } else {
                    $ownerNav[] = [
                        'key' => 'main',
                        'label' => __('owner_sidebar.sections.main'),
                        'icon' => 'target',
                        'color' => '#2563eb',
                        'hasActive' => request()->routeIs('dashboard', 'dashboard.monitoring'),
                        'items' => [$ownerDashboardItem, $ownerMonitoringItem],
                    ];

                    $memberItems = [
                        [
                            'label' => __('owner_sidebar.items.all_members'),
                            'href' => route('members.index'),
                            'active' => request()->routeIs('members.index'),
                            'icon' => $ownerIcons['members'],
                        ],
                    ];

                    if ($sidebarUser->isGymOwner()) {
                        $memberItems[] = [
                            'label' => __('owner_sidebar.items.staff'),
                            'href' => route('settings.staff'),
                            'active' => request()->routeIs('settings.staff*'),
                            'icon' => $ownerIcons['staff'],
                        ];
                    }

                    $ownerNav[] = [
                        'key' => 'members',
                        'label' => __('owner_sidebar.sections.members'),
                        'icon' => 'users',
                        'color' => '#7c3aed',
                        'hasActive' => request()->routeIs('members.index', 'settings.staff*'),
                        'items' => $memberItems,
                    ];

                    if ($sidebarUser->can('manage-classes') && ($sidebarGym?->hasFeature('classes') ?? false)) {
                        $ownerNav[] = [
                            'key' => 'classes',
                            'label' => __('owner_sidebar.sections.classes'),
                            'icon' => 'calendar',
                            'color' => '#ea580c',
                            'hasActive' => request()->routeIs('classes.index', 'classes.trainers', 'classes.schedule'),
                            'items' => [
                                [
                                    'label' => __('owner_sidebar.items.classes'),
                                    'href' => route('classes.index'),
                                    'active' => request()->routeIs('classes.index'),
                                    'icon' => $ownerIcons['classes'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.trainers'),
                                    'href' => route('classes.trainers'),
                                    'active' => request()->routeIs('classes.trainers'),
                                    'icon' => $ownerIcons['members'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.schedule'),
                                    'href' => route('classes.schedule'),
                                    'active' => request()->routeIs('classes.schedule'),
                                    'icon' => $ownerIcons['schedule'],
                                ],
                            ],
                        ];
                    }

                    $canSeeFinance = $sidebarUser->hasDashboardCapability('finance.view')
                        || $sidebarUser->hasDashboardCapability('finance.process');

                    if ($canSeeFinance) {
                        $financeItems = [
                            [
                                'label' => __('owner_sidebar.items.plans'),
                                'href' => route('memberships.index'),
                                'active' => request()->routeIs('memberships.*'),
                                'icon' => $ownerIcons['plans'],
                            ],
                            [
                                'label' => __('owner_sidebar.items.payments'),
                                'href' => route('payments.index'),
                                'active' => request()->routeIs('payments.*'),
                                'icon' => $ownerIcons['payments'],
                            ],
                        ];

                        // Direct Debit member management is money work, so it
                        // sits with Payments rather than in the settings area.
                        if ($sidebarUser->isGymOwner()) {
                            $financeItems[] = [
                                'label' => __('owner_sidebar.items.gocardless'),
                                'href' => route('gym.payments.gocardless-members.index'),
                                'active' => request()->routeIs('gym.payments.gocardless-members.*'),
                                'icon' => $ownerIcons['gocardless'],
                            ];
                        }

                        $ownerNav[] = [
                            'key' => 'finance',
                            'label' => __('owner_sidebar.sections.finance'),
                            'icon' => 'credit-card',
                            'color' => '#059669',
                            'hasActive' => request()->routeIs('memberships.*', 'payments.*', 'gym.payments.gocardless-members.*'),
                            'items' => $financeItems,
                        ];
                    }

                    // The till's shop and settings. The till itself is not
                    // listed: it opens from the POS app or from the terminal
                    // link on the Terminals page only (RequireTillOpenedFromTerminal).
                    // Route names are matched exactly — the kiosk's own till is
                    // `kiosk.pos`, and a looser pattern lights this section up
                    // while a member is checking in on a tablet.
                    if (($sidebarGym?->hasFeature('epos') ?? false)
                        && $sidebarUser->hasDashboardCapability('finance.process')) {
                        $tillItems = [
                            [
                                'label' => 'Products',
                                'href' => route('pos.products.index'),
                                'active' => request()->routeIs('pos.products.*'),
                                'icon' => $ownerIcons['products'],
                            ],
                        ];

                        if ($sidebarUser->isSoftwareAdmin() || $sidebarUser->hasDashboardCapability('settings.view')) {
                            $tillItems[] = [
                                'label' => 'POS Till Settings',
                                'href' => route('pos.settings.index'),
                                'active' => request()->routeIs('pos.settings.*'),
                                'icon' => $ownerIcons['gear'],
                            ];
                        }

                        $ownerNav[] = [
                            'key' => 'till',
                            'label' => 'Till',
                            'icon' => 'shopping-bag',
                            'color' => '#0d9488',
                            'hasActive' => request()->routeIs('pos.products.*', 'pos.settings.*'),
                            'items' => $tillItems,
                        ];
                    }

                    if ($sidebarUser->isGymOwner() && ($sidebarGym?->hasFeature('reach') ?? false)) {
                        $ownerNav[] = [
                            'key' => 'communication',
                            'label' => __('owner_sidebar.sections.communication'),
                            'icon' => 'send',
                            'color' => '#db2777',
                            'hasActive' => request()->is('reach/conversations*', 'reach/campaigns*', 'reach/automations*', 'reach/templates*'),
                            'items' => [
                                [
                                    'label' => __('owner_sidebar.items.conversations'),
                                    'href' => url('/reach/conversations'),
                                    'active' => request()->is('reach/conversations*'),
                                    'icon' => $ownerIcons['conversations'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.campaigns'),
                                    'href' => url('/reach/campaigns'),
                                    'active' => request()->is('reach/campaigns*'),
                                    'icon' => $ownerIcons['campaigns'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.automations'),
                                    'href' => url('/reach/automations'),
                                    'active' => request()->is('reach/automations*'),
                                    'icon' => $ownerIcons['automations'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.templates'),
                                    'href' => url('/reach/templates'),
                                    'active' => request()->is('reach/templates*'),
                                    'icon' => $ownerIcons['templates'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.push_notifications'),
                                    'href' => '#',
                                    'active' => false,
                                    'disabled' => true,
                                    'icon' => $ownerIcons['push'],
                                ],
                            ],
                        ];
                    }

                    if (($sidebarGym?->hasFeature('reports') ?? false) && $sidebarUser->hasDashboardCapability('reports.view')) {
                        $ownerNav[] = [
                            'key' => 'reports',
                            'label' => __('owner_sidebar.sections.reports'),
                            'icon' => 'chart-line',
                            'color' => '#0891b2',
                            'hasActive' => request()->routeIs('reports.*'),
                            'items' => [
                                [
                                    'label' => __('owner_sidebar.items.reports'),
                                    'href' => route('reports.index'),
                                    'active' => request()->routeIs('reports.*') && ! request()->routeIs('reports.revenue', 'reports.memberships', 'reports.attendance', 'reports.classes'),
                                    'icon' => $ownerIcons['reports'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.revenue_report'),
                                    'href' => route('reports.revenue'),
                                    'active' => request()->routeIs('reports.revenue'),
                                    'icon' => $ownerIcons['reports'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.membership_report'),
                                    'href' => route('reports.memberships'),
                                    'active' => request()->routeIs('reports.memberships'),
                                    'icon' => $ownerIcons['reports'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.attendance_report'),
                                    'href' => route('reports.attendance'),
                                    'active' => request()->routeIs('reports.attendance'),
                                    'icon' => $ownerIcons['reports'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.classes_report'),
                                    'href' => route('reports.classes'),
                                    'active' => request()->routeIs('reports.classes'),
                                    'icon' => $ownerIcons['reports'],
                                ],
                            ],
                        ];
                    }

                    // The public website editor is a content tool owners come
                    // back to, so it gets its own section instead of hiding in
                    // the settings area. The preview is the public site without
                    // the dashboard around it, so it opens in a new tab.
                    if ($sidebarUser->hasDashboardCapability('website.manage') && ($sidebarGym?->hasFeature('website') ?? false)) {
                        $ownerNav[] = [
                            'key' => 'website',
                            'label' => __('owner_sidebar.sections.website'),
                            'icon' => 'globe',
                            'color' => '#0369a1',
                            'hasActive' => request()->routeIs('settings.website*'),
                            'items' => [
                                [
                                    'label' => __('owner_sidebar.items.website_editor'),
                                    'href' => route('settings.website'),
                                    'active' => request()->routeIs('settings.website'),
                                    'icon' => $ownerIcons['website'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.website_classic'),
                                    'href' => route('settings.website.classic'),
                                    'active' => request()->routeIs('settings.website.classic'),
                                    'icon' => $ownerIcons['website_classic'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.website_preview'),
                                    'href' => route('settings.website.preview'),
                                    'active' => false,
                                    'icon' => $ownerIcons['website_preview'],
                                    'newTab' => true,
                                ],
                            ],
                        ];
                    }

                    // Pairing a terminal and downloading the app that runs on
                    // it are the same job, so they share one section.
                    if (($sidebarGym?->hasFeature('kiosk') ?? false)
                        && ($sidebarUser->isSoftwareAdmin() || $sidebarUser->hasDashboardCapability('settings.view'))) {
                        $ownerNav[] = [
                            'key' => 'terminals',
                            'label' => __('owner_sidebar.sections.terminals'),
                            'icon' => 'monitor',
                            'color' => '#0891b2',
                            'hasActive' => request()->routeIs('settings.kiosk', 'settings.kiosk.*', 'kiosk-app.*'),
                            'items' => [
                                [
                                    'label' => __('owner_sidebar.items.terminals'),
                                    'href' => route('settings.kiosk.links.index'),
                                    'active' => request()->routeIs('settings.kiosk.links*') || request()->routeIs('settings.kiosk'),
                                    'icon' => $ownerIcons['terminals'],
                                ],
                                [
                                    'label' => __('owner_sidebar.items.kiosk_app'),
                                    'href' => route('kiosk-app.index'),
                                    'active' => request()->routeIs('kiosk-app.*'),
                                    'icon' => $ownerIcons['kiosk_app'],
                                ],
                            ],
                        ];
                    }

                    if ($sidebarUser->isGymOwner()) {
                        $addonItems = [
                            [
                                'label' => __('owner_sidebar.items.package_addons'),
                                'href' => route('addons.index'),
                                'active' => request()->routeIs('addons.index'),
                                'icon' => 'M12 5v14m-7-7h14',
                            ],
                            [
                                'label' => __('owner_sidebar.items.hardware'),
                                'href' => route('addons.hardware.index'),
                                'active' => request()->routeIs('addons.hardware.*'),
                                'icon' => $ownerIcons['hardware'],
                            ],
                            [
                                'label' => __('owner_sidebar.items.email'),
                                'href' => route('addons.email.index'),
                                'active' => request()->routeIs('addons.email.*'),
                                'icon' => $ownerIcons['email'],
                            ],
                        ];

                        if ($sidebarGym?->isBilledInGbp() ?? false) {
                            $addonItems[] = [
                                'label' => __('owner_sidebar.items.sms'),
                                'href' => route('addons.sms.index'),
                                'active' => request()->routeIs('addons.sms.*'),
                                'icon' => $ownerIcons['chat'],
                            ];
                        }

                        $ownerNav[] = [
                            'key' => 'addons',
                            'label' => __('owner_sidebar.sections.addons'),
                            'icon' => 'shopping-bag',
                            'color' => '#d97706',
                            'hasActive' => request()->routeIs('addons.index', 'addons.hardware.*', 'addons.email.*', 'addons.sms.*'),
                            'items' => $addonItems,
                        ];
                    }

                    if ($sidebarUser->isSoftwareAdmin() || $sidebarUser->hasDashboardCapability('settings.view')) {
                        // Gym Settings is a flat list — every page one click
                        // away, in the same order as the tab strip on the
                        // settings pages themselves. Website, Terminals and
                        // GoCardless live in their own sections above, and the
                        // platform subscription in the Platform section below.
                        $settingsItems = [
                            [
                                'label' => __('owner_sidebar.items.settings_overview'),
                                'href' => route('settings.index'),
                                'active' => request()->routeIs('settings.index'),
                                'icon' => $ownerIcons['overview'],
                            ],
                            [
                                'label' => __('owner_sidebar.items.settings_general'),
                                'href' => route('settings.gym'),
                                'active' => request()->routeIs('settings.gym', 'settings.gym.*'),
                                'icon' => $ownerIcons['gear'],
                            ],
                            [
                                'label' => __('owner_sidebar.items.settings_billing'),
                                'href' => route('settings.payments'),
                                'active' => request()->routeIs('settings.payments', 'settings.payments.*'),
                                'icon' => $ownerIcons['payments'],
                            ],
                            [
                                'label' => __('owner_sidebar.items.settings_notifications'),
                                'href' => route('settings.notifications'),
                                'active' => request()->routeIs('settings.notifications', 'settings.notifications.*'),
                                'icon' => $ownerIcons['bell'],
                            ],
                        ];

                        if ($sidebarUser->isGymOwner()) {
                            $settingsItems[] = [
                                'label' => __('owner_sidebar.items.settings_access'),
                                'href' => route('settings.access'),
                                'active' => request()->routeIs('settings.access', 'settings.access.*'),
                                'icon' => $ownerIcons['shield'],
                            ];
                        }

                        $settingsItems[] = [
                            'label' => __('owner_sidebar.items.settings_localization'),
                            'href' => route('settings.localization'),
                            'active' => request()->routeIs('settings.localization', 'settings.localization.*'),
                            'icon' => $ownerIcons['localization'],
                        ];
                        $settingsItems[] = [
                            'label' => __('owner_sidebar.items.integrations'),
                            'href' => route('settings.integrations'),
                            'active' => request()->routeIs('settings.integrations', 'settings.integrations.*'),
                            'icon' => $ownerIcons['integrations'],
                        ];
                        $settingsItems[] = [
                            'label' => __('owner_sidebar.items.settings_data'),
                            'href' => route('settings.database-cleanup'),
                            'active' => request()->routeIs('settings.database-cleanup', 'settings.database-cleanup.*'),
                            'icon' => $ownerIcons['database'],
                        ];

                        $ownerNav[] = [
                            'key' => 'settings',
                            'label' => __('owner_sidebar.sections.gym_settings'),
                            'icon' => 'settings',
                            'color' => '#0d9488',
                            'hasActive' => request()->routeIs('settings.*')
                                && ! request()->routeIs(
                                    'settings.website*',
                                    'settings.kiosk',
                                    'settings.kiosk.*',
                                    'settings.staff*',
                                    'settings.billing',
                                    'settings.billing.*',
                                ),
                            'items' => $settingsItems,
                        ];

                        // The gym's own relationship with gyms.software: the
                        // plan it is on, its invoices and the card it pays with.
                        $ownerNav[] = [
                            'key' => 'platform',
                            'label' => __('owner_sidebar.sections.platform'),
                            'icon' => 'building',
                            'color' => '#475569',
                            'hasActive' => request()->routeIs('settings.billing', 'settings.billing.*'),
                            'items' => [
                                [
                                    'label' => __('owner_sidebar.items.settings_subscription'),
                                    'href' => route('settings.billing'),
                                    'active' => request()->routeIs('settings.billing', 'settings.billing.*'),
                                    'icon' => $ownerIcons['subscription'],
                                ],
                            ],
                        ];
                    }

                    $supportItems = [];

                    if ($sidebarUser->isGymOwner() || $sidebarUser->isGymAdmin() || $sidebarUser->isFrontDesk()) {
                        $supportItems[] = $ownerMemberSupportItem;
                    }

                    $supportItems[] = $ownerFeedbackItem;

                    if ($sidebarUser->isGymOwner()) {
                        $supportItems[] = [
                            'label' => __('owner_sidebar.items.support_center'),
                            'href' => route('support-tickets.index'),
                            'active' => request()->routeIs('support-tickets.*'),
                            'icon' => $ownerIcons['ticket'],
                            'badge' => $ownerBadge($ownerSupportUnreadCount),
                            'badgeTestId' => 'owner-support-unread-badge',
                        ];
                    }

                    $ownerNav[] = [
                        'key' => 'support',
                        'label' => __('owner_sidebar.sections.support'),
                        'icon' => 'heart-pulse',
                        'color' => '#4f46e5',
                        'hasActive' => request()->routeIs('gym.support.members.*', 'feedback.*', 'support-tickets.*'),
                        'items' => $supportItems,
                    ];
                }
            @endphp

            <script @cspNonce type="application/json" id="owner-sidebar-nav-props">{!! json_encode($ownerNav, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
            <div id="owner-sidebar-nav-root"></div>
        @endif
        </div>

        {{-- User Info & Sign Out --}}
        <div class="mt-auto border-t border-neutral-200 pt-4">
            {{-- Current User --}}
            <div class="px-4 py-3 mb-2">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-full bg-neutral-100 border border-neutral-200 flex items-center justify-center flex-shrink-0">
                        @if(auth()->user()->photo_path)
                            <img src="{{ auth()->user()->photo_url }}" alt="" class="w-full h-full object-cover rounded-full">
                        @else
                            <span class="text-sm font-semibold text-neutral-800">
                                {{ strtoupper(substr(auth()->user()->first_name ?? 'U', 0, 1)) }}{{ strtoupper(substr(auth()->user()->last_name ?? '', 0, 1)) }}
                            </span>
                        @endif
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-neutral-900 truncate">
                            {{ auth()->user()->full_name ?? auth()->user()->email }}
                        </p>
                        <p class="text-xs text-neutral-500 truncate">
                            {{ ucfirst(str_replace('_', ' ', auth()->user()->role ?? __('owner_ui.user'))) }}
                        </p>
                    </div>
                </div>
            </div>
            
            {{-- Sign Out Button --}}
            <form method="POST" action="{{ route('logout') }}" class="px-2">
                @csrf
                <button type="submit"
                        class="w-full flex items-center gap-3 rounded-lg px-4 py-2.5 text-sm font-medium text-error-600 transition-colors duration-200 hover:bg-error-50">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                    </svg>
                    <span>{{ __('owner_sidebar.items.sign_out') }}</span>
                </button>
            </form>
        </div>
    </nav>
</aside>

{{-- Mobile Sidebar Overlay --}}
<div class="fixed inset-0 bg-neutral-900/60 z-40 lg:hidden hidden"
     id="sidebar-overlay"
     aria-hidden="true"></div>

<script @cspNonce>
(function () {
    var KEY = 'sidebar_scroll';
    var nav = document.getElementById('sidebar-nav');
    if (!nav) return;

    function restore() {
        var saved = sessionStorage.getItem(KEY);
        if (saved !== null) nav.scrollTop = parseInt(saved, 10) || 0;
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', restore);
    } else {
        restore();
    }

    window.addEventListener('beforeunload', function () {
        sessionStorage.setItem(KEY, nav.scrollTop);
    });
})();
</script>
