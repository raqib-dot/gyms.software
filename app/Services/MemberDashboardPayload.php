<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\User;
use App\Support\MemberPortal\MemberPortalShell;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Support\Carbon;

/**
 * Builds the JSON payload for the React member portal dashboard
 * (/member/dashboard). The blade view embeds the payload and the React app
 * renders the full portal shell (sidebar, topbar, cards) from it.
 */
class MemberDashboardPayload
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
        $base = $this->builder->dashboard($member);

        $gymName = (string) data_get($base, 'gym.name', __('member_portal.defaults.gym'));
        $memberName = trim((string) (data_get($base, 'member.first_name') ?: data_get($base, 'member.name', '')));
        $classesEnabled = (bool) data_get($base, 'flags.show_bookings_nav', false);
        $hasActiveMembership = (bool) data_get($base, 'flags.has_active_membership', false);

        return array_merge($this->shell->build($member, $base, 'dashboard', 'member.dashboard'), [
            'meta' => [
                'title' => $gymName . ' ' . __('member_portal.title'),
                'locale' => app()->getLocale(),
            ],
            'hero' => [
                'greeting' => $memberName !== ''
                    ? __('member_portal.dashboard.welcome_back', ['name' => $memberName])
                    : __('member_portal.dashboard.welcome_back_generic'),
                'title' => __('member_portal.title'),
                'copy' => __('member_portal.dashboard.hero_copy', ['gym' => $gymName]),
            ],
            'membership' => $this->membership($base, $hasActiveMembership),
            'qr' => [
                'svg' => data_get($base, 'qr.svg'),
                'wallet' => data_get($base, 'wallet'),
            ],
            'pin' => data_get($base, 'pin'),
            'visits' => $this->visits($member),
            'billing' => $this->billing($base),
            'classes' => $this->classes($base, $classesEnabled),
            't' => array_merge($this->shell->strings(), $this->strings()),
        ]);
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function membership(array $base, bool $hasActiveMembership): array
    {
        $nextBillingDate = data_get($base, 'membership.next_billing_date');
        $planName = trim((string) data_get($base, 'membership.plan_name', ''));

        return [
            'active' => $hasActiveMembership,
            'status_label' => $hasActiveMembership
                ? __('member_portal.dashboard.status_active')
                : __('member_portal.dashboard.status_inactive'),
            'plan_name' => $planName !== '' ? $planName : __('member_portal.dashboard.no_active_plan'),
            'copy' => $hasActiveMembership
                ? __('member_portal.dashboard.membership_live_next_billing') . ' '
                    . ($nextBillingDate instanceof Carbon
                        ? $nextBillingDate->translatedFormat('D j M Y')
                        : __('member_portal.dashboard.not_scheduled_yet')) . '.'
                : __('member_portal.dashboard.membership_not_active_help'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function visits(User $member): array
    {
        $items = $member->checkIns()
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->map(function (CheckIn $checkIn) {
                $in = $checkIn->checked_in_at;
                $out = $checkIn->checked_out_at;
                $timeLabel = $in?->format('g:i A');

                if ($in !== null && $out !== null && $out->greaterThan($in)) {
                    $timeLabel .= ' – ' . $out->format('g:i A');
                }

                return [
                    'date_label' => $in?->translatedFormat('D, j M Y') ?? __('member_portal.dashboard.visit'),
                    'time_label' => $timeLabel,
                    'ok' => in_array(strtolower((string) $checkIn->status), ['', 'success', 'allowed', 'completed'], true),
                ];
            })
            ->values()
            ->all();

        return [
            'items' => $items,
            'view_all_href' => $this->shell->routePath('member.visits'),
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function billing(array $base): array
    {
        $planName = trim((string) data_get($base, 'membership.plan_name', ''));
        $planPrice = trim((string) data_get($base, 'membership.plan_formatted_price', ''));
        $planPeriod = trim((string) data_get($base, 'membership.plan_billing_description', ''));

        $packageDetail = null;
        if ($planName !== '') {
            $packageDetail = $planName;
            if ($planPrice !== '') {
                $packageDetail .= ' (' . $planPrice . ($planPeriod !== '' ? ' / ' . $planPeriod : '') . ')';
            }
        }

        $latest = collect(data_get($base, 'recent_payments', []))->first();
        $latestPayment = null;

        if (is_array($latest)) {
            $status = strtolower((string) data_get($latest, 'status', 'pending'));
            $paidAt = data_get($latest, 'processed_at') ?: data_get($latest, 'scheduled_date');

            $latestPayment = [
                'amount_label' => strtoupper((string) data_get($latest, 'currency', 'GBP'))
                    . ' ' . number_format((float) data_get($latest, 'amount', 0), 2),
                'status_label' => ucfirst($status),
                'ok' => in_array($status, ['succeeded', 'paid', 'completed', 'confirmed'], true),
                'date_label' => $paidAt instanceof Carbon
                    ? $paidAt->translatedFormat('D j M Y')
                    : __('member_portal.dashboard.pending_date'),
            ];
        }

        return [
            'package_detail' => $packageDetail,
            'latest_payment' => $latestPayment,
            'manage_href' => $this->shell->routePath('member.billing'),
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function classes(array $base, bool $classesEnabled): array
    {
        $items = collect(data_get($base, 'upcoming_bookings', []))
            ->map(function (array $booking) {
                $startsAt = data_get($booking, 'starts_at');

                return [
                    'class_name' => (string) data_get($booking, 'class_name', __('member_portal.dashboard.class')),
                    'when_label' => $startsAt instanceof Carbon
                        ? $startsAt->translatedFormat('D j M Y') . ', ' . $startsAt->format('g:i A')
                        : __('member_portal.dashboard.scheduled'),
                    'location' => data_get($booking, 'location'),
                    'status_label' => ucfirst(str_replace('_', ' ', (string) data_get($booking, 'status', 'confirmed'))),
                ];
            })
            ->values()
            ->all();

        return [
            'enabled' => $classesEnabled,
            'items' => $items,
            'book_href' => $classesEnabled ? $this->shell->routePath('member.classes.index') : null,
        ];
    }

    /**
     * Static UI strings, translated server-side so the React app stays
     * locale-agnostic.
     *
     * @return array<string, string>
     */
    private function strings(): array
    {
        return [
            'membership_status' => __('member_portal.dashboard.membership_status'),
            'qr_access' => __('member_portal.dashboard.qr_access'),
            'qr_unavailable' => __('member_portal.dashboard.qr_unavailable'),
            'tap_to_enlarge_qr' => __('member_portal.dashboard.tap_to_enlarge_qr'),
            'add_to_apple_wallet' => __('member_portal.dashboard.add_to_apple_wallet'),
            'add_to_google_wallet' => __('member_portal.dashboard.add_to_google_wallet'),
            'wallet_settings' => __('member_portal.dashboard.wallet_settings'),
            'wallet_setup_soon' => __('member_portal.dashboard.wallet_setup_soon'),
            'club_pin' => __('member_portal.dashboard.club_pin'),
            'show_pin' => __('member_portal.dashboard.show_pin'),
            'hide_pin' => __('member_portal.dashboard.hide_pin'),
            'pin_reveal_help' => __('member_portal.dashboard.pin_reveal_help'),
            'pin_set_cannot_reveal' => __('member_portal.dashboard.pin_set_cannot_reveal'),
            'no_pin_set' => __('member_portal.dashboard.no_pin_set'),
            'no_pin_help' => __('member_portal.dashboard.no_pin_help'),
            'member_qr' => __('member_portal.dashboard.member_qr'),
            'enlarged_qr_help' => __('member_portal.dashboard.enlarged_qr_help'),
            'close' => __('member_portal.layout.close'),
            'recent_visits' => __('member_portal.dashboard.recent_visits'),
            'no_recent_visits' => __('member_portal.dashboard.no_recent_visits'),
            'view_all_visits' => __('member_portal.dashboard.view_all_visits'),
            'billing_history' => __('member_portal.dashboard.billing_history'),
            'manage_billing' => __('member_portal.dashboard.manage_billing'),
            'current_package' => __('member_portal.dashboard.current_package_label'),
            'latest_payment' => __('member_portal.dashboard.latest_payment'),
            'no_payments' => __('member_portal.dashboard.no_payments'),
            'view_all_billing_history' => __('member_portal.dashboard.view_all_billing_history'),
            'upcoming_classes' => __('member_portal.dashboard.upcoming_classes'),
            'no_booked_classes' => __('member_portal.dashboard.no_booked_classes'),
            'book_a_class' => __('member_portal.nav.classes'),
        ];
    }
}
