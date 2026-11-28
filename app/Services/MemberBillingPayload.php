<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Support\MemberPortal\MemberPortalShell;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Support\Carbon;

/**
 * Builds the JSON payload for the React member billing page (/member/billing):
 * portal shell, billing stat tiles, the current membership and payment method
 * panels, the paginated payments table, and the right-rail history cards.
 * Payment method actions link into the existing GoCardless member flows;
 * available method chips come from the per-gym payment surface settings, so
 * gyms with Stripe or PayPal enabled show those too.
 */
class MemberBillingPayload
{
    public const PER_PAGE = 10;

    public function __construct(
        private readonly MemberPortalViewModelBuilder $builder,
        private readonly MemberPortalShell $shell,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $member): array
    {
        $base = $this->builder->billing($member);

        $gymName = (string) data_get($base, 'gym.name', __('member_portal.defaults.gym'));
        $billing = (array) data_get($base, 'billing', []);
        $hasActiveMembership = (bool) data_get($base, 'flags.has_active_membership', false);
        $latestPayments = $this->latestPayments($member);
        $outstanding = $this->outstanding($member);

        return array_merge($this->shell->build($member, $base, 'billing', 'member.billing'), [
            'meta' => [
                'title' => $gymName . ' ' . __('member_portal.billing.title_short'),
                'locale' => app()->getLocale(),
            ],
            'hero' => [
                'title' => __('member_portal.billing.title_short'),
                'copy' => __('member_portal.billing.hero_copy'),
            ],
            'stats' => $this->stats($base, $billing, $hasActiveMembership, $outstanding),
            'membership' => $this->membershipPanel($base, $billing, $hasActiveMembership, $gymName),
            'payment_method' => $this->paymentMethodPanel($member, $base, $billing),
            'last_payment' => $this->lastPaymentBanner($latestPayments),
            'history' => $this->historyRail($latestPayments),
            'payments' => array_merge(
                [
                    'title' => __('member_portal.billing.payments_title'),
                    'data_path' => $this->shell->routePath('member.billing.data'),
                ],
                $this->paymentsPage($member, 1),
            ),
            'details' => $this->detailsPanel($member, $base, $billing),
            'renewal' => $this->renewalPanel($member, $base),
            'past_due' => $this->pastDueBanner($member),
            'help' => $this->helpPanel(),
            't' => array_merge($this->shell->strings(), $this->strings()),
        ]);
    }

    /**
     * One page of the payments table; also served by the JSON data endpoint
     * that powers "Load more".
     *
     * @return array<string, mixed>
     */
    public function paymentsPage(User $member, int $page): array
    {
        $paginator = $member->payments()
            ->with('membership.membershipPlan')
            ->orderByDesc('processed_at')
            ->orderByDesc('scheduled_date')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));

        return [
            'rows' => $paginator->getCollection()
                ->map(fn (Payment $payment) => $this->mapPaymentRow($payment))
                ->values()
                ->all(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $billing
     * @return array<int, array<string, mixed>>
     */
    private function stats(array $base, array $billing, bool $hasActiveMembership, array $outstanding): array
    {
        $planName = trim((string) data_get($base, 'membership.plan_name', ''));
        $price = trim((string) data_get($base, 'membership.plan_formatted_price', ''));
        $period = $this->billingPeriodLabel((string) data_get($base, 'membership.plan_billing_description', ''));
        $nextBillingDate = $this->toCarbon(data_get($billing, 'next_billing_date'));
        $actionRequired = (bool) data_get($billing, 'action_required', false);

        $status = match (true) {
            $actionRequired => ['label' => __('member_portal.billing.status_action_needed'), 'tone' => 'warn'],
            $hasActiveMembership => ['label' => __('member_portal.billing.status_active'), 'tone' => 'ok'],
            default => ['label' => __('member_portal.billing.status_inactive'), 'tone' => 'muted'],
        };

        return [
            [
                'key' => 'plan',
                'icon' => 'card',
                'label' => __('member_portal.billing.stat_plan'),
                'value' => $planName !== '' ? $planName : __('member_portal.dashboard.no_membership'),
                'sub' => $price !== '' ? trim($price . ($period !== null ? ' / ' . $period : '')) : null,
            ],
            [
                'key' => 'next',
                'icon' => 'calendar',
                'label' => __('member_portal.billing.stat_next_payment'),
                'value' => $nextBillingDate?->translatedFormat('j M Y') ?? __('member_portal.billing.not_scheduled'),
                'sub' => $this->nextPaymentSub($nextBillingDate),
            ],
            [
                'key' => 'status',
                'icon' => 'badgeCheck',
                'label' => __('member_portal.billing.stat_status'),
                'value' => $status['label'],
                'sub' => null,
                'pill' => ['label' => $status['label'], 'tone' => $status['tone']],
            ],
            [
                'key' => 'balance',
                'icon' => 'invoice',
                'label' => __('member_portal.billing.stat_outstanding'),
                'value' => $outstanding['label'],
                'sub' => $outstanding['amount'] <= 0
                    ? __('member_portal.billing.all_up_to_date')
                    : __('member_portal.billing.balance_outstanding_help'),
                'tone' => $outstanding['amount'] > 0 ? 'warn' : null,
            ],
        ];
    }

    private function nextPaymentSub(?Carbon $nextBillingDate): ?string
    {
        if ($nextBillingDate === null) {
            return null;
        }

        $days = (int) today()->diffInDays($nextBillingDate->copy()->startOfDay(), false);

        if ($days < 0) {
            return __('member_portal.billing.overdue');
        }

        if ($days === 0) {
            return __('member_portal.billing.due_today');
        }

        return trans_choice('member_portal.billing.in_days', $days, ['count' => $days]);
    }

    /**
     * Pending and failed payments the member still owes.
     *
     * @return array{amount: float, label: string}
     */
    private function outstanding(User $member): array
    {
        $row = $member->payments()
            ->whereIn('status', ['pending', 'failed'])
            ->selectRaw('COALESCE(SUM(amount), 0) as total, MAX(currency) as currency')
            ->first();

        $amount = (float) ($row->total ?? 0);
        $currency = strtoupper(trim((string) ($row->currency ?? ''))) ?: $this->memberCurrency($member);

        return [
            'amount' => $amount,
            'label' => $this->money($amount, $currency),
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $billing
     * @return array<string, mixed>
     */
    private function membershipPanel(array $base, array $billing, bool $hasActiveMembership, string $gymName): array
    {
        $planName = trim((string) data_get($base, 'membership.plan_name', ''));
        $price = trim((string) data_get($base, 'membership.plan_formatted_price', ''));
        $period = $this->billingPeriodLabel((string) data_get($base, 'membership.plan_billing_description', ''));
        $startDate = $this->toCarbon(data_get($base, 'membership.start_date'));
        $nextBillingDate = $this->toCarbon(data_get($billing, 'next_billing_date'));
        $memberNumber = trim((string) data_get($base, 'member.member_number', ''));
        $showSetupCta = (bool) data_get($billing, 'show_setup_cta', false);

        $rows = array_values(array_filter([
            $startDate !== null ? [
                'key' => 'start',
                'icon' => 'calendar',
                'label' => __('member_portal.billing.start_date'),
                'value' => $startDate->translatedFormat('j M Y'),
            ] : null,
            [
                'key' => 'renewal',
                'icon' => 'clock',
                'label' => __('member_portal.billing.next_renewal'),
                'value' => $nextBillingDate?->translatedFormat('j M Y') ?? __('member_portal.dashboard.not_scheduled_yet'),
            ],
            [
                'key' => 'gym',
                'icon' => 'home',
                'label' => __('member_portal.card.details_gym'),
                'value' => $gymName,
            ],
            $memberNumber !== '' ? [
                'key' => 'member_number',
                'icon' => 'user',
                'label' => __('member_portal.billing.membership_id'),
                'value' => $memberNumber,
            ] : null,
        ]));

        $manage = null;
        if ($showSetupCta) {
            $manage = [
                'label' => __('member_portal.billing.manage_membership'),
                'href' => (string) data_get($billing, 'setup_path'),
            ];
        } elseif (!$hasActiveMembership && ($choosePlanHref = $this->shell->routePath('tenant.website.memberships')) !== null) {
            $manage = [
                'label' => __('member_portal.billing.choose_a_plan'),
                'href' => $choosePlanHref,
            ];
        }

        return [
            'title' => __('member_portal.billing.membership_title'),
            'status' => [
                'label' => $hasActiveMembership
                    ? __('member_portal.billing.active_membership')
                    : __('member_portal.billing.no_active_membership'),
                'ok' => $hasActiveMembership,
            ],
            'plan_name' => $planName !== '' ? $planName : __('member_portal.dashboard.no_membership'),
            'plan_copy' => $price !== ''
                ? trim($price . ($period !== null ? ' / ' . $period : ''))
                : null,
            'rows' => $rows,
            'manage' => $manage,
            'inactive_help' => $hasActiveMembership ? null : __('member_portal.billing.membership_not_active_help'),
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $billing
     * @return array<string, mixed>
     */
    private function paymentMethodPanel(User $member, array $base, array $billing): array
    {
        $paymentMethod = strtolower(trim((string) data_get($base, 'membership.payment_method', '')));
        $mandateStatusRaw = strtolower(trim((string) data_get($base, 'billing_profile.mandate_status', '')));
        $subscriptionStatusRaw = strtolower(trim((string) data_get($base, 'billing_profile.subscription_status', '')));
        // A Stripe subscription from a website signup pays automatically too.
        $autoPayOn = (bool) data_get($base, 'card_subscription.is_live', false)
            || ($subscriptionStatusRaw !== ''
                && !in_array($subscriptionStatusRaw, ['cancelled', 'expired', 'finished'], true));
        $actionRequired = (bool) data_get($billing, 'action_required', false);
        $setupState = (string) data_get($billing, 'setup_state', 'unavailable');
        $nextBillingDate = $this->toCarbon(data_get($billing, 'next_billing_date'));

        $isDirectDebit = $paymentMethod === 'direct_debit';
        $methodStatus = null;
        if ($isDirectDebit && $mandateStatusRaw !== '') {
            $methodStatus = [
                'label' => (string) data_get($billing, 'mandate_status'),
                'tone' => $actionRequired ? 'warn' : (in_array($mandateStatusRaw, ['active'], true) ? 'ok' : 'muted'),
            ];
        }

        $methodSub = null;
        if ($isDirectDebit && $nextBillingDate !== null) {
            $methodSub = __('member_portal.billing.next_collection', [
                'date' => $nextBillingDate->translatedFormat('j M Y'),
            ]);
        } elseif (!$isDirectDebit) {
            $methodSub = __('member_portal.billing.card_manual_help');
        }

        $cta = null;
        if ((bool) data_get($billing, 'show_setup_cta', false)) {
            $cta = [
                'label' => match ($setupState) {
                    'renewal_payment' => __('member_portal.billing.make_payment'),
                    'mandate_setup' => __('member_portal.billing.switch_to_direct_debit'),
                    default => __('member_portal.billing.manage_billing_setup'),
                },
                'href' => (string) data_get($billing, 'setup_path'),
                'primary' => in_array($setupState, ['renewal_payment', 'mandate_setup'], true),
            ];
        }

        $addressLines = $this->billingAddressLines($member);

        return [
            'title' => __('member_portal.billing.payment_method'),
            'autopay' => [
                'label' => $autoPayOn
                    ? __('member_portal.billing.autopay_on')
                    : __('member_portal.billing.autopay_off'),
                'on' => $autoPayOn,
            ],
            'method' => [
                'icon' => $isDirectDebit ? 'bank' : 'card',
                'label' => (string) data_get($billing, 'payment_method_label'),
                'status' => $methodStatus,
                'sub' => $methodSub,
                'reference' => $this->mandateReference($base),
            ],
            'alert' => $actionRequired ? [
                'copy' => trim((string) (data_get($billing, 'action_reason')
                    ?: __('member_portal.billing.action_required_fallback'))),
            ] : null,
            'address' => $addressLines !== [] ? [
                'title' => __('member_portal.billing.billing_address'),
                'lines' => $addressLines,
            ] : null,
            'cta' => $cta,
            'setup_copy' => $this->setupCopy($setupState),
            'available_methods' => $this->availableMethodChips($base),
            'secure_note' => __('member_portal.billing.secure_note'),
        ];
    }

    private function setupCopy(string $setupState): ?string
    {
        return match ($setupState) {
            'renewal_payment' => __('member_portal.billing.renewal_payment_copy'),
            'mandate_setup' => __('member_portal.billing.mandate_setup_copy'),
            'healthy' => __('member_portal.billing.gocardless_healthy'),
            'paused' => __('member_portal.billing.paused_copy'),
            'card_subscription' => __('member_portal.billing.card_subscription_copy'),
            'unpaid' => __('member_portal.billing.switch_not_paid'),
            'cancelled' => __('member_portal.billing.renewal_cancelled'),
            'unavailable' => __('member_portal.billing.self_service_unavailable'),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $base
     */
    private function mandateReference(array $base): ?string
    {
        $reference = trim((string) data_get($base, 'billing_profile.mandate_reference', ''));

        return $reference !== '' ? $reference : null;
    }

    /**
     * @return array<int, string>
     */
    private function billingAddressLines(User $member): array
    {
        $cityLine = trim(implode(', ', array_filter([
            trim((string) $member->city),
            trim((string) $member->county),
        ], fn (string $part) => $part !== '')));

        $lastLine = trim(implode(', ', array_filter([
            trim((string) $member->postcode),
            trim((string) $member->country),
        ], fn (string $part) => $part !== '')));

        return array_values(array_filter([
            trim((string) $member->address_line_1),
            trim((string) $member->address_line_2),
            $cityLine,
            $lastLine,
        ], fn (string $line) => $line !== ''));
    }

    /**
     * @param array<string, mixed> $base
     * @return array<int, array<string, mixed>>
     */
    private function availableMethodChips(array $base): array
    {
        return collect((array) data_get($base, 'payment_methods', []))
            ->map(fn (array $method) => [
                'key' => (string) data_get($method, 'key', ''),
                'label' => (string) data_get($method, 'label', ''),
            ])
            ->filter(fn (array $method) => $method['label'] !== '')
            ->values()
            ->all();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Payment>
     */
    private function latestPayments(User $member): \Illuminate\Support\Collection
    {
        return $member->payments()
            ->orderByDesc('processed_at')
            ->orderByDesc('scheduled_date')
            ->orderByDesc('id')
            ->limit(4)
            ->get();
    }

    /**
     * @param \Illuminate\Support\Collection<int, Payment> $latestPayments
     * @return array<string, mixed>|null
     */
    private function lastPaymentBanner(\Illuminate\Support\Collection $latestPayments): ?array
    {
        $latest = $latestPayments->first();
        if (!$latest instanceof Payment) {
            return null;
        }

        if ($latest->isFailed()) {
            return [
                'tone' => 'warn',
                'title' => __('member_portal.billing.last_payment_failed'),
                'amount' => $this->paymentAmountLabel($latest),
                'copy' => trim((string) $latest->failure_reason) !== ''
                    ? (string) $latest->failure_reason
                    : __('member_portal.billing.last_payment_failed_help'),
            ];
        }

        $latestSucceeded = $latestPayments->first(fn (Payment $payment) => $payment->isSuccessful());
        if (!$latestSucceeded instanceof Payment) {
            return null;
        }

        $paidAt = $latestSucceeded->processed_at ?? $latestSucceeded->scheduled_date;

        return [
            'tone' => 'ok',
            'title' => __('member_portal.billing.last_payment_successful'),
            'amount' => $this->paymentAmountLabel($latestSucceeded),
            'copy' => $paidAt !== null
                ? __('member_portal.billing.paid_on', ['date' => $paidAt->translatedFormat('j M Y')])
                : null,
        ];
    }

    /**
     * @param \Illuminate\Support\Collection<int, Payment> $latestPayments
     * @return array<string, mixed>
     */
    private function historyRail(\Illuminate\Support\Collection $latestPayments): array
    {
        return [
            'title' => __('member_portal.dashboard.billing_history'),
            'view_all_label' => __('member_portal.billing.view_full_history'),
            'empty' => __('member_portal.billing.no_payments'),
            'items' => $latestPayments
                ->take(3)
                ->map(fn (Payment $payment) => [
                    'date_label' => ($payment->processed_at ?? $payment->scheduled_date)?->translatedFormat('j M Y')
                        ?? __('member_portal.dashboard.pending_date'),
                    'copy' => __('member_portal.billing.payment_of', [
                        'amount' => $this->paymentAmountLabel($payment),
                    ]),
                    'status' => $this->statusChip($payment),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapPaymentRow(Payment $payment): array
    {
        $date = $payment->processed_at ?? $payment->scheduled_date;
        $reference = trim((string) $payment->payment_reference);

        return [
            'id' => $payment->id,
            'reference' => $reference !== '' ? $reference : '#' . $payment->id,
            'date_label' => $date?->translatedFormat('j M Y') ?? __('member_portal.dashboard.pending_date'),
            'description' => $this->paymentDescription($payment),
            'amount_label' => $this->paymentAmountLabel($payment),
            'status' => $this->statusChip($payment),
            'receipt_url' => $payment->isSuccessful() || $payment->isRefunded()
                ? $this->shell->routePath('member.billing.receipt', ['payment' => $payment->id])
                : null,
        ];
    }

    private function paymentDescription(Payment $payment): string
    {
        $planName = trim((string) data_get($payment->metadata, 'plan_name', ''));
        if ($planName === '') {
            $planName = trim((string) $payment->membership?->membershipPlan?->name);
        }

        $date = $payment->processed_at ?? $payment->scheduled_date;
        if ($planName !== '' && $date !== null) {
            return $planName . ' – ' . $date->translatedFormat('M Y');
        }

        if ($planName !== '') {
            return $planName;
        }

        return $this->methodLabel((string) $payment->payment_method);
    }

    private function methodLabel(string $method): string
    {
        return match ($method) {
            'direct_debit' => __('member_portal.billing.method_direct_debit'),
            'bank_transfer' => __('member_portal.billing.method_bank_transfer'),
            'cash' => __('member_portal.billing.method_cash'),
            default => __('member_portal.billing.method_card'),
        };
    }

    /**
     * @return array{label: string, tone: string}
     */
    private function statusChip(Payment $payment): array
    {
        $status = strtolower(trim((string) $payment->status));

        return match ($status) {
            'succeeded' => ['label' => __('member_portal.billing.status_paid'), 'tone' => 'ok'],
            'failed' => ['label' => __('member_portal.billing.status_failed'), 'tone' => 'warn'],
            'refunded' => ['label' => __('member_portal.billing.status_refunded'), 'tone' => 'muted'],
            'cancelled' => ['label' => __('member_portal.billing.status_cancelled'), 'tone' => 'muted'],
            'processing' => ['label' => __('member_portal.billing.status_processing'), 'tone' => 'muted'],
            default => ['label' => __('member_portal.billing.status_pending'), 'tone' => 'muted'],
        };
    }

    private function paymentAmountLabel(Payment $payment): string
    {
        return $this->money((float) $payment->amount, strtoupper(trim((string) $payment->currency)) ?: 'GBP');
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $billing
     * @return array<string, mixed>
     */
    private function detailsPanel(User $member, array $base, array $billing): array
    {
        $membership = $member->activeMembership()->with('membershipPlan')->first();

        // One answer everywhere on the page: the membership's own renewal
        // mode, not whatever a provider subscription happens to say.
        $renewalValue = null;
        if ($membership instanceof Membership && $membership->membershipPlan && !$membership->membershipPlan->isOneOff()) {
            $method = $this->methodOnFile($membership);
            $renewalValue = $membership->auto_renew
                ? ($method
                    ? __('member_portal.billing.renewal_current_automatic', ['method' => $this->methodOnFileLabel($method)])
                    : __('member_portal.billing.on'))
                : __('member_portal.billing.renewal_at_gym');
        }

        $rows = array_values(array_filter([
            [
                'key' => 'method',
                'icon' => 'card',
                'label' => __('member_portal.billing.payment_method'),
                'value' => (string) data_get($billing, 'payment_method_label'),
            ],
            $renewalValue !== null ? [
                'key' => 'auto_renew',
                'icon' => 'clock',
                'label' => __('member_portal.billing.auto_renew'),
                'value' => $renewalValue,
            ] : null,
            [
                'key' => 'currency',
                'icon' => 'globe',
                'label' => __('member_portal.billing.currency'),
                'value' => $this->memberCurrency($member),
            ],
            $this->mandateReference($base) !== null ? [
                'key' => 'mandate',
                'icon' => 'shield',
                'label' => __('member_portal.billing.mandate_reference'),
                'value' => $this->mandateReference($base),
            ] : null,
        ]));

        return [
            'title' => __('member_portal.billing.details_title'),
            'rows' => $rows,
            'manage' => (bool) data_get($billing, 'show_setup_cta', false) ? [
                'label' => __('member_portal.billing.details_manage'),
                'href' => (string) data_get($billing, 'setup_path'),
            ] : null,
        ];
    }

    /**
     * How the next period gets paid, and the switch between automatic and
     * at-the-gym for members whose plan lets them choose.
     *
     * @param array<string, mixed> $base
     * @return array<string, mixed>|null
     */
    private function renewalPanel(User $member, array $base): ?array
    {
        $membership = $member->activeMembership()->with(['membershipPlan', 'gym', 'user'])->first();
        if (!$membership instanceof Membership || !$membership->membershipPlan) {
            return null;
        }

        $plan = $membership->membershipPlan;
        if ($plan->isOneOff()) {
            return null;
        }

        $preferences = app(MembershipRenewalPreferenceService::class);
        $stripe = app(StripeMemberBillingService::class);
        $gym = $member->gym;

        $method = $this->methodOnFile($membership);
        $methodLabel = $method ? $this->methodOnFileLabel($method) : null;
        $currency = strtoupper((string) ($plan->currency ?: $this->memberCurrency($member)));
        // What the nightly run takes: a contract keeps its signed price.
        $amount = $this->money(MembershipRenewalChargeService::renewalPrice($membership, $plan), $currency);
        $period = $this->periodWord($plan);
        // Cancelled at the end of the period: only staff can take that back.
        $lockedReason = $preferences->cancelledNotice($membership) ?? $preferences->lockedReason($membership);
        $mode = $membership->renewalMode();
        // A missed payment has to be paid before a switch to paying at the
        // gym is allowed, so the choice is not offered until it is.
        if ($lockedReason === null && $mode === Membership::RENEWAL_MODE_AUTOMATIC) {
            $lockedReason = $preferences->owedPaymentNotice($membership);
        }
        // Paid at the gym: paid up to the end date. The next billing date is
        // still the one from the day the membership was sold.
        $nextDue = ($mode === Membership::RENEWAL_MODE_AT_GYM
            ? $membership->end_date
            : ($membership->next_billing_date ?? $membership->end_date))?->translatedFormat('j M Y');

        $summary = [];
        if ($plan->isContract()) {
            $contractEnd = $membership->minimumContractEndDate()?->translatedFormat('j M Y') ?? '';
            $summary[] = $methodLabel
                ? __('member_portal.billing.renewal_contract', ['date' => $contractEnd, 'amount' => $amount, 'method' => $methodLabel, 'period' => $period])
                : __('member_portal.billing.renewal_contract_no_method', ['date' => $contractEnd, 'amount' => $amount, 'period' => $period]);
            $summary[] = $plan->endsAfterContract()
                ? __('member_portal.billing.renewal_contract_then_ends')
                : __('member_portal.billing.renewal_contract_then_monthly');
        } elseif ($mode === Membership::RENEWAL_MODE_AUTOMATIC) {
            $summary[] = $methodLabel
                ? __('member_portal.billing.renewal_current_automatic', ['method' => $methodLabel])
                : __('member_portal.billing.renewal_current_automatic_no_method');
            if ($nextDue) {
                $summary[] = __('member_portal.billing.renewal_next_due', ['date' => $nextDue]);
            }
        } else {
            $summary[] = __('member_portal.billing.renewal_current_at_gym', ['period' => $period]);
            if ($nextDue) {
                $summary[] = __('member_portal.billing.renewal_paid_until', ['date' => $nextDue]);
            }
        }

        $canSaveCard = $gym !== null
            && $stripe->isAvailableForGym($gym)
            && $gym->getSetting('payments.billing.store_cards', true) !== false;
        // Not while a Stripe subscription bills them: the switch is refused,
        // as a Direct Debit on top would charge them twice. Nor on a
        // membership cancelled at the end of its period, which it restarted.
        $canDirectDebit = (bool) data_get($base, 'gocardless.is_available', false)
            && !(bool) data_get($base, 'card_subscription.is_live', false)
            && $membership->directDebitSwitchBlock() === null;

        return [
            'title' => __('member_portal.billing.renewal_title'),
            'summary' => $summary,
            'mode' => $mode,
            'is_contract' => $plan->isContract(),
            'can_choose' => $lockedReason === null,
            'locked_reason' => $lockedReason,
            'options' => [
                [
                    'mode' => Membership::RENEWAL_MODE_AUTOMATIC,
                    'label' => __('member_portal.billing.renewal_automatic'),
                    'hint' => $methodLabel
                        ? __('member_portal.billing.renewal_automatic_hint', ['amount' => $amount, 'method' => $methodLabel])
                        : __('member_portal.billing.renewal_automatic_hint_no_method', ['amount' => $amount]),
                ],
                [
                    'mode' => Membership::RENEWAL_MODE_AT_GYM,
                    'label' => __('member_portal.billing.renewal_at_gym'),
                    'hint' => __('member_portal.billing.renewal_at_gym_hint', ['period' => $period]),
                ],
            ],
            'has_payment_method' => $method !== null,
            'method_label' => $methodLabel,
            'add_method' => [
                'title' => $method
                    ? __('member_portal.billing.renewal_change_method')
                    : __('member_portal.billing.renewal_add_method_title'),
                'card' => $canSaveCard ? [
                    'label' => __('member_portal.billing.renewal_add_card'),
                    'endpoint' => $this->shell->routePath('member.billing.card.setup'),
                ] : null,
                'direct_debit' => $canDirectDebit ? [
                    'label' => __('member_portal.billing.renewal_add_direct_debit'),
                    'href' => $this->shell->routePath('member.billing.setup.show'),
                ] : null,
                'none_copy' => (!$canSaveCard && !$canDirectDebit)
                    ? __('member_portal.billing.renewal_no_provider')
                    : null,
            ],
            'endpoint' => $this->shell->routePath('member.billing.renewal.update'),
            'strings' => [
                'save' => __('member_portal.billing.renewal_save'),
                'saving' => __('member_portal.billing.renewal_saving'),
                'saved' => __('member_portal.billing.renewal_saved'),
                'error' => __('member_portal.billing.renewal_error'),
            ],
        ];
    }

    /**
     * The red box at the top when the last payment did not go through.
     *
     * @return array<string, mixed>|null
     */
    private function pastDueBanner(User $member): ?array
    {
        $membership = $member->activeMembership()->with(['membershipPlan', 'gym'])->first();
        if (!$membership instanceof Membership || !$membership->isPastDue()) {
            return null;
        }

        $billingState = app(MembershipBillingStateService::class);
        $open = $billingState->latestOpenRecurringPayment($membership);
        $currency = strtoupper((string) ($open?->currency ?: $membership->membershipPlan?->currency ?: $this->memberCurrency($member)));
        $amount = $this->money((float) ($open?->amount ?? $membership->membershipPlan?->price ?? 0), $currency);
        $date = $membership->past_due_since?->translatedFormat('j M Y');
        $reason = trim((string) $membership->last_payment_failure_reason);
        $reason = $reason !== '' ? rtrim($reason, '.') : __('member_portal.billing.status_failed');

        // The retry for this period is already with the bank. Offering Pay
        // now then charged the member twice for it.
        if ($this->builder->paymentOnItsWay($membership) !== null) {
            return [
                'title' => __('member_portal.billing.past_due_title'),
                'copy' => __('member_portal.billing.past_due_retry_on_its_way', ['amount' => $amount]),
                'blocked_copy' => __('member_portal.billing.past_due_blocked'),
                'pay_now' => null,
                'unavailable_copy' => null,
            ];
        }

        $gym = $member->gym;
        $canPayOnline = $gym !== null && app(StripeMemberBillingService::class)->isAvailableForGym($gym);

        return [
            'title' => __('member_portal.billing.past_due_title'),
            'copy' => $date
                ? __('member_portal.billing.past_due_copy', ['amount' => $amount, 'date' => $date, 'reason' => $reason])
                : __('member_portal.billing.past_due_copy_no_date', ['amount' => $amount, 'reason' => $reason]),
            'blocked_copy' => __('member_portal.billing.past_due_blocked'),
            'pay_now' => $canPayOnline ? [
                'label' => __('member_portal.billing.pay_now'),
                'endpoint' => $this->shell->routePath('member.billing.pay-outstanding'),
                'save_card_label' => __('member_portal.billing.pay_now_save_card'),
            ] : null,
            'unavailable_copy' => $canPayOnline ? null : __('member_portal.billing.pay_now_unavailable'),
        ];
    }

    /**
     * What renewals are taken from. A Stripe subscription from a website
     * signup charges its own card even when no card was saved here, so the
     * member is not told there is nothing on file and asked to add one.
     *
     * @return array{provider: string, label: string, profile: \App\Models\MemberBillingProfile}|null
     */
    private function methodOnFile(Membership $membership): ?array
    {
        $method = app(MembershipBillingStateService::class)->paymentMethodOnFile($membership);
        if ($method !== null) {
            return $method;
        }

        $subscription = app(StripeMemberBillingService::class)
            ->liveSubscriptionProfile((int) $membership->gym_id, (int) $membership->user_id);

        return $subscription !== null
            ? ['provider' => 'stripe', 'label' => 'your saved card', 'profile' => $subscription]
            : null;
    }

    /**
     * @param array{provider: string, label: string} $method
     */
    private function methodOnFileLabel(array $method): string
    {
        return $method['provider'] === 'stripe'
            ? __('member_portal.billing.method_saved_card')
            : __('member_portal.billing.method_direct_debit');
    }

    private function periodWord(MembershipPlan $plan): string
    {
        return match (MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period)) {
            'daily' => __('member_portal.billing.day'),
            'weekly' => __('member_portal.billing.week'),
            'yearly' => __('member_portal.billing.year'),
            default => __('member_portal.billing.month'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function helpPanel(): array
    {
        return [
            'title' => __('member_portal.billing.help_title'),
            'actions' => array_values(array_filter([
                [
                    'key' => 'contact',
                    'icon' => 'headset',
                    'label' => __('member_portal.billing.help_contact'),
                    'href' => $this->shell->routePath('member.support.create')
                        ?? $this->shell->routePath('member.support.index'),
                ],
                [
                    'key' => 'cases',
                    'icon' => 'list',
                    'label' => __('member_portal.billing.help_cases'),
                    'href' => $this->shell->routePath('member.support.index'),
                ],
            ], fn (array $action) => $action['href'] !== null)),
        ];
    }

    private function billingPeriodLabel(string $billingDescription): ?string
    {
        $normalized = strtolower(trim($billingDescription));
        if ($normalized === '') {
            return null;
        }

        return match ($normalized) {
            'month' => __('member_portal.billing.per_month'),
            'week' => __('member_portal.billing.per_week'),
            'year' => __('member_portal.billing.per_year'),
            'day' => __('member_portal.billing.per_day'),
            'one-off' => __('member_portal.card.type_one_off'),
            default => $normalized,
        };
    }

    private function memberCurrency(User $member): string
    {
        $currency = strtoupper(trim((string) ($member->gym?->currency ?? '')));

        return $currency !== '' ? $currency : 'GBP';
    }

    private function money(float $amount, string $currency): string
    {
        $symbol = match ($currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $currency . ' ',
        };
        $formatted = $symbol . number_format(abs($amount), 2);

        return $amount < 0 ? '-' . $formatted : $formatted;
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
     * @return array<string, string>
     */
    private function strings(): array
    {
        return [
            'load_more' => __('member_portal.billing.load_more'),
            'loading' => __('member_portal.visits.loading'),
            'load_error' => __('member_portal.billing.load_error'),
            'no_payments' => __('member_portal.billing.no_payments'),
            'col_reference' => __('member_portal.billing.col_reference'),
            'col_date' => __('member_portal.billing.col_date'),
            'col_description' => __('member_portal.billing.col_description'),
            'col_amount' => __('member_portal.billing.col_amount'),
            'col_status' => __('member_portal.billing.col_status'),
            'col_action' => __('member_portal.billing.col_action'),
            'view_receipt' => __('member_portal.billing.view_receipt'),
        ];
    }
}
