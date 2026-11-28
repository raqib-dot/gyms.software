<?php

namespace App\Services;

use App\Models\MembershipPlan;
use App\Models\User;
use App\Support\MemberPortal\MemberPortalShell;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Support\Carbon;

/**
 * Builds the JSON payload for the React billing-setup page
 * (/member/billing/setup): portal shell plus the GoCardless hand-off.
 * The page runs in two modes — plan checkout (a ?plan= query resolved
 * by the controller) and Direct Debit switch for the member's current
 * membership. The continue button posts a plain form to
 * member.billing.setup.start, which redirects away to GoCardless.
 */
class MemberBillingSetupPayload
{
    public function __construct(
        private readonly MemberPortalViewModelBuilder $builder,
        private readonly MemberPortalShell $shell,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $member, ?MembershipPlan $selectedPlan = null, ?string $error = null): array
    {
        $base = $this->builder->billing($member);
        $planMode = $selectedPlan !== null;

        return array_merge($this->shell->build($member, $base, 'billing', 'member.billing.setup.show'), [
            'meta' => [
                'title' => $planMode
                    ? __('member_portal.billing_setup.plan_checkout')
                    : __('member_portal.billing_setup.direct_debit_setup'),
                'locale' => app()->getLocale(),
            ],
            'hero' => [
                'eyebrow' => $planMode
                    ? __('member_portal.billing_setup.plan_checkout')
                    : __('member_portal.billing_setup.direct_debit_setup'),
                'title' => $planMode
                    ? __('member_portal.billing_setup.continue_secure_checkout_for', ['plan' => $selectedPlan->name])
                    : __('member_portal.billing_setup.switch_membership_to_gocardless'),
                'copy' => $planMode
                    ? __('member_portal.billing_setup.plan_checkout_description')
                    : __('member_portal.billing_setup.direct_debit_description'),
            ],
            'error' => $error,
            'next' => [
                'title' => __('member_portal.billing_setup.what_happens_next'),
                'rows' => [
                    [
                        'key' => 'authorisation',
                        'icon' => 'shield',
                        'title' => __('member_portal.billing_setup.hosted_bank_authorisation'),
                        'copy' => __('member_portal.billing_setup.hosted_bank_authorisation_copy'),
                    ],
                    $planMode
                        ? [
                            'key' => 'plan',
                            'icon' => 'badgeCheck',
                            'title' => __('member_portal.billing_setup.selected_plan'),
                            'copy' => $this->planSummary($selectedPlan),
                        ]
                        : [
                            'key' => 'renewals',
                            'icon' => 'calendar',
                            'title' => __('member_portal.billing_setup.future_renewals'),
                            'copy' => $this->renewalsCopy($base),
                        ],
                ],
            ],
            'action' => [
                'title' => __('member_portal.billing_setup.ready_to_continue'),
                'copy' => $planMode
                    ? __('member_portal.billing_setup.redirect_plan_checkout')
                    : __('member_portal.billing_setup.redirect_setup'),
                'button' => $planMode
                    ? __('member_portal.billing_setup.continue_to_secure_checkout')
                    : __('member_portal.billing_setup.start_direct_debit_setup'),
                'endpoint' => $this->shell->routePath('member.billing.setup.start'),
                'plan_id' => $selectedPlan?->id,
                'back_href' => $this->shell->routePath('member.billing'),
                'back_label' => __('member_portal.billing_setup.back_to_billing'),
            ],
            't' => array_merge($this->shell->strings(), [
                'redirecting' => __('member_portal.billing_setup.redirecting'),
            ]),
        ]);
    }

    private function planSummary(MembershipPlan $plan): string
    {
        $summary = (string) $plan->name;
        $price = trim((string) $plan->formatted_price);
        $billing = trim((string) $plan->billing_description);

        if ($price !== '') {
            $summary .= ' (' . $price . ($billing !== '' ? ' / ' . $billing : '') . ')';
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $base
     */
    private function renewalsCopy(array $base): string
    {
        $hasActiveMembership = (bool) data_get($base, 'flags.has_active_membership', false);
        $nextBillingDate = data_get($base, 'billing.next_billing_date');

        if ($hasActiveMembership && $nextBillingDate instanceof Carbon) {
            return __('member_portal.billing_setup.next_scheduled_billing_remains', [
                'date' => $nextBillingDate->format('D j M Y'),
            ]);
        }

        return __('member_portal.billing_setup.next_due_after_mandate');
    }
}
