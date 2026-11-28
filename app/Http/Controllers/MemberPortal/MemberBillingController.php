<?php

namespace App\Http\Controllers\MemberPortal;

use App\Exceptions\MemberHasPausedMembershipException;
use App\Exceptions\MembershipException;
use App\Http\Controllers\Controller;
use App\Http\Requests\MemberPortal\StartBillingIntentRequest;
use App\Models\MembershipPlan;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\MemberBillingPayload;
use App\Services\MemberBillingSetupPayload;
use App\Services\MemberPayNowRecorder;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipRenewalPreferenceService;
use App\Services\PaymentService;
use App\Services\StripeMemberBillingService;
use App\Services\TenantContext;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MemberBillingController extends Controller
{
    public function show(Request $request, MemberBillingPayload $payload): View
    {
        $billing = $payload->build($request->user());

        // A one-line result of whatever the member just did (saved a card,
        // paid, cancelled a checkout), carried through the redirect.
        $status = trim((string) $request->session()->get('billing_status', ''));
        $billing['flash'] = [
            'notice' => $status !== '' && Lang::has('member_portal.billing.'.$status)
                ? __('member_portal.billing.'.$status)
                : null,
            'error' => $request->session()->get('errors')?->first('billing') ?: null,
        ];

        return view('member-portal.billing', [
            'billingPayload' => $billing,
        ]);
    }

    /**
     * The member chose how their rolling membership is paid next time.
     */
    public function updateRenewal(Request $request, MembershipRenewalPreferenceService $preferences): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in([Membership::RENEWAL_MODE_AUTOMATIC, Membership::RENEWAL_MODE_AT_GYM])],
        ]);

        $membership = $this->currentMembershipFor($request->user());
        if (!$membership) {
            return $this->renewalResponse($request, false, __('member_portal.billing.renewal_error'), 422);
        }

        try {
            $result = $preferences->setMode(
                $membership,
                (string) $validated['mode'],
                MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL,
            );
        } catch (ValidationException $e) {
            $message = (string) (collect($e->errors())->flatten()->first() ?: __('member_portal.billing.renewal_error'));

            return $this->renewalResponse($request, false, $message, 422);
        }

        return $this->renewalResponse($request, true, (string) $result['message'], 200, [
            'mode' => $result['mode'],
            'needs_payment_method' => (bool) $result['needs_payment_method'],
        ]);
    }

    /**
     * Save a card for automatic renewals: off to Stripe Checkout (setup mode)
     * on the gym's account, back to cardReturn.
     */
    public function startCardSetup(Request $request, StripeMemberBillingService $stripe): JsonResponse|RedirectResponse
    {
        $member = $request->user();
        $gym = $member?->gym;

        if (!$member || !$gym || !$stripe->isAvailableForGym($gym)) {
            return redirect()->route('member.billing')->withErrors([
                'billing' => __('member_portal.billing.renewal_no_provider'),
            ]);
        }

        try {
            $session = $stripe->createCardSetupSession(
                $gym,
                $member,
                route('member.billing.card.return', ['setup' => 1]).'&session_id={CHECKOUT_SESSION_ID}',
                route('member.billing.card.return', ['cancelled' => 1]),
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('member.billing')->withErrors([
                'billing' => __('member_portal.billing.card_not_saved'),
            ]);
        }

        if (trim($session['url']) === '') {
            return redirect()->route('member.billing')->withErrors([
                'billing' => __('member_portal.billing.card_not_saved'),
            ]);
        }

        if ($request->wantsJson()) {
            return response()->json(['redirect' => $session['url']]);
        }

        return redirect()->away($session['url']);
    }

    /**
     * Pay a missed membership payment now, by card, through Stripe Checkout.
     */
    public function startPayOutstanding(
        Request $request,
        StripeMemberBillingService $stripe,
        MembershipBillingStateService $billingState,
        MemberPortalViewModelBuilder $portal,
    ): JsonResponse|RedirectResponse {
        $member = $request->user();
        $gym = $member?->gym;
        $membership = $this->currentMembershipFor($member);

        if (!$membership || !$membership->isPastDue()) {
            return redirect()->route('member.billing')->withErrors([
                'billing' => __('member_portal.billing.all_up_to_date'),
            ]);
        }

        // The retry for this period is already with the bank. Paying again
        // here would take the money twice; see paymentOnItsWay().
        if ($portal->paymentOnItsWay($membership) !== null) {
            return redirect()->route('member.billing')->withErrors([
                'billing' => __('member_portal.billing.pay_now_on_its_way'),
            ]);
        }

        if (!$gym || !$stripe->isAvailableForGym($gym)) {
            return redirect()->route('member.billing')->withErrors([
                'billing' => __('member_portal.billing.pay_now_unavailable'),
            ]);
        }

        $open = $billingState->latestOpenRecurringPayment($membership);
        $amount = $open ? (float) $open->amount : (float) ($membership->membershipPlan?->price ?? 0);
        $currency = strtoupper((string) ($open?->currency ?: $membership->membershipPlan?->currency ?: 'GBP'));

        if ($amount <= 0) {
            return redirect()->route('member.billing')->withErrors([
                'billing' => __('member_portal.billing.all_up_to_date'),
            ]);
        }

        try {
            $session = $stripe->createPayNowSession(
                $membership,
                $amount,
                $currency,
                route('member.billing.card.return', ['pay' => 1]).'&session_id={CHECKOUT_SESSION_ID}',
                route('member.billing.card.return', ['cancelled' => 1]),
                $request->boolean('save_card'),
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('member.billing')->withErrors([
                'billing' => __('member_portal.billing.pay_now_unavailable'),
            ]);
        }

        if (trim($session['url']) === '') {
            return redirect()->route('member.billing')->withErrors([
                'billing' => __('member_portal.billing.pay_now_unavailable'),
            ]);
        }

        if ($request->wantsJson()) {
            return response()->json(['redirect' => $session['url']]);
        }

        return redirect()->away($session['url']);
    }

    /**
     * Back from Stripe Checkout: a saved card, a payment, or a cancelled
     * checkout. Each is recorded once however many times the page is loaded.
     */
    public function cardReturn(
        Request $request,
        StripeMemberBillingService $stripe,
        MembershipBillingStateService $billingState,
        MembershipRenewalChargeService $charges,
    ): RedirectResponse {
        $member = $request->user();
        $gym = $member?->gym;

        if ($request->boolean('cancelled')) {
            return redirect()->route('member.billing')->with('billing_status', 'checkout_cancelled');
        }

        $sessionId = trim((string) $request->query('session_id', ''));
        if (!$member || !$gym || $sessionId === '') {
            return redirect()->route('member.billing');
        }

        if ($request->boolean('setup')) {
            try {
                $stripe->completeCardSetup($gym, $member, $sessionId);
            } catch (\Throwable $e) {
                report($e);

                return redirect()->route('member.billing')->withErrors([
                    'billing' => __('member_portal.billing.card_not_saved'),
                ]);
            }

            $membership = $this->currentMembershipFor($member);
            if ($membership) {
                $billingState->clearPaymentMethodRequired($membership);

                // Owed a period? Take it now there is a card to take it from.
                if ($membership->fresh()?->isPastDue() && $membership->auto_renew) {
                    $charges->retryOutstanding($membership->fresh(['membershipPlan', 'user', 'gym']), force: true);
                }
            }

            return redirect()->route('member.billing')->with('billing_status', 'card_saved');
        }

        if ($request->boolean('pay')) {
            try {
                $verified = $stripe->verifyPayNowSession($gym, $member, $sessionId);
            } catch (\Throwable $e) {
                report($e);

                return redirect()->route('member.billing')->withErrors([
                    'billing' => __('member_portal.billing.pay_now_unavailable'),
                ]);
            }

            $membership = Membership::query()
                ->where('gym_id', (int) $gym->id)
                ->where('user_id', (int) $member->id)
                ->where('id', (int) $verified['membership_id'])
                ->with('membershipPlan')
                ->first();

            if (!$membership) {
                return redirect()->route('member.billing');
            }

            // Stripe's webhook may have recorded this payment already, for a
            // member who took a while to come back; then there is nothing to add.
            $payment = app(MemberPayNowRecorder::class)->record($membership, $verified);

            if (!$payment) {
                return redirect()->route('member.billing')->with('billing_status', 'pay_now_already_recorded');
            }

            return redirect()->route('member.billing')->with('billing_status', 'pay_now_recorded');
        }

        return redirect()->route('member.billing');
    }

    private function currentMembershipFor(?User $member): ?Membership
    {
        if (!$member) {
            return null;
        }

        $membership = $member->activeMembership()->with(['membershipPlan', 'gym', 'user'])->first();

        return $membership instanceof Membership ? $membership : null;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function renewalResponse(Request $request, bool $ok, string $message, int $status, array $extra = []): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(array_merge(['success' => $ok, 'message' => $message], $extra), $status);
        }

        if ($ok) {
            return redirect()->route('member.billing')->with('billing_status', 'renewal_saved');
        }

        return redirect()->route('member.billing')->withErrors(['billing' => $message]);
    }

    /**
     * One page of the payments table for the React page's "Load more".
     */
    public function data(Request $request, MemberBillingPayload $payload): JsonResponse
    {
        return response()->json(
            $payload->paymentsPage($request->user(), max(1, (int) $request->integer('page', 1)))
        );
    }

    /**
     * A printable receipt for one of the member's own payments, opened in
     * its own tab. Mirrors the staff receipt but is scoped to the member.
     */
    public function receipt(Request $request, Payment $payment, PaymentService $paymentService): View
    {
        $member = $request->user();

        abort_unless(
            (int) $payment->user_id === (int) $member->id
            && (int) $payment->gym_id === (int) $member->gym_id,
            404
        );

        TenantContext::applyGymTimezoneByGymId((int) $member->gym_id);

        return view('payments.receipt', [
            'payment' => $payment,
            'receipt' => $paymentService->generateReceipt($payment),
        ]);
    }

    public function setup(
        Request $request,
        MemberBillingSetupPayload $payload,
        StripeMemberBillingService $stripe,
        GoCardlessBillingService $billingService,
        PaymentMethodAvailabilityService $paymentAvailability,
    ): View|RedirectResponse
    {
        $member = $request->user();
        $planId = (int) $request->integer('plan');
        $selectedPlan = $this->resolveSelectedPlanForMember($member, $planId);

        // The Direct Debit switch page would only end in start() refusing
        // it, so say why straight away.
        $switchMembership = $planId > 0 ? null
            : ($this->resolveMembership($member?->activeMembership()->first())
                ?? $this->resolveMembership($member?->latestMembership()->first()));
        if ($switchMembership && ($refusal = $this->switchRefusal($switchMembership, $stripe)) !== null) {
            return redirect()
                ->route('member.billing')
                ->withErrors([
                    'billing' => $refusal,
                ]);
        }

        // Told straight away, not after "Continue to secure checkout": the
        // website sends an existing member here with the plan they picked.
        if ($selectedPlan !== null && $member?->gym
            && ($refusal = $billingService->portalPlanPurchaseRefusal($member->gym, $member)) !== null) {
            return redirect()
                ->route('member.billing')
                ->withErrors(['billing' => $refusal]);
        }

        if ($planId > 0 && $selectedPlan === null) {
            // They followed a link to a plan the gym will not sell them. Two
            // different things can be wrong: the plan has gone, or it is on
            // sale but not to them. refusedPlanMessage() says which.
            //
            // Send them back to billing with the reason. Staying on this page
            // would drop them into Direct Debit mode, where the one prominent
            // button starts a mandate switch on their current membership
            // instead of retrying the plan they asked for.
            return redirect()
                ->route('member.billing')
                ->withErrors([
                    'billing' => $this->refusedPlanMessage($member, $planId),
                ]);
        }

        // This page only hands off to GoCardless. At a gym that does not
        // take Direct Debit here its one button always ended in start()
        // refusing, so a member the website sent to buy a plan (the gym
        // sells by card or at the counter) is told where they can buy it.
        if ($member?->gym && !$paymentAvailability->methodIsAvailable($member->gym, PaymentSurface::MEMBER_PORTAL, 'gocardless')) {
            return redirect()
                ->route('member.billing')
                ->withErrors([
                    'billing' => $selectedPlan !== null
                        ? $selectedPlan->name.' cannot be bought online from your account. To buy it, ask at reception.'
                        : 'Direct Debit setup is not available right now.',
                ]);
        }

        return view('member-portal.billing-setup', [
            'billingSetupPayload' => $payload->build(
                $member,
                $selectedPlan,
                $request->session()->get('errors')?->first('billing') ?: null
            ),
        ]);
    }

    public function start(
        StartBillingIntentRequest $request,
        GoCardlessBillingService $billingService,
        PaymentMethodAvailabilityService $paymentAvailability,
        StripeMemberBillingService $stripe,
    ): RedirectResponse
    {
        $member = $request->user();

        if (!$member || !$member->gym || !$paymentAvailability->methodIsAvailable($member->gym, PaymentSurface::MEMBER_PORTAL, 'gocardless')) {
            return redirect()
                ->route('member.billing')
                ->withErrors([
                    'billing' => 'Direct Debit setup is not available right now.',
                ]);
        }

        $planId = (int) $request->integer('plan_id');
        if ($planId > 0) {
            $plan = $this->resolveSelectedPlanForMember($member, $planId);
            if (!$plan) {
                // Same two refusals as setup(), same wording, and the same
                // landing page. Sending them back to the setup page would only
                // bounce them here anyway.
                return redirect()
                    ->route('member.billing')
                    ->withErrors([
                        'billing' => $this->refusedPlanMessage($member, $planId),
                    ]);
            }

            try {
                $intent = $billingService->startMemberPortalPlanPurchase(
                    $member->gym,
                    $member,
                    $plan,
                    $request->getHost(),
                    [
                        'return_path' => route('member.billing', absolute: false),
                    ]
                );
            } catch (MembershipException $e) {
                return redirect()
                    ->route('member.billing')
                    ->withErrors([
                        // The paused refusal is written for staff; the member
                        // is told what they can do about it.
                        'billing' => $e instanceof MemberHasPausedMembershipException
                            ? __('website.notices.membership_paused')
                            : $e->getMessage(),
                    ]);
            }
            $authorisationUrl = trim((string) data_get($intent->metadata, 'authorisation_url', ''));

            if ($authorisationUrl === '') {
                return redirect()
                    ->route('member.billing.setup.show', ['plan' => $plan->id])
                    ->withErrors([
                        'billing' => 'We could not start your secure checkout right now.',
                    ]);
            }

            return redirect()->away($authorisationUrl);
        }

        $membership = $this->resolveMembership($member?->activeMembership()->with('membershipPlan')->first())
            ?? $this->resolveMembership($member?->latestMembership()->with('membershipPlan')->first());

        if (!$membership) {
            return redirect()
                ->route('member.billing')
                ->withErrors([
                    'billing' => 'We could not find a membership to move onto Direct Debit.',
                ]);
        }

        if (($refusal = $this->switchRefusal($membership, $stripe)) !== null) {
            return redirect()
                ->route('member.billing')
                ->withErrors([
                    'billing' => $refusal,
                ]);
        }

        // GoCardless can refuse or be unreachable: the member is sent back
        // with the message below instead of a 500.
        try {
            $intent = $billingService->startMemberSwitchToDirectDebit($membership, $request->getHost());
        } catch (\Throwable $e) {
            report($e);
            $intent = null;
        }
        $authorisationUrl = trim((string) data_get($intent?->metadata, 'authorisation_url', ''));

        if ($authorisationUrl === '') {
            return redirect()
                ->route('member.billing')
                ->withErrors([
                    'billing' => 'We could not start your Direct Debit setup right now.',
                ]);
        }

        return redirect()->away($authorisationUrl);
    }

    private function resolveMembership(mixed $membership): ?Membership
    {
        return $membership instanceof Membership ? $membership : null;
    }

    /**
     * Why this membership cannot be moved onto Direct Debit from the portal,
     * or null when it can.
     */
    private function switchRefusal(Membership $membership, StripeMemberBillingService $stripe): ?string
    {
        // Finishing the switch marks the membership active and charges for
        // the period its old due date says is owed. On a paused membership
        // that ended the freeze mid-way and charged the member for it, and
        // the pause was never closed off. The gym restarts a pause.
        if ($membership->isPaused()) {
            return __('website.notices.membership_paused');
        }

        // The switch takes nothing when the next payment is not due yet, so
        // it is not how an unpaid membership starts, and a membership the gym
        // cancelled is the gym's to bring back.
        $block = $membership->directDebitSwitchBlock();
        if ($block === 'unpaid') {
            return __('member_portal.billing.switch_not_paid');
        }
        if ($block !== null) {
            return app(MembershipRenewalPreferenceService::class)->cancelledNotice($membership)
                ?? __('member_portal.billing.renewal_cancelled');
        }

        // A member billed by a Stripe subscription (a recurring plan bought
        // on the gym's website) keeps being charged by Stripe. Nothing on the
        // switch stops that subscription, so a Direct Debit on top charged
        // them twice every period. Moving them over is left to the gym, who
        // can stop the card subscription first.
        if ($stripe->liveSubscriptionProfile((int) $membership->gym_id, (int) $membership->user_id) !== null) {
            return __('member_portal.billing.switch_card_subscription');
        }

        return null;
    }

    /**
     * The plan the member picked, if their own gym still sells it to them.
     *
     * A gym that charges women and men differently sells a plan for each, and a
     * plan for one is not on offer to a member the gym has recorded as the
     * other. Members with no gender recorded are refused nothing: most members
     * signed up at the kiosk, on the website or by import, and none of those
     * asked.
     */
    private function resolveSelectedPlanForMember(?User $member, int $planId): ?MembershipPlan
    {
        $plan = $this->planOnSaleAtMemberGym($member, $planId);

        if ($plan === null) {
            return null;
        }

        return $plan->matchesGender($member?->gender) ? $plan : null;
    }

    /**
     * The plan the member picked if their gym still sells it at all, whoever
     * it is for. Only refusedPlanMessage() reads it without the gender check,
     * so it can tell a plan that has gone from one that is not for them.
     */
    private function planOnSaleAtMemberGym(?User $member, int $planId): ?MembershipPlan
    {
        $gymId = (int) ($member?->gym_id ?? 0);
        if ($gymId <= 0 || $planId <= 0) {
            return null;
        }

        $plan = MembershipPlan::query()
            ->where('id', $planId)
            ->where('gym_id', $gymId)
            ->where('is_active', true)
            ->where('is_visible', true)
            ->whereNull('deleted_at')
            ->first();

        return $plan instanceof MembershipPlan ? $plan : null;
    }

    /**
     * Why the member cannot have the plan they asked for. A plan that no
     * longer resolves is gone; a plan that resolves is on sale and it is the
     * member's recorded gender that rules them out, so the message says who
     * the plan is for and who can change the record.
     */
    private function refusedPlanMessage(?User $member, int $planId): string
    {
        $plan = $this->planOnSaleAtMemberGym($member, $planId);

        if ($plan === null) {
            return 'That membership plan is no longer available.';
        }

        return 'This plan is for '.strtolower($plan->audienceLabel())
            .'. Choose a different plan, or ask the gym to update your profile.';
    }
}
