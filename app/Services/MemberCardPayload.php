<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\User;
use App\Support\MemberPortal\MemberPortalShell;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Support\Carbon;

/**
 * Builds the JSON payload for the React membership card page (/member/card).
 * The blade view embeds the payload and the React app renders the portal
 * shell plus the digital card, check-in guidance and recent check-ins.
 */
class MemberCardPayload
{
    public function __construct(
        private readonly MemberPortalViewModelBuilder $builder,
        private readonly MemberPortalShell $shell,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $member): array
    {
        $base = $this->builder->card($member);

        $gymName = (string) data_get($base, 'gym.name', __('member_portal.defaults.gym'));
        $hasActiveMembership = (bool) data_get($base, 'flags.has_active_membership', false);
        $qrSvg = data_get($base, 'qr.svg');
        $pin = (array) data_get($base, 'pin', []);

        $apple = $this->walletButton($base, 'apple');
        $google = $this->walletButton($base, 'google');
        $walletConfigured = $apple !== null || $google !== null;

        return array_merge($this->shell->build($member, $base, 'card', 'member.card'), [
            'meta' => [
                'title' => $gymName . ' ' . __('member_portal.card.title'),
                'locale' => app()->getLocale(),
            ],
            'hero' => [
                'eyebrow' => __('member_portal.card.eyebrow'),
                'title' => __('member_portal.card.title'),
                'copy' => __('member_portal.card.subtitle', ['gym' => $gymName]),
                'status' => [
                    'label' => $hasActiveMembership
                        ? __('member_portal.card.hero_active')
                        : __('member_portal.card.hero_inactive'),
                    'ok' => $hasActiveMembership,
                ],
            ],
            'card' => [
                'gym_name' => $gymName,
                'gym_logo_url' => $member->gym?->public_logo_url,
                'member_name' => (string) data_get($base, 'member.name', __('member_portal.defaults.member')),
                'member_number' => trim((string) data_get($base, 'member.member_number', '')),
                'plan_name' => trim((string) data_get($base, 'membership.plan_name', '')),
                'active' => $hasActiveMembership,
                'status_label' => $hasActiveMembership
                    ? __('member_portal.dashboard.status_active')
                    : __('member_portal.dashboard.status_inactive'),
                'validity' => $this->validity($base, $hasActiveMembership),
                'qr_svg' => $qrSvg,
            ],
            'wallet' => [
                'apple' => $apple,
                'google' => $google,
                'configured' => $walletConfigured,
                'unavailable_copy' => __('member_portal.card.wallet_unavailable'),
            ],
            'pin' => $pin,
            'details' => $this->details($base, $member, $hasActiveMembership),
            'access_status' => [
                'title' => __('member_portal.card.access_status'),
                'rows' => $this->accessStatusRows($qrSvg !== null && $qrSvg !== '', $hasActiveMembership, $pin, $walletConfigured),
                'note' => __('member_portal.card.qr_note'),
            ],
            'steps' => [
                'title' => __('member_portal.card.how_title'),
                'items' => [
                    ['title' => __('member_portal.card.step1_title'), 'copy' => __('member_portal.card.step1_copy')],
                    ['title' => __('member_portal.card.step2_title'), 'copy' => __('member_portal.card.step2_copy')],
                    ['title' => __('member_portal.card.step3_title'), 'copy' => __('member_portal.card.step3_copy')],
                ],
            ],
            'methods' => [
                'title' => __('member_portal.card.methods_title'),
                'items' => $this->methods($walletConfigured),
            ],
            'activity' => [
                'title' => __('member_portal.card.activity_title'),
                'subtitle' => $this->visitsLast7DaysLabel($member),
                'items' => $this->activity($member),
                'empty' => __('member_portal.dashboard.no_recent_visits'),
                'view_all_href' => $this->shell->routePath('member.visits'),
                'view_all_label' => __('member_portal.card.view_all_activity'),
            ],
            'help' => [
                'title' => __('member_portal.card.help_title'),
                'rows' => array_values(array_filter([
                    [
                        'key' => 'support',
                        'title' => __('member_portal.card.help_support_title'),
                        'copy' => __('member_portal.card.help_support_copy'),
                        'href' => $this->shell->routePath('member.support.create') ?? $this->shell->routePath('member.support.index'),
                    ],
                    [
                        'key' => 'visits',
                        'title' => __('member_portal.card.help_visits_title'),
                        'copy' => __('member_portal.card.help_visits_copy'),
                        'href' => $this->shell->routePath('member.visits'),
                    ],
                ], fn (array $row) => $row['href'] !== null)),
            ],
            't' => array_merge($this->shell->strings(), $this->strings()),
        ]);
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>|null
     */
    private function walletButton(array $base, string $key): ?array
    {
        $available = (bool) data_get($base, "wallet.{$key}.is_available", false);
        $passUrl = data_get($base, "wallet.{$key}.pass_url");

        if (!$available || !is_string($passUrl) || $passUrl === '') {
            return null;
        }

        return [
            'label' => $key === 'apple'
                ? __('member_portal.dashboard.add_to_apple_wallet')
                : __('member_portal.dashboard.add_to_google_wallet'),
            'pass_url' => $passUrl,
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, string>|null
     */
    private function validity(array $base, bool $hasActiveMembership): ?array
    {
        $endDate = $this->toCarbon(data_get($base, 'membership.end_date'));
        if ($endDate !== null) {
            return [
                'label' => __('member_portal.card.valid_through'),
                'value' => $endDate->translatedFormat('j M Y'),
            ];
        }

        $nextBilling = $this->toCarbon(data_get($base, 'membership.next_billing_date'));
        if ($hasActiveMembership && $nextBilling !== null) {
            return [
                'label' => __('member_portal.card.renews_on'),
                'value' => $nextBilling->translatedFormat('j M Y'),
            ];
        }

        return null;
    }

    private function toCarbon(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        try {
            return Carbon::parse($normalized);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function details(array $base, User $member, bool $hasActiveMembership): array
    {
        $planName = trim((string) data_get($base, 'membership.plan_name', ''));
        $typeLabel = $this->membershipTypeLabel((string) data_get($base, 'membership.plan_billing_description', ''));
        $price = trim((string) data_get($base, 'membership.plan_formatted_price', ''));
        $memberNumber = trim((string) data_get($base, 'member.member_number', ''));
        $memberSince = $this->toCarbon(data_get($base, 'membership.start_date')) ?? $member->created_at;

        $rows = [
            [
                'key' => 'since',
                'icon' => 'calendar',
                'label' => __('member_portal.card.details_member_since'),
                'value' => $memberSince?->translatedFormat('j M Y'),
            ],
        ];

        $nextBilling = $this->toCarbon(data_get($base, 'membership.next_billing_date'));
        $endDate = $this->toCarbon(data_get($base, 'membership.end_date'));
        if ($hasActiveMembership && $nextBilling !== null) {
            $rows[] = [
                'key' => 'billing',
                'icon' => 'calendar',
                'label' => __('member_portal.card.details_next_billing'),
                'value' => $nextBilling->translatedFormat('j M Y'),
            ];
        } elseif ($endDate !== null) {
            $rows[] = [
                'key' => 'billing',
                'icon' => 'calendar',
                'label' => __('member_portal.card.valid_through'),
                'value' => $endDate->translatedFormat('j M Y'),
            ];
        }

        if ($typeLabel !== null) {
            $rows[] = [
                'key' => 'type',
                'icon' => 'card',
                'label' => __('member_portal.card.details_type'),
                'value' => $typeLabel,
            ];
        }

        $rows[] = [
            'key' => 'gym',
            'icon' => 'home',
            'label' => __('member_portal.card.details_gym'),
            'value' => (string) data_get($base, 'gym.name', ''),
        ];

        $rows[] = [
            'key' => 'status',
            'icon' => 'badgeCheck',
            'label' => __('member_portal.card.status'),
            'value' => $hasActiveMembership
                ? __('member_portal.dashboard.status_active')
                : __('member_portal.dashboard.status_inactive'),
            'pill' => true,
            'ok' => $hasActiveMembership,
        ];

        if ($memberNumber !== '') {
            $rows[] = [
                'key' => 'member_id',
                'icon' => 'user',
                'label' => __('member_portal.card.member_id'),
                'value' => $memberNumber,
            ];
        }

        $planCopy = implode(' · ', array_filter([$price, $typeLabel]));

        return [
            'title' => __('member_portal.card.details_title'),
            'billing_href' => $this->shell->routePath('member.billing'),
            'billing_label' => __('member_portal.card.details_billing_link'),
            'plan' => [
                'name' => $planName !== '' ? $planName : __('member_portal.card.details_no_plan'),
                'copy' => $planCopy !== '' ? $planCopy : null,
                'ok' => $planName !== '' && $hasActiveMembership,
            ],
            'rows' => array_values(array_filter(
                $rows,
                fn (array $row) => trim((string) ($row['value'] ?? '')) !== ''
            )),
        ];
    }

    private function membershipTypeLabel(string $billingDescription): ?string
    {
        $normalized = strtolower(trim($billingDescription));
        if ($normalized === '') {
            return null;
        }

        return match ($normalized) {
            'month' => __('member_portal.card.type_monthly'),
            'week' => __('member_portal.card.type_weekly'),
            'year' => __('member_portal.card.type_annual'),
            'day' => __('member_portal.card.type_daily'),
            'one-off' => __('member_portal.card.type_one_off'),
            default => ucfirst($normalized),
        };
    }

    private function visitsLast7DaysLabel(User $member): string
    {
        $count = $member->checkIns()
            ->where('checked_in_at', '>=', now()->subDays(7))
            ->count();

        return trans_choice('member_portal.card.visits_last_7', $count, ['count' => $count]);
    }

    /**
     * @param array<string, mixed> $pin
     * @return array<int, array<string, mixed>>
     */
    private function accessStatusRows(bool $qrReady, bool $membershipActive, array $pin, bool $walletConfigured): array
    {
        $pinSet = (bool) ($pin['is_set'] ?? false);

        return [
            [
                'key' => 'qr',
                'title' => __('member_portal.card.status_qr'),
                'value' => $qrReady ? __('member_portal.card.status_ready') : __('member_portal.dashboard.qr_unavailable'),
                'ok' => $qrReady,
            ],
            [
                'key' => 'membership',
                'title' => __('member_portal.dashboard.membership_status'),
                'value' => $membershipActive
                    ? __('member_portal.dashboard.status_active')
                    : __('member_portal.dashboard.status_inactive'),
                'ok' => $membershipActive,
            ],
            [
                'key' => 'pin',
                'title' => __('member_portal.dashboard.club_pin'),
                'value' => $pinSet ? __('member_portal.card.status_set') : __('member_portal.card.status_not_set'),
                'ok' => $pinSet,
            ],
            [
                'key' => 'wallet',
                'title' => __('member_portal.card.status_wallet'),
                'value' => $walletConfigured
                    ? __('member_portal.card.status_available')
                    : __('member_portal.card.status_not_offered'),
                'ok' => $walletConfigured,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function methods(bool $walletConfigured): array
    {
        $methods = [
            [
                'key' => 'qr',
                'title' => __('member_portal.card.method_qr_title'),
                'copy' => __('member_portal.card.method_qr_copy'),
                'recommended' => true,
            ],
            [
                'key' => 'pin',
                'title' => __('member_portal.card.method_pin_title'),
                'copy' => __('member_portal.card.method_pin_copy'),
                'recommended' => false,
            ],
        ];

        if ($walletConfigured) {
            $methods[] = [
                'key' => 'wallet',
                'title' => __('member_portal.card.method_wallet_title'),
                'copy' => __('member_portal.card.method_wallet_copy'),
                'recommended' => false,
            ];
        }

        $methods[] = [
            'key' => 'staff',
            'title' => __('member_portal.card.method_staff_title'),
            'copy' => __('member_portal.card.method_staff_copy'),
            'recommended' => false,
        ];

        return $methods;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function activity(User $member): array
    {
        return $member->checkIns()
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->map(function (CheckIn $checkIn) {
                $in = $checkIn->checked_in_at;
                $ok = in_array(strtolower((string) $checkIn->status), ['', 'success', 'allowed', 'completed'], true);

                return [
                    'title' => $this->methodLabel((string) $checkIn->check_in_method),
                    'location' => $checkIn->location,
                    'date_label' => $this->dateLabel($in),
                    'time_label' => $in?->format('g:i A'),
                    'ok' => $ok,
                    'status_label' => $ok
                        ? __('member_portal.card.activity_success')
                        : __('member_portal.card.activity_failed'),
                ];
            })
            ->values()
            ->all();
    }

    private function methodLabel(string $method): string
    {
        return match ($method) {
            'qr_code' => __('member_portal.card.activity_method_qr'),
            'pin' => __('member_portal.card.activity_method_pin'),
            'biometric' => __('member_portal.card.activity_method_biometric'),
            'card' => __('member_portal.card.activity_method_card'),
            'manual' => __('member_portal.card.activity_method_manual'),
            'guest' => __('member_portal.card.activity_method_guest'),
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    private function dateLabel(?Carbon $date): ?string
    {
        if ($date === null) {
            return null;
        }

        if ($date->isToday()) {
            return __('member_portal.card.today');
        }

        if ($date->isYesterday()) {
            return __('member_portal.card.yesterday');
        }

        return $date->translatedFormat('D j M Y');
    }

    /**
     * @return array<string, string>
     */
    private function strings(): array
    {
        return [
            'your_card' => __('member_portal.card.your_card'),
            'member_id' => __('member_portal.card.member_id'),
            'plan' => __('member_portal.card.plan'),
            'status' => __('member_portal.card.status'),
            'download_card' => __('member_portal.card.download_card'),
            'view_fullscreen' => __('member_portal.card.view_fullscreen'),
            'fullscreen_help' => __('member_portal.card.fullscreen_help'),
            'member_qr' => __('member_portal.dashboard.member_qr'),
            'qr_unavailable' => __('member_portal.dashboard.qr_unavailable'),
            'recommended' => __('member_portal.card.recommended'),
            'show_pin' => __('member_portal.dashboard.show_pin'),
            'hide_pin' => __('member_portal.dashboard.hide_pin'),
            'pin_not_set' => __('member_portal.dashboard.no_pin_set'),
            'pin_set_cannot_reveal' => __('member_portal.dashboard.pin_set_cannot_reveal'),
        ];
    }
}
