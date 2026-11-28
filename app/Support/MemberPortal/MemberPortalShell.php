<?php

namespace App\Support\MemberPortal;

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Builds the payload fields shared by every React member portal page:
 * sidebar (gym brand, member chip, nav), topbar (locale switcher,
 * notifications, account menu), footer and CSRF token. Page payload
 * services merge these with their page-specific sections.
 */
class MemberPortalShell
{
    /**
     * @param array<string, mixed> $base The MemberPortalViewModelBuilder base payload.
     * @return array<string, mixed>
     */
    public function build(User $member, array $base, string $activeNavKey, string $redirectRouteName): array
    {
        $gymName = (string) data_get($base, 'gym.name', __('member_portal.defaults.gym'));
        $memberName = trim((string) (data_get($base, 'member.first_name') ?: data_get($base, 'member.name', '')));
        $classesEnabled = (bool) data_get($base, 'flags.show_bookings_nav', false);
        $unreadCount = (int) data_get($base, 'support.unread_count', 0);

        return [
            'gym' => [
                'name' => $gymName,
                'initials' => $this->initials($gymName),
                'logo_url' => $member->gym?->public_logo_url,
            ],
            'member' => [
                'name' => $memberName !== '' ? $memberName : __('member_portal.defaults.member'),
                'full_name' => (string) data_get($base, 'member.name', ''),
                'email' => (string) data_get($base, 'member.email', ''),
                'initials' => $this->initials(
                    (string) (data_get($base, 'member.name') ?: $memberName ?: __('member_portal.defaults.member'))
                ),
            ],
            'nav' => $this->nav($classesEnabled, $unreadCount, $activeNavKey),
            'locale_switcher' => $this->localeSwitcher($redirectRouteName),
            'notifications' => [
                'count' => $unreadCount,
                'href' => $this->routePath('member.support.index'),
            ],
            'routes' => [
                'profile' => $this->routePath('member.profile'),
                'logout' => $this->routePath('logout'),
            ],
            'footer' => [
                'line' => '© ' . now()->year . ' ' . $gymName . '. ' . __('member_portal.layout.all_rights_reserved'),
                'platform_logo_url' => $this->platformLogoUrl(),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * Translated strings for the shared shell UI.
     *
     * @return array<string, string>
     */
    public function strings(): array
    {
        return [
            'member_portal' => __('member_portal.title'),
            'language' => __('common.language'),
            'notifications' => __('member_portal.layout.notifications'),
            'account_menu' => __('member_portal.layout.account_menu'),
            'menu' => __('member_portal.layout.menu'),
            'close_menu' => __('member_portal.layout.close_menu'),
            'close' => __('member_portal.layout.close'),
            'navigation' => __('member_portal.nav.aria'),
            'profile' => __('member_portal.nav.profile'),
            'logout' => __('member_portal.layout.logout'),
            'powered_by' => __('member_portal.layout.powered_by'),
        ];
    }

    public function routePath(string $name, mixed $parameters = []): ?string
    {
        return Route::has($name) ? route($name, $parameters, absolute: false) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function nav(bool $classesEnabled, int $unreadCount, string $activeNavKey): array
    {
        $items = [
            ['key' => 'dashboard', 'route' => 'member.dashboard', 'label' => __('member_portal.nav.dashboard')],
            ['key' => 'card', 'route' => 'member.card', 'label' => __('member_portal.nav.card')],
            ['key' => 'visits', 'route' => 'member.visits', 'label' => __('member_portal.nav.visits')],
            ['key' => 'billing', 'route' => 'member.billing', 'label' => __('member_portal.nav.billing')],
            ['key' => 'profile', 'route' => 'member.profile', 'label' => __('member_portal.nav.profile')],
            ['key' => 'support', 'route' => 'member.support.index', 'label' => __('member_portal.nav.support'), 'badge' => $unreadCount],
        ];

        if ($classesEnabled) {
            $items[] = ['key' => 'classes', 'route' => 'member.classes.index', 'label' => __('member_portal.nav.classes')];
            $items[] = ['key' => 'bookings', 'route' => 'member.bookings', 'label' => __('member_portal.nav.bookings')];
        }

        return [
            'items' => collect($items)
                ->filter(fn (array $item) => Route::has($item['route']))
                ->map(fn (array $item) => [
                    'key' => $item['key'],
                    'label' => $item['label'],
                    'href' => route($item['route'], absolute: false),
                    'badge' => (int) ($item['badge'] ?? 0),
                ])
                ->values()
                ->all(),
            'active' => $activeNavKey,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function localeSwitcher(string $redirectRouteName): ?array
    {
        $supported = collect(config('localization.supported_locales', ['en']))
            ->filter(fn (mixed $locale): bool => is_string($locale) && trim($locale) !== '')
            ->map(fn (string $locale): string => str_replace('-', '_', trim($locale)))
            ->values();

        if ($supported->count() < 2) {
            return null;
        }

        $labels = (array) config('localization.locale_labels', []);
        $flags = (array) config('localization.locale_flags', []);

        return [
            'current' => app()->getLocale(),
            'action' => route('locale.update', absolute: false),
            'redirect_to' => route($redirectRouteName, absolute: false),
            'options' => $supported
                ->map(fn (string $locale) => [
                    'value' => $locale,
                    'label' => is_string($labels[$locale] ?? null) && trim((string) $labels[$locale]) !== ''
                        ? (string) $labels[$locale]
                        : strtoupper($locale),
                    'flag' => is_string($flags[$locale] ?? null) && trim((string) $flags[$locale]) !== ''
                        ? trim((string) $flags[$locale])
                        : '🌐',
                ])
                ->all(),
        ];
    }

    private function platformLogoUrl(): ?string
    {
        $relativePath = 'images/logo-black.png';
        $absolutePath = public_path($relativePath);

        return is_file($absolutePath)
            ? asset($relativePath) . '?v=' . filemtime($absolutePath)
            : null;
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= Str::upper(Str::substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : 'M';
    }
}
