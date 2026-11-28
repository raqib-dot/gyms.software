@php
    $headerUser = auth()->user();
    $headerNoCurrentPlan = $headerUser && !$headerUser->isSoftwareAdmin() && $headerUser->gym?->isNoCurrentPlan();
    $headerIsSoftwareAdmin = (bool) $headerUser?->isSoftwareAdmin();
    $headerIsSignupFlow = (bool) (
        $headerUser?->isGymOwner()
        && (
            $headerUser->isPreOnboarding()
            || $headerUser->isOnboarding()
            || request()->routeIs('register.*')
            || request()->routeIs('owner.onboarding.*')
        )
    );
    $headerDisplayName = $headerUser?->full_name ?? $headerUser?->email ?? __('owner_ui.user');
    $headerRoleLabel = $headerIsSoftwareAdmin ? 'Super Admin' : ($headerUser?->role_display ?? __('owner_ui.user'));
    $headerInitials = strtoupper(
        substr($headerUser?->first_name ?? 'U', 0, 1) .
        substr($headerUser?->last_name ?? '', 0, 1)
    );
    $headerSearchDefaultUrl = $headerIsSoftwareAdmin ? route('admin.users.index') : route('members.index');
    // Only staff who can open the classes page get it as a search target;
    // for front desk staff it answers 403.
    $headerSearchClassesUrl = !$headerIsSoftwareAdmin && $headerUser?->gym?->hasFeature('classes')
        && $headerUser->can('viewAny', \App\Models\GymClass::class)
        ? route('classes.index')
        : '';
    // The plans page needs finance.view; a coach would only get a 403, so
    // their "plans:" search falls back to the members list.
    $headerSearchPlansUrl = !$headerIsSoftwareAdmin && $headerUser?->can('view-finance')
        ? route('memberships.index')
        : '';
    $headerSearchPlaceholder = $headerIsSoftwareAdmin
        ? 'Search gyms, owners, tickets...'
        : __('owner_ui.search.placeholder_staff');
    $headerOwnerSupportUnreadCount = 0;
    $headerAdminSupportUnreadCount = 0;
    $headerGymMemberSupportUnreadCount = 0;

    if ($headerUser?->isGymOwner()) {
        $headerOwnerSupportUnreadCount = $headerUser->unreadNotifications()
            ->whereIn('type', [
                \App\Notifications\SupportTicketRepliedNotification::class,
                \App\Notifications\SupportTicketStatusChangedNotification::class,
            ])
            ->count();
    }

    if ($headerUser?->isGymOwner() || $headerUser?->isGymAdmin() || $headerUser?->isFrontDesk()) {
        $headerGymMemberSupportUnreadCount = $headerUser->unreadNotifications()
            ->whereIn('type', [
                \App\Notifications\MemberSupportCaseCreatedNotification::class,
                \App\Notifications\MemberSupportCaseRepliedNotification::class,
                \App\Notifications\MemberSupportCaseStatusChangedNotification::class,
            ])
            ->count();
    }

    if ($headerIsSoftwareAdmin) {
        $headerAdminSupportUnreadCount = $headerUser->unreadNotifications()
            ->where('type', \App\Notifications\SupportTicketOwnerMessageNotification::class)
            ->count();
    }

    $headerNotificationCount = $headerIsSoftwareAdmin
        ? $headerAdminSupportUnreadCount
        : ($headerOwnerSupportUnreadCount + $headerGymMemberSupportUnreadCount);
    $headerNotificationCountLabel = $headerNotificationCount > 99 ? '99+' : (string) $headerNotificationCount;

    $headerNotificationLinks = [];
    if ($headerIsSoftwareAdmin) {
        $headerNotificationLinks[] = ['label' => __('owner_ui.notifications.open_support_inbox'), 'href' => route('admin.support-tickets.index')];
    } elseif ($headerUser?->isGymOwner()) {
        $headerNotificationLinks[] = ['label' => __('owner_ui.notifications.open_member_support_inbox'), 'href' => route('gym.support.members.index')];
        $headerNotificationLinks[] = ['label' => __('owner_ui.notifications.open_support_tickets'), 'href' => route('support-tickets.index')];
        if (!$headerNoCurrentPlan) {
            $headerNotificationLinks[] = ['label' => __('owner_ui.notifications.notification_settings'), 'href' => route('settings.notifications')];
        }
    } elseif ($headerUser?->isGymAdmin() || $headerUser?->isFrontDesk()) {
        $headerNotificationLinks[] = ['label' => __('owner_ui.notifications.open_member_support_inbox'), 'href' => route('gym.support.members.index')];
    } elseif (!$headerNoCurrentPlan && $headerUser?->can('manage-settings-hub')) {
        // Notification settings need the Settings hub; a coach would get a 403.
        $headerNotificationLinks[] = ['label' => __('owner_ui.notifications.notification_settings'), 'href' => route('settings.notifications')];
    }

    $headerQuickAddItems = [];
    if (!$headerNoCurrentPlan) {
        if ($headerIsSoftwareAdmin) {
            if (config('cluster.node_role') === 'admin') {
                $headerQuickAddItems[] = ['type' => 'link', 'label' => __('owner_ui.quick_add.add_gym'), 'href' => route('admin.gyms.create')];
            }
            $headerQuickAddItems[] = ['type' => 'link', 'label' => __('owner_ui.quick_add.add_package'), 'href' => route('admin.packages.create')];
            $headerQuickAddItems[] = ['type' => 'link', 'label' => __('owner_ui.quick_add.add_user'), 'href' => route('admin.users.index')];
            if (request()->routeIs('admin.support-tickets.*')) {
                $headerQuickAddItems[] = ['type' => 'event', 'label' => 'Create Support Ticket', 'event' => 'support-centre:create-ticket'];
            }
        } else {
            // members.create needs manage-members, so a coach is not offered it.
            if ($headerUser?->can('manage-members')) {
                $headerQuickAddItems[] = ['type' => 'link', 'label' => __('owner_ui.quick_add.add_member'), 'href' => route('members.create')];
            }
            if ($headerUser?->gym?->hasFeature('classes') && $headerUser->can('manage-classes')) {
                $headerQuickAddItems[] = ['type' => 'link', 'label' => __('owner_ui.quick_add.schedule_class'), 'href' => route('classes.create-schedule')];
            }
        }
    }

    $headerSupportedLocales = collect(config('localization.supported_locales', ['en']))
        ->filter(fn (mixed $locale): bool => is_string($locale) && trim($locale) !== '')
        ->map(fn (string $locale): string => str_replace('-', '_', trim($locale)))
        ->values();
    $headerLocaleLabels = (array) config('localization.locale_labels', []);
    $headerLocaleOptions = $headerSupportedLocales->count() > 1
        ? $headerSupportedLocales->map(fn (string $localeCode): array => [
            'code' => $localeCode,
            'label' => is_string($headerLocaleLabels[$localeCode] ?? null) && trim((string) $headerLocaleLabels[$localeCode]) !== ''
                ? (string) $headerLocaleLabels[$localeCode]
                : strtoupper($localeCode),
        ])->all()
        : [];

    $headerPayload = [
        'user' => [
            'displayName' => $headerDisplayName,
            'roleLabel' => $headerRoleLabel,
            'initials' => $headerInitials,
            'profileUrl' => route('profile.index'),
            // The Settings hub needs settings.view; for coach and front desk the
            // menu item would only lead to a 403, and the React header hides it
            // when this is null.
            'settingsUrl' => ($headerIsSignupFlow || ! auth()->user()?->can('manage-settings-hub')) ? null : route('settings.index'),
            'logoutUrl' => route('logout'),
        ],
        'search' => [
            'defaultUrl' => $headerSearchDefaultUrl,
            'membersUrl' => $headerSearchDefaultUrl,
            'classesUrl' => $headerSearchClassesUrl,
            'plansUrl' => $headerSearchPlansUrl,
            'placeholder' => $headerSearchPlaceholder,
        ],
        'notifications' => [
            'count' => $headerNotificationCount,
            'countLabel' => $headerNotificationCountLabel,
            'subtitle' => $headerNotificationCount > 0
                ? trans_choice('owner_ui.notifications.unread_updates', $headerNotificationCount, ['count' => $headerNotificationCountLabel])
                : __('owner_ui.notifications.caught_up'),
            'links' => $headerNotificationLinks,
        ],
        'quickAddItems' => $headerQuickAddItems,
        'locale' => [
            'current' => app()->getLocale(),
            'options' => $headerLocaleOptions,
            'updateUrl' => route('locale.update', absolute: false),
            'redirectTo' => request()->getRequestUri(),
        ],
        'strings' => [
            'searchHint' => __('owner_ui.search.hint'),
            'searchAction' => __('owner_ui.actions.search'),
            'ariaToggleNavigation' => __('owner_ui.aria.toggle_navigation'),
            'ariaToggleTheme' => __('owner_ui.aria.toggle_theme'),
            'notificationsTitle' => __('owner_ui.notifications.title'),
            'quickAddLabel' => __('owner_ui.quick_add.label'),
            'language' => __('common.language'),
            'myProfile' => __('owner_ui.account.my_profile'),
            'settings' => __('owner_ui.account.settings'),
            'signOut' => __('owner_ui.account.sign_out'),
        ],
    ];
@endphp

<header class="app-topbar sticky top-0 z-30 border-b border-neutral-200 bg-white dark:border-white/10 dark:bg-neutral-950/95">
    <div
        id="app-header-root"
        class="app-topbar-row flex h-16 items-center justify-between gap-3 px-3 sm:px-5 lg:px-7"
    ></div>
    <script @cspNonce type="application/json" id="app-header-props">@json($headerPayload)</script>
</header>
