<?php

namespace App\Http\Controllers\TenantWebsite;

use App\Exceptions\MemberHasPausedMembershipException;
use App\Exceptions\MembershipException;
use App\Http\Controllers\Admin\ReadsScalarQueryInput;
use App\Http\Controllers\Controller;
use App\Http\Requests\TenantWebsite\StartWebsiteMembershipCheckoutRequest;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\MembershipService;
use App\Services\StripeApplicationFeeService;
use App\Services\StripePartnerService;
use App\Services\TenantContext;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use App\Support\Payments\StripeMinorUnits;
use App\Support\TenantHostContext;
use App\Support\Website\WebsiteTemplateRegistry;
use App\Support\Website\WebsiteViewModelBuilder;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Stripe;
use RuntimeException;
use Throwable;

class WebsiteMembershipCheckoutController extends Controller
{
    use ReadsScalarQueryInput;

    public function show(Request $request): Response
    {
        $handoffToken = trim($this->scalarInput($request, 'handoff'));
        [$gym, $template, $website] = $this->resolvePublishedMembershipContext($handoffToken);
        $handoff = $this->resolveKioskHandoff($gym, $handoffToken);
        $retryIntent = $handoff === null
            ? $this->resolveRetryIntent($gym, $this->scalarInput($request, 'retry_intent'))
            : null;
        $retryPrefill = $retryIntent instanceof BillingIntent
            ? $this->buildRetryPrefill($retryIntent)
            : [];
        $availablePlans = $this->resolveAvailablePlans($gym);
        $selectedPlanId = $handoff !== null
            ? (int) ($handoff['membership_plan_id'] ?? 0)
            : (int) $request->integer('plan');
        if ($selectedPlanId <= 0 && $retryIntent instanceof BillingIntent) {
            $selectedPlanId = (int) ($retryIntent->membership_plan_id ?? 0);
        }
        // When start() sends the visitor back, the plan they switched to in
        // the form comes back with everything else they typed. It used to be
        // dropped for the plan in the link (or the first plan), so carrying
        // on started checkout for a plan they had not chosen. A kiosk handoff
        // keeps its own plan.
        $submittedPlanId = $handoff === null ? (int) $request->old('plan_id') : 0;
        if ($submittedPlanId > 0 && $availablePlans->contains('id', $submittedPlanId)) {
            $selectedPlanId = $submittedPlanId;
        }
        $selectedPlan = $this->resolvePlan(
            $availablePlans,
            $selectedPlanId
        );
        // The page still opens on the first plan, but it must say that the
        // plan they asked for is not the one selected.
        $planNotice = $selectedPlanId > 0 && !$availablePlans->contains('id', $selectedPlanId)
            ? $this->planUnavailableMessage($handoff === null && $availablePlans->isNotEmpty())
            : null;
        $publicPaymentMethods = $this->publicPaymentMethods($website);
        if ($handoff !== null) {
            $publicPaymentMethods = $this->withKioskHandoffDirectDebit($gym, $publicPaymentMethods);
        }
        $hasSupportedCheckoutMethod = $publicPaymentMethods->contains(
            fn (array $method): bool => (bool) ($method['checkout_supported'] ?? false)
        );

        return response()->view($this->membershipCheckoutViewForTemplate($template), [
            'gym' => $gym,
            'template' => $template,
            'website' => $website,
            'currentPage' => 'memberships',
            'selectedPlan' => $selectedPlan,
            'planNotice' => $planNotice,
            'availablePlans' => $availablePlans,
            'publicPaymentMethods' => $publicPaymentMethods->all(),
            'hasSupportedCheckoutMethod' => $hasSupportedCheckoutMethod,
            'prefill' => $handoff ?? $retryPrefill,
            'isKioskHandoff' => $handoff !== null,
            'handoffToken' => $handoff !== null ? $handoffToken : '',
            'existingMemberCheckoutUrl' => $this->memberPortalCheckoutUrlForPlan($selectedPlan),
        ]);
    }

    public function start(
        StartWebsiteMembershipCheckoutRequest $request,
        MembershipService $membershipService,
        GoCardlessBillingService $billingService,
        PaymentMethodAvailabilityService $paymentAvailability,
    ): RedirectResponse {
        [$gym] = $this->resolvePublishedMembershipContext((string) $request->input('handoff_token'));
        $availablePlans = $this->resolveAvailablePlans($gym);
        $plan = $availablePlans->firstWhere('id', (int) $request->integer('plan_id'));

        // The posted plan passed validation but is not one the checkout sells
        // right now: its offer ended, or the gym cannot charge it. Selling the
        // gym's first plan in its place signed people up for a plan they did
        // not choose.
        if (!$plan instanceof MembershipPlan) {
            return back()
                ->withInput($request->except(['payment_method']))
                ->withErrors([
                    'plan_id' => $this->planUnavailableMessage(
                        trim((string) $request->input('handoff_token')) === '' && $availablePlans->isNotEmpty()
                    ),
                ]);
        }
        $validated = $request->validated();

        // Each start can open a payment session with the gym's provider and
        // says whether the email already belongs to a member, so a script
        // must not be able to run it without limit.
        if ($this->throttled('start', $this->startLimits($request, $gym, $plan, $validated)) !== null) {
            return back()
                ->withInput($request->except(['payment_method']))
                ->withErrors([
                    'checkout' => __('website.notices.too_many_attempts'),
                ]);
        }
        $paymentMethod = strtolower(trim((string) ($validated['payment_method'] ?? 'direct_debit')));

        $handoff = $this->resolveKioskHandoff($gym, (string) ($validated['handoff_token'] ?? ''));

        if ($paymentMethod === 'direct_debit') {
            // A kiosk handoff goes by the kiosk's Direct Debit switch, not the
            // website's.
            $surface = $handoff !== null ? PaymentSurface::KIOSK_REGISTRATION_HANDOFF : PaymentSurface::PUBLIC_WEBSITE;
            abort_unless($paymentAvailability->methodIsAvailable($gym, $surface, 'gocardless'), 404);
        }

        if ($handoff !== null && !$this->handoffMatchesCheckoutRequest($handoff, $validated, $plan)) {
            return back()
                ->withInput($request->except(['payment_method']))
                ->withErrors([
                    'checkout' => 'This secure handoff has changed. Please restart payment from the kiosk.',
                ]);
        }

        // A double tap sends this form twice. Both copies could pass the
        // existing-member check before either had saved, or the second found
        // the member the first had just made and answered "existing member"
        // over the confirmation page. One at a time per email; the one that
        // waits then sees what the first did.
        $lock = Cache::lock(
            'website-checkout-start:'.(int) $gym->id.':'.hash('sha256', strtolower(trim((string) $request->input('email')))),
            60
        );
        try {
            $lock->block(20);
        } catch (LockTimeoutException) {
            return back()
                ->withInput($request->except(['payment_method']))
                ->withErrors([
                    'checkout' => 'Secure checkout is temporarily unavailable. Please try again in a moment.',
                ]);
        }

        try {
            $existingMember = $this->findMemberByEmail($gym, (string) $request->input('email'));
            if ($existingMember) {
                $confirmationUrl = $paymentMethod === 'cash'
                    ? $this->recentCashCheckoutConfirmation($request, $gym, $plan)
                    : null;
                if ($confirmationUrl !== null) {
                    return redirect()->away($confirmationUrl, 303);
                }

                return back()
                    ->withInput($request->except(['payment_method']))
                    ->withErrors([
                        'email' => 'We found an existing member account for this email. Sign in to continue with this plan.',
                    ])
                    ->with('existing_member_detected', true)
                    ->with('existing_member_checkout_url', $this->memberPortalCheckoutUrlForPlan($plan));
            }

            if ($paymentMethod === 'direct_debit') {
                $profile = $this->normalizePendingMemberProfile($validated, $handoff ?? []);
                $intentMetadata = $handoff !== null
                    ? $this->buildKioskHandoffIntentMetadata($profile, $handoff)
                    : $this->buildPublicWebsiteIntentMetadata($profile);
                $intent = $billingService->startPublicMembershipPurchase(
                    $gym,
                    null,
                    $plan,
                    $request->getHost(),
                    $intentMetadata
                );

                $authorisationUrl = trim((string) data_get($intent->metadata, 'authorisation_url', ''));
                if ($authorisationUrl === '') {
                    throw new RuntimeException('GoCardless did not return an authorisation URL.');
                }

                return redirect()->away($authorisationUrl, 303);
            }

            if ($handoff !== null) {
                return back()
                    ->withInput($request->except(['payment_method']))
                    ->withErrors([
                        'checkout' => 'Kiosk handoff checkout currently supports Direct Debit only.',
                    ]);
            }

            if ($paymentMethod === 'paypal' && $this->planSupportsRecurringCollection($plan)) {
                return back()
                    ->withInput($request->except(['payment_method']))
                    ->withErrors([
                        'payment_method' => 'PayPal is available for one-off checkout only. Choose Direct Debit or Stripe for recurring memberships.',
                    ]);
            }

            if ($paymentMethod === 'cash') {
                return $this->startCashCheckout($request, $gym, $plan, $validated, $membershipService);
            }

            $profile = $this->normalizePendingMemberProfile($validated, []);
            $intent = $this->createHostedIntent(
                gym: $gym,
                member: null,
                plan: $plan,
                provider: $paymentMethod,
                returnHost: $request->getHost(),
                metadata: array_merge($this->buildPublicWebsiteIntentMetadata($profile), [
                    'payment_method' => $paymentMethod,
                ])
            );

            if ($paymentMethod === 'stripe') {
                $checkoutUrl = $this->createStripeCheckoutForIntent($request, $gym, $plan, $intent);

                return redirect()->away($checkoutUrl, 303);
            }

            if ($paymentMethod === 'paypal') {
                $approvalUrl = $this->createPayPalCheckoutForIntent($request, $gym, $plan, $intent);

                return redirect()->away($approvalUrl, 303);
            }

            throw new RuntimeException('Unsupported payment method.');
        } catch (Throwable $e) {
            report($e);

            return back()
                ->withInput($request->except(['payment_method']))
                ->withErrors([
                    'checkout' => 'Secure checkout is temporarily unavailable. Please try again in a moment.',
                ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Where this browser's pay-at-the-counter signup for this email and plan
     * was sent in the last two minutes, if it made one. A second copy of the
     * same submit goes there too. Kept per session, so someone else typing
     * the email is still told to sign in.
     */
    private function recentCashCheckoutConfirmation(Request $request, Gym $gym, MembershipPlan $plan): ?string
    {
        $key = $this->cashCheckoutConfirmationKey($request, $gym, $plan);
        $url = $key !== null ? Cache::get($key) : null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    private function cashCheckoutConfirmationKey(Request $request, Gym $gym, MembershipPlan $plan): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        return 'website-checkout-cash-confirmation:'.hash('sha256', implode('|', [
            (int) $gym->id,
            (int) $plan->id,
            (string) $request->session()->getId(),
            strtolower(trim((string) $request->input('email'))),
        ]));
    }

    private function startCashCheckout(
        Request $request,
        Gym $gym,
        MembershipPlan $plan,
        array $validated,
        MembershipService $membershipService,
    ): RedirectResponse {
        abort_unless(
            (bool) data_get($gym->settings, 'payments.providers.cash.enabled', false),
            404
        );

        $profile = $this->normalizePendingMemberProfile($validated, []);
        $member = $membershipService->findOrCreatePublicWebsiteMember($gym, $profile);

        try {
            // "Pay at the gym counter" means nothing has been paid yet. Like
            // the kiosk's pay-at-reception, the membership waits for the desk
            // to take the money; it used to be activated here with a
            // succeeded cash payment, so the visitor got in without paying and
            // the ledger said they had.
            $membership = $this->createMembershipForSale(
                $gym,
                $plan,
                false,
                fn (?Carbon $startDate): Membership => $membershipService->createMembership($member, $plan, [
                    'payment_method' => 'cash',
                    'auto_renew' => false,
                    'paid_via_pos' => false,
                    'defer_activation' => true,
                    'deferred_status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
                    'notes' => 'Joined on the website. Pending payment at reception.',
                    'start_date' => $startDate,
                ])
            );
        } catch (MembershipException $e) {
            // The public plan list cannot filter by gender, because a visitor
            // is anonymous until they type their email. So a member the gym
            // has recorded as female can pick a men-only plan here and be
            // refused. Say which plan is wrong and what to do about it: the
            // catch in start() that wraps this call turns every exception
            // into "checkout is unavailable", which is not true and leaves
            // them retrying.
            //
            // The shared refusal is written for staff, who can open the
            // member's record. A buyer cannot, so they get the same sentence
            // the member portal shows them. Any other refusal still goes to
            // the generic handler.
            if (! $plan->matchesGender($member->gender)) {
                return back()
                    ->withInput($request->except(['payment_method']))
                    ->withErrors([
                        'checkout' => 'This plan is for '.strtolower($plan->audienceLabel())
                            .'. Choose a different plan, or ask the gym to update your profile.',
                    ]);
            }

            // A member whose membership is paused is not sold a second one
            // (it would be billed on top when the pause ends). Retrying
            // never works, so say what does. Nothing has been charged.
            if ($e instanceof MemberHasPausedMembershipException) {
                return back()
                    ->withInput($request->except(['payment_method']))
                    ->withErrors(['checkout' => __('website.notices.membership_paused')]);
            }

            throw $e;
        }

        $intentMetadata = array_merge($this->buildPublicWebsiteIntentMetadata($profile), [
            'payment_method' => 'cash',
            'pending_cash_collection' => true,
        ]);

        $intent = $this->createHostedIntent(
            gym: $gym,
            member: $member,
            plan: $plan,
            provider: 'cash',
            returnHost: $request->getHost(),
            metadata: $intentMetadata,
        );

        $intent->forceFill([
            'membership_id' => (int) $membership->id,
            'status' => 'completed',
            'completed_at' => now(),
        ])->save();

        $returnUrl = $this->absoluteCheckoutReturnUrl($request, [
            'intent' => (string) $intent->uuid,
            'provider' => 'cash',
            'status' => 'success',
        ]);

        $confirmationKey = $this->cashCheckoutConfirmationKey($request, $gym, $plan);
        if ($confirmationKey !== null) {
            Cache::put($confirmationKey, $returnUrl, 120);
        }

        return redirect()->away($returnUrl, 303);
    }

    public function returnPage(Request $request, MembershipService $membershipService): Response
    {
        $gym = $this->resolveTenantGym();
        abort_unless($gym instanceof Gym, 404);

        $intent = BillingIntent::query()
            ->with(['membership.membershipPlan', 'membershipPlan', 'user'])
            ->where('uuid', $this->scalarInput($request, 'intent'))
            ->where('gym_id', $gym->id)
            ->firstOrFail();

        if (in_array((string) $intent->provider, ['stripe', 'paypal'], true)) {
            $intent = $this->handleCustomerNotPresentProviderReturn(
                $request,
                $intent,
                $membershipService
            );
        }

        [$template, $website] = $this->buildWebsiteContext($gym);
        $plan = $intent->membershipPlan ?: $intent->membership?->membershipPlan;

        return response()->view('tenant.templates.membership-checkout-return', [
            'gym' => $gym,
            'template' => $template,
            'website' => $website,
            'currentPage' => 'memberships',
            'intent' => $intent,
            'selectedPlan' => $plan,
            'member' => $intent->user,
            'awaitingReceptionPayment' => $this->checkoutAwaitsReceptionPayment($intent),
        ]);
    }

    /**
     * A "pay at the gym counter" signup is stamped completed the moment it is
     * saved, but nothing has been paid yet and the door refuses the membership
     * until the desk takes the money. The return page has to tell them to pay
     * at the desk, not that they are all set.
     *
     * Only a cash checkout is ever told to pay at the desk: someone who paid
     * by card or Direct Debit must never be sent to pay a second time.
     */
    private function checkoutAwaitsReceptionPayment(BillingIntent $intent): bool
    {
        if (strtolower((string) $intent->provider) !== 'cash') {
            return false;
        }

        $membership = $intent->membership;

        // Once the desk has taken the money the membership is live and the
        // usual "you're all set" is true again.
        return ! $membership instanceof Membership
            || (string) $membership->status === Membership::STATUS_AWAITING_RECEPTION_PAYMENT;
    }

    public function checkEmail(Request $request): JsonResponse
    {
        [$gym, , $website] = $this->resolvePublishedMembershipContext();

        // This answer says whether an email belongs to one of the gym's
        // members. With online checkout closed there is no form that needs
        // it, and when it is open a script must not be able to run through a
        // list of addresses. The checkout page treats a refusal as "not
        // found", and starting checkout still stops an existing member.
        abort_unless($this->hasSupportedCheckoutMethod($website), 404);

        $retryAfter = $this->throttled('email-check', $this->visitorLimits($request, $gym, 5, 20, 60));
        if ($retryAfter !== null) {
            return response()->json([
                'message' => __('website.notices.too_many_checks'),
            ], 429, ['Retry-After' => (string) $retryAfter]);
        }

        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'plan_id' => ['nullable', 'integer'],
        ]);

        $plan = $this->resolvePlan($this->resolveAvailablePlans($gym), (int) ($validated['plan_id'] ?? 0));
        $existingMember = $this->findMemberByEmail($gym, (string) $validated['email']);

        return response()->json([
            'exists' => $existingMember instanceof User,
            'checkout_url' => $this->memberPortalCheckoutUrlForPlan($plan),
            'message' => $existingMember instanceof User
                ? 'We found an existing member account for this email. Sign in to continue with this plan.'
                : null,
        ]);
    }

    /**
     * A kiosk Direct Debit handoff is a kiosk sale finished on the member's
     * phone, and the kiosk offers it whether or not the gym has a website. So
     * a handoff the gym's own kiosk issued opens this page even when the
     * website is unpublished or its memberships page is hidden. Everyone else
     * still gets a 404 there.
     *
     * @return array{0: Gym, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function resolvePublishedMembershipContext(string $handoffToken = ''): array
    {
        $gym = $this->resolveTenantGym();
        abort_unless($gym instanceof Gym, 404);

        $isKioskHandoff = $this->resolveKioskHandoff($gym, $handoffToken) !== null;
        abort_unless($isKioskHandoff || $this->websiteIsPublished($gym), 404);

        [$template, $website] = $this->buildWebsiteContext($gym);
        abort_unless($isKioskHandoff || (bool) data_get($website, 'pages.memberships.visible', false), 404);

        return [$gym, $template, $website];
    }

    /**
     * The payment methods for a kiosk handoff. Direct Debit is listed when
     * the kiosk's handoff switch allows it, even if the website's own list
     * leaves it out: the two are saved separately and can disagree.
     *
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $methods
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function withKioskHandoffDirectDebit(Gym $gym, \Illuminate\Support\Collection $methods): \Illuminate\Support\Collection
    {
        if ($methods->contains(fn (array $method): bool => ($method['payment_method'] ?? null) === 'direct_debit')) {
            return $methods;
        }

        if (! app(PaymentMethodAvailabilityService::class)->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION_HANDOFF, 'gocardless')) {
            return $methods;
        }

        return $methods->prepend([
            'key' => 'gocardless',
            'payment_method' => 'direct_debit',
            'label' => __('website.payment_methods.gocardless.label'),
            'description' => __('website.payment_methods.gocardless.description'),
            'checkout_supported' => true,
        ])->values();
    }

    /**
     * @param array<string, mixed> $website
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function publicPaymentMethods(array $website): \Illuminate\Support\Collection
    {
        return collect((array) data_get($website, 'availability.public_payment_methods', []))
            ->filter(fn (mixed $method): bool => is_array($method))
            ->values();
    }

    /**
     * Whether the website offers any way to pay online. Without one the page
     * says checkout is not active yet and shows no form.
     *
     * @param array<string, mixed> $website
     */
    private function hasSupportedCheckoutMethod(array $website): bool
    {
        return $this->publicPaymentMethods($website)->contains(
            fn (array $method): bool => (bool) ($method['checkout_supported'] ?? false)
        );
    }

    /**
     * The limits for one visitor. The per-minute limit is keyed on the IP
     * alone, so it holds across every gym on this server. The first hourly
     * limit is keyed on the IP and this gym: a busy gym whose sign-ups all
     * come through its own Wi-Fi must not be turned away because other gyms'
     * visitors share that address, and a script aimed at one gym is still
     * held to it. The second hourly limit is keyed on the IP alone and set
     * well above the first, so a script that spreads its tries over many gyms
     * cannot collect a full hourly allowance from every one of them.
     *
     * @return array<int, array{0: string, 1: int, 2: int}>
     */
    private function visitorLimits(Request $request, Gym $gym, int $perMinute, int $perHourForGym, int $perHourForIp): array
    {
        return [
            ['ip:'.$request->ip(), $perMinute, 60],
            ['gym:'.$gym->id.':ip:'.$request->ip(), $perHourForGym, 3600],
            ['ip:'.$request->ip(), $perHourForIp, 3600],
        ];
    }

    /**
     * A start that carries the gym's own kiosk handoff for this email and plan
     * is a person at the front desk, not a script working through addresses,
     * so it is not held back by others on the gym's network. It gets its own
     * limit on the handoff instead, so the token cannot be replayed without end.
     *
     * @param array<string, mixed> $validated
     * @return array<int, array{0: string, 1: int, 2: int}>
     */
    private function startLimits(Request $request, Gym $gym, MembershipPlan $plan, array $validated): array
    {
        $handoff = $this->resolveKioskHandoff($gym, (string) ($validated['handoff_token'] ?? ''));
        $handoffEmail = strtolower(trim((string) ($handoff['email'] ?? '')));

        if ($handoff !== null && $handoffEmail !== '' && $this->handoffMatchesCheckoutRequest($handoff, $validated, $plan)) {
            return [['handoff:'.hash('sha256', (string) $handoff['handoff_token']), 10, 3600]];
        }

        return $this->visitorLimits($request, $gym, 10, 60, 200);
    }

    /**
     * Counts this attempt against each limit. Returns the seconds to wait when
     * a limit is already used up, and then counts nothing.
     *
     * @param array<int, array{0: string, 1: int, 2: int}> $limits [key, max attempts, window in seconds]
     */
    private function throttled(string $action, array $limits): ?int
    {
        $keys = [];
        foreach ($limits as [$scope, $maxAttempts, $decaySeconds]) {
            $key = "website-checkout:{$action}:{$decaySeconds}:{$scope}";
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                return max(1, RateLimiter::availableIn($key));
            }
            $keys[$key] = $decaySeconds;
        }

        foreach ($keys as $key => $decaySeconds) {
            RateLimiter::hit($key, $decaySeconds);
        }

        return null;
    }

    private function resolveTenantGym(): ?Gym
    {
        $hostContext = app(TenantHostContext::class);

        return $hostContext->gym instanceof Gym ? $hostContext->gym : null;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function buildWebsiteContext(Gym $gym): array
    {
        $registry = app(WebsiteTemplateRegistry::class);
        $template = $registry->resolve((string) data_get($gym->settings, 'website.template_key'));
        $website = app(WebsiteViewModelBuilder::class)->build($gym, $template);

        return [$template, $website];
    }

    /**
     * @return \Illuminate\Support\Collection<int, MembershipPlan>
     */
    private function resolveAvailablePlans(Gym $gym): \Illuminate\Support\Collection
    {
        return MembershipPlan::query()
            ->where('gym_id', $gym->id)
            ->available()
            ->sellableBy($gym)
            ->orderByDesc('is_featured')
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * @param \Illuminate\Support\Collection<int, MembershipPlan> $plans
     */
    private function resolvePlan(\Illuminate\Support\Collection $plans, int $planId): ?MembershipPlan
    {
        if ($plans->isEmpty()) {
            return null;
        }

        if ($planId > 0) {
            $selected = $plans->firstWhere('id', $planId);
            if ($selected instanceof MembershipPlan) {
                return $selected;
            }
        }

        $first = $plans->first();

        return $first instanceof MembershipPlan ? $first : null;
    }

    /**
     * What a buyer is told when the plan they asked for is not one the
     * checkout sells. A kiosk handoff's plan is locked, and a gym may have no
     * other plan to offer, so "choose another" is only said when they can.
     */
    private function planUnavailableMessage(bool $canChooseAnother): string
    {
        return $canChooseAnother
            ? 'That plan cannot be bought online. Choose another plan, or ask the gym about it.'
            : 'That plan cannot be bought online. Ask the gym about joining.';
    }

    /**
     * @param array<string, mixed> $template
     */
    private function membershipCheckoutViewForTemplate(array $template): string
    {
        $templateKey = trim((string) ($template['key'] ?? ''));
        $templateView = $templateKey !== ''
            ? "tenant.templates.{$templateKey}.membership-checkout"
            : '';

        return $templateView !== '' && view()->exists($templateView)
            ? $templateView
            : 'tenant.templates.membership-checkout';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveKioskHandoff(Gym $gym, string $handoffToken): ?array
    {
        $handoffToken = trim($handoffToken);
        if ($handoffToken === '') {
            return null;
        }

        $payload = Cache::get('kiosk:gocardless_handoff:' . $handoffToken);
        if (!is_array($payload) || (int) ($payload['gym_id'] ?? 0) !== (int) $gym->id) {
            return null;
        }

        $payload['handoff_token'] = $handoffToken;

        return $payload;
    }

    private function resolveRetryIntent(Gym $gym, string $retryIntentUuid): ?BillingIntent
    {
        $retryIntentUuid = trim($retryIntentUuid);
        if ($retryIntentUuid === '') {
            return null;
        }

        return BillingIntent::query()
            ->where('uuid', $retryIntentUuid)
            ->where('gym_id', (int) $gym->id)
            ->where('flow_type', 'new_member_purchase')
            ->where('status', 'failed')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRetryPrefill(BillingIntent $retryIntent): array
    {
        $metadata = is_array($retryIntent->metadata) ? $retryIntent->metadata : [];
        $pendingProfile = $metadata['pending_member_profile'] ?? null;
        if (!is_array($pendingProfile) || $pendingProfile === []) {
            return [];
        }

        $prefill = $this->normalizePendingMemberProfile($pendingProfile, []);
        $paymentMethod = strtolower(trim((string) ($metadata['payment_method'] ?? '')));
        if ($paymentMethod === '') {
            $paymentMethod = match (strtolower((string) $retryIntent->provider)) {
                'stripe' => 'stripe',
                'paypal' => 'paypal',
                default => 'direct_debit',
            };
        }

        $prefill['payment_method'] = $paymentMethod;

        return $prefill;
    }

    /**
     * @param array<string, mixed> $handoff
     * @param array<string, mixed> $validated
     */
    private function handoffMatchesCheckoutRequest(array $handoff, array $validated, MembershipPlan $plan): bool
    {
        $handoffPlanId = (int) ($handoff['membership_plan_id'] ?? 0);
        if ($handoffPlanId > 0 && $handoffPlanId !== (int) $plan->id) {
            return false;
        }

        $handoffEmail = strtolower(trim((string) ($handoff['email'] ?? '')));
        $checkoutEmail = strtolower(trim((string) ($validated['email'] ?? '')));

        if ($handoffEmail !== '' && $checkoutEmail !== '' && $handoffEmail !== $checkoutEmail) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $validated
     * @param array<string, mixed> $handoff
     * @return array<string, mixed>
     */
    private function normalizePendingMemberProfile(array $validated, array $handoff): array
    {
        $profile = [
            'name' => trim((string) ($validated['name'] ?? ($handoff['name'] ?? ''))),
            'first_name' => trim((string) ($validated['first_name'] ?? ($handoff['first_name'] ?? ''))),
            'last_name' => trim((string) ($validated['last_name'] ?? ($handoff['last_name'] ?? ''))),
            'email' => strtolower(trim((string) ($validated['email'] ?? ($handoff['email'] ?? '')))),
            'phone' => trim((string) ($validated['phone'] ?? ($handoff['phone'] ?? ''))),
            'date_of_birth' => trim((string) ($validated['date_of_birth'] ?? ($handoff['date_of_birth'] ?? ''))),
            'address_line_1' => trim((string) ($validated['address_line_1'] ?? ($handoff['address_line_1'] ?? ''))),
            'address_line_2' => trim((string) ($validated['address_line_2'] ?? ($handoff['address_line_2'] ?? ''))),
            'city' => trim((string) ($validated['city'] ?? ($handoff['city'] ?? ''))),
            'county' => trim((string) ($validated['county'] ?? ($handoff['county'] ?? ''))),
            'postcode' => trim((string) ($validated['postcode'] ?? ($handoff['postcode'] ?? ''))),
            'country' => trim((string) ($validated['country'] ?? ($handoff['country'] ?? ''))),
            'emergency_contact_name' => trim((string) ($validated['emergency_contact_name'] ?? ($handoff['emergency_contact_name'] ?? ''))),
            'emergency_contact_phone' => trim((string) ($validated['emergency_contact_phone'] ?? ($handoff['emergency_contact_phone'] ?? ''))),
            'transactional_consent' => (bool) ($validated['transactional_consent'] ?? ($handoff['transactional_consent'] ?? false)),
            'marketing_consent' => (bool) ($validated['marketing_consent'] ?? ($handoff['marketing_consent'] ?? false)),
            'waiver_accepted' => (bool) ($validated['waiver_accepted'] ?? ($handoff['waiver_accepted'] ?? false)),
        ];

        if ($profile['name'] === '') {
            $profile['name'] = trim($profile['first_name'] . ' ' . $profile['last_name']);
        }

        return $profile;
    }

    /**
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $handoff
     * @return array<string, mixed>
     */
    private function buildKioskHandoffIntentMetadata(array $profile, array $handoff): array
    {
        $handoffToken = trim((string) ($handoff['handoff_token'] ?? ''));
        $retryPath = $handoffToken !== ''
            ? '/memberships/checkout?handoff=' . urlencode($handoffToken)
            : null;

        return array_filter([
            'surface' => 'public_website',
            'kiosk_handoff' => true,
            'kiosk_handoff_token' => $handoffToken !== '' ? $handoffToken : null,
            'kiosk_token' => trim((string) ($handoff['kiosk_token'] ?? '')) ?: null,
            'kiosk_handoff_retry_path' => $retryPath,
            'pending_member_profile' => $profile,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private function buildPublicWebsiteIntentMetadata(array $profile): array
    {
        return [
            'surface' => 'public_website',
            'pending_member_profile' => $profile,
        ];
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function createHostedIntent(
        Gym $gym,
        ?User $member,
        MembershipPlan $plan,
        string $provider,
        ?string $returnHost = null,
        array $metadata = []
    ): BillingIntent {
        // A card or PayPal checkout takes the plan's joining fee with the
        // first payment. It is written on the intent so the amount check on
        // the way back expects what this checkout asked for, even if the
        // owner changes the fee while the buyer is paying.
        $joiningFee = in_array($provider, ['stripe', 'paypal'], true) ? $this->joiningFeeFor($plan) : 0.0;
        if ($joiningFee > 0) {
            $metadata['joining_fee'] = $joiningFee;
        }

        return BillingIntent::query()->create([
            'gym_id' => (int) $gym->id,
            'user_id' => $member?->id,
            'membership_plan_id' => (int) $plan->id,
            'provider' => $provider,
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => round((float) $plan->price + $joiningFee, 2),
            'currency' => strtoupper((string) ($plan->currency ?: 'GBP')),
            'return_host' => $returnHost,
            'metadata' => $metadata,
        ]);
    }

    private function createStripeCheckoutForIntent(
        Request $request,
        Gym $gym,
        MembershipPlan $plan,
        BillingIntent $intent
    ): string {
        $stripeCredentials = $this->resolveStripeCheckoutCredentials($gym);
        $stripeAccountId = trim((string) ($stripeCredentials['connected_account_id'] ?? ''));

        Stripe::setApiKey((string) $stripeCredentials['secret']);

        $successUrl = $this->absoluteCheckoutReturnUrl($request, [
            'intent' => (string) $intent->uuid,
            'provider' => 'stripe',
            'status' => 'success',
        ]) . '&session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = $this->absoluteCheckoutReturnUrl($request, [
            'intent' => (string) $intent->uuid,
            'provider' => 'stripe',
            'status' => 'cancelled',
        ]);

        $requestOptions = [];
        if ($stripeAccountId !== '') {
            $requestOptions['stripe_account'] = $stripeAccountId;
        }

        $isRecurringCheckout = $this->planSupportsRecurringCollection($plan);
        $checkoutMode = $isRecurringCheckout ? 'subscription' : 'payment';

        $lineItemPriceData = [
            'currency' => strtolower((string) ($plan->currency ?: 'GBP')),
            'product_data' => [
                'name' => 'Membership - ' . (string) $plan->name,
            ],
            // Whole yen or won, not hundredths: see StripeMinorUnits.
            'unit_amount' => StripeMinorUnits::fromAmount($plan->price, (string) ($plan->currency ?: 'GBP')),
        ];

        if ($isRecurringCheckout) {
            $interval = $this->stripeRecurringIntervalForPlan($plan);
            if ($interval === null) {
                throw new RuntimeException('This recurring membership billing period is not supported by Stripe checkout.');
            }

            $lineItemPriceData['recurring'] = [
                'interval' => $interval,
            ];

            $intervalCount = $this->stripeRecurringIntervalCountForPlan($plan);
            if ($intervalCount > 1) {
                $lineItemPriceData['recurring']['interval_count'] = $intervalCount;
            }
        }

        $lineItems = [[
            'price_data' => $lineItemPriceData,
            'quantity' => 1,
        ]];

        // The joining fee is its own one-off line. With no 'recurring' on it,
        // Stripe charges it once: on the payment, or on a subscription's first
        // invoice only.
        $joiningFee = $this->intentJoiningFee($intent);
        if ($joiningFee > 0) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => strtolower((string) ($plan->currency ?: 'GBP')),
                    'product_data' => [
                        'name' => __('website.ui.joining_fee') . ' - ' . (string) $plan->name,
                    ],
                    // Converted exactly as the plan line above is, and as the
                    // paid total is converted back on return. Stripe charges
                    // the sum of the lines, so a fee line on a different scale
                    // (whole yen next to a plan in hundredths) makes a total
                    // the return check refuses after the card is charged.
                    // When the plan line and that check change conversion,
                    // this line changes with them.
                    'unit_amount' => StripeMinorUnits::fromAmount($joiningFee, (string) ($plan->currency ?: 'GBP')),
                ],
                'quantity' => 1,
            ];
        }

        $sessionPayload = [
            'mode' => $checkoutMode,
            'payment_method_types' => ['card'],
            'line_items' => $lineItems,
            'metadata' => [
                'intent_uuid' => (string) $intent->uuid,
                'gym_id' => (string) $gym->id,
                'member_id' => (string) $intent->user_id,
                'membership_plan_id' => (string) $plan->id,
                'source' => 'public_website_checkout',
            ],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ];

        if ($isRecurringCheckout) {
            $sessionPayload['subscription_data'] = [
                'metadata' => [
                    'intent_uuid' => (string) $intent->uuid,
                    'gym_id' => (string) $gym->id,
                    'membership_plan_id' => (string) $plan->id,
                    'source' => 'public_website_checkout',
                ],
            ];
        }

        // The platform's cut, on gyms whose Stripe account it created. Stripe
        // wants a flat amount on a one-off payment and a percentage on a
        // subscription, and rejects the wrong one for the mode.
        $applicationFees = app(StripeApplicationFeeService::class);
        if ($stripeAccountId !== '' && $applicationFees->appliesToGym($gym)) {
            if ($isRecurringCheckout) {
                $feePercent = $applicationFees->feePercent();
                if ($feePercent !== null) {
                    $sessionPayload['subscription_data']['application_fee_percent'] = $feePercent;
                }
            } else {
                // The cut is on the whole charge, joining fee included, as
                // the subscription percentage is on the whole first invoice.
                $feeMinor = $applicationFees->feeMinorForAmount(
                    (float) $plan->price + $joiningFee,
                    (string) ($plan->currency ?: 'GBP')
                );
                if ($feeMinor !== null) {
                    $sessionPayload['payment_intent_data']['application_fee_amount'] = $feeMinor;
                }
            }
        }

        $session = StripeCheckoutSession::create($sessionPayload, $requestOptions);

        $checkoutUrl = trim((string) ($session->url ?? ''));
        if ($checkoutUrl === '') {
            throw new RuntimeException('Unable to create Stripe checkout session.');
        }

        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $metadata['stripe_checkout_session_id'] = (string) ($session->id ?? '');
        $intent->forceFill([
            'metadata' => $metadata,
        ])->save();

        return $checkoutUrl;
    }

    private function createPayPalCheckoutForIntent(
        Request $request,
        Gym $gym,
        MembershipPlan $plan,
        BillingIntent $intent
    ): string {
        $paypalBaseUrl = $this->paypalBaseUrlForGym($gym);
        if ($paypalBaseUrl === '') {
            throw new RuntimeException('PayPal is not configured for this environment.');
        }

        $accessToken = $this->paypalAccessToken($gym);

        $returnUrl = $this->absoluteCheckoutReturnUrl($request, [
            'intent' => (string) $intent->uuid,
            'provider' => 'paypal',
            'status' => 'success',
        ]);
        $cancelUrl = $this->absoluteCheckoutReturnUrl($request, [
            'intent' => (string) $intent->uuid,
            'provider' => 'paypal',
            'status' => 'cancelled',
        ]);

        $paypalCustomId = sprintf('website_checkout:%s:%d', (string) $intent->uuid, (int) $plan->id);

        // PayPal is one-off only here, so the joining fee is simply part of
        // the one amount.
        $joiningFee = $this->intentJoiningFee($intent);

        $orderResponse = Http::withToken($accessToken)
            ->post("{$paypalBaseUrl}/v2/checkout/orders", [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'custom_id' => $paypalCustomId,
                    'amount' => [
                        'currency_code' => strtoupper((string) ($plan->currency ?: 'GBP')),
                        'value' => number_format((float) $plan->price + $joiningFee, 2, '.', ''),
                    ],
                    'description' => 'Membership - ' . (string) $plan->name . ($joiningFee > 0 ? ' + ' . __('website.ui.joining_fee') : ''),
                ]],
                'application_context' => [
                    'return_url' => $returnUrl,
                    'cancel_url' => $cancelUrl,
                    'brand_name' => (string) $gym->name,
                    'shipping_preference' => 'NO_SHIPPING',
                    'user_action' => 'PAY_NOW',
                ],
            ]);

        if (!$orderResponse->successful()) {
            throw new RuntimeException('Unable to create PayPal order.');
        }

        $order = $orderResponse->json();
        $approvalUrl = collect($order['links'] ?? [])
            ->first(fn ($link) => ($link['rel'] ?? null) === 'approve')['href'] ?? null;

        if (!is_string($approvalUrl) || trim($approvalUrl) === '') {
            throw new RuntimeException('PayPal approval URL is missing.');
        }

        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $metadata['paypal_order_id'] = (string) ($order['id'] ?? '');
        $intent->forceFill([
            'metadata' => $metadata,
        ])->save();

        return $approvalUrl;
    }

    /**
     * @param array<string, scalar> $query
     */
    private function absoluteCheckoutReturnUrl(Request $request, array $query): string
    {
        $path = route('tenant.website.memberships.checkout.return', absolute: false);
        $base = rtrim((string) $request->getSchemeAndHttpHost(), '/');

        return $base . $path . '?' . http_build_query($query);
    }

    private function handleCustomerNotPresentProviderReturn(
        Request $request,
        BillingIntent $intent,
        MembershipService $membershipService
    ): BillingIntent {
        if (in_array((string) $intent->status, ['completed', 'failed'], true)) {
            return $intent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $intent;
        }

        $status = strtolower(trim($this->scalarInput($request, 'status')));
        if (in_array($status, ['cancel', 'cancelled', 'canceled', 'exit', 'failed'], true)) {
            return $this->markIntentFailed($intent, 'Checkout was cancelled before completion.');
        }

        if ($status !== 'success') {
            return $intent;
        }

        // One return at a time per checkout. A refresh while the first
        // request was still capturing sent PayPal a second capture, PayPal
        // refused it, and that request marked the paid checkout as failed.
        // The second request now waits and reads what the first one did. If
        // the wait runs out, the page shows the payment as pending with a
        // refresh button, and nothing is charged or marked.
        $lock = Cache::lock('website-checkout-return:' . (int) $intent->id, 120);
        try {
            $lock->block(20);
        } catch (LockTimeoutException) {
            return $intent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $intent;
        }

        try {
            $intent = $intent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $intent;
            if (in_array((string) $intent->status, ['completed', 'failed'], true)) {
                return $intent;
            }

            try {
                return match ((string) $intent->provider) {
                    'stripe' => $this->completeIntentFromStripeReturn(
                        $intent,
                        trim($this->scalarInput($request, 'session_id')),
                        $membershipService
                    ),
                    'paypal' => $this->completeIntentFromPayPalReturn(
                        $intent,
                        trim($this->scalarInput($request, 'token', $this->scalarInput($request, 'payment_token'))),
                        $membershipService
                    ),
                    default => $intent,
                };
            } catch (Throwable $exception) {
                report($exception);

                return $this->markIntentFailed(
                    $intent,
                    'Checkout did not complete.',
                    [
                        'provider_status' => $status,
                        'provider_error' => $exception->getMessage(),
                    ]
                );
            }
        } finally {
            $lock->release();
        }
    }

    private function completeIntentFromStripeReturn(
        BillingIntent $intent,
        string $sessionId,
        MembershipService $membershipService
    ): BillingIntent {
        if ($sessionId === '' || str_contains($sessionId, '{CHECKOUT_SESSION_ID}')) {
            throw new \InvalidArgumentException('Stripe checkout session is missing.');
        }

        $intent->loadMissing('gym', 'membershipPlan', 'user');

        $gym = $intent->gym;
        $plan = $intent->membershipPlan;
        if (!$gym instanceof Gym || !$plan instanceof MembershipPlan) {
            throw new RuntimeException('Stripe checkout intent is missing gym or membership plan details.');
        }

        $providerPayment = $this->verifyStripeWebsiteCheckoutPayment($sessionId, $intent, $plan, $gym);

        return $this->completeCustomerNotPresentIntent($intent, $plan, $providerPayment, $membershipService);
    }

    /**
     * Stripe's checkout.session.completed webhook for a website checkout.
     *
     * Only the return page recorded a website checkout. A buyer who paid and
     * then closed the tab never came back to it, so the money Stripe took
     * was never written down, no membership was made, and every later
     * invoice was dropped because nobody held the subscription. This records
     * it the way the return page does. Both hold the intent's row lock while
     * they write, so whichever comes second finds it completed and adds
     * nothing.
     *
     * Null when the session is not a website checkout of this gym. Throws
     * \InvalidArgumentException when Stripe's session does not match what
     * the checkout asked for.
     */
    public function completeStripeCheckoutFromWebhook(
        Gym $gym,
        string $intentUuid,
        string $sessionId,
        MembershipService $membershipService
    ): ?BillingIntent {
        if (trim($intentUuid) === '' || trim($sessionId) === '') {
            return null;
        }

        $intent = BillingIntent::query()
            ->where('uuid', trim($intentUuid))
            ->where('gym_id', (int) $gym->id)
            ->where('provider', 'stripe')
            ->where('flow_type', 'new_member_purchase')
            ->first();

        if (!$intent instanceof BillingIntent) {
            return null;
        }

        if ((string) $intent->status === 'completed') {
            return $intent;
        }

        // A checkout the return page marked failed is tried too: the buyer
        // pressed back on Stripe's page and then paid after all, or the
        // return hit a passing fault. The session is read from Stripe and
        // checked the same way first, so only a paid match completes it.
        return $this->completeIntentFromStripeReturn($intent, trim($sessionId), $membershipService);
    }

    private function completeIntentFromPayPalReturn(
        BillingIntent $intent,
        string $orderToken,
        MembershipService $membershipService
    ): BillingIntent {
        if ($orderToken === '') {
            throw new \InvalidArgumentException('PayPal order token is missing.');
        }

        $intent->loadMissing('gym', 'membershipPlan', 'user');

        $gym = $intent->gym;
        $plan = $intent->membershipPlan;
        if (!$gym instanceof Gym || !$plan instanceof MembershipPlan) {
            throw new RuntimeException('PayPal checkout intent is missing gym or membership plan details.');
        }

        $providerPayment = $this->verifyPayPalWebsiteCheckoutPayment($orderToken, $intent, $plan, $gym);

        return $this->completeCustomerNotPresentIntent($intent, $plan, $providerPayment, $membershipService);
    }

    /**
     * @param array<string, mixed> $providerPayment
     */
    private function completeCustomerNotPresentIntent(
        BillingIntent $intent,
        MembershipPlan $plan,
        array $providerPayment,
        MembershipService $membershipService
    ): BillingIntent {
        return DB::transaction(function () use ($intent, $plan, $providerPayment, $membershipService): BillingIntent {
            $isRecurringPayment = (bool) ($providerPayment['is_recurring'] ?? false);

            /** @var BillingIntent $lockedIntent */
            $lockedIntent = BillingIntent::query()
                ->with(['membership', 'membershipPlan', 'user', 'gym'])
                ->whereKey((int) $intent->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedIntent->status === 'completed') {
                return $lockedIntent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $lockedIntent;
            }

            $member = $lockedIntent->user;
            if (!$member instanceof User) {
                $member = $this->resolveOrCreateDeferredWebsiteMember($lockedIntent, $membershipService);
            }

            $membership = $lockedIntent->membership;
            if (!$membership instanceof Membership) {
                $membership = $this->createMembershipForSale(
                    $lockedIntent->gym,
                    $plan,
                    $isRecurringPayment,
                    fn (?Carbon $startDate): Membership => $membershipService->createMembership(
                        $member,
                        $plan,
                        [
                            'payment_method' => 'card',
                            'auto_renew' => $isRecurringPayment,
                            'paid_via_pos' => true,
                            'start_date' => $startDate,
                        ]
                    )
                );
            }

            $provider = trim((string) ($providerPayment['payment_provider'] ?? ''));
            $providerPaymentId = trim((string) ($providerPayment['provider_payment_id'] ?? ''));
            if ($provider === '' || $providerPaymentId === '') {
                throw new RuntimeException('Provider payment details are incomplete.');
            }

            $existingPayment = Payment::query()
                ->where('payment_provider', $provider)
                ->where('provider_payment_id', $providerPaymentId)
                ->first();

            if (!$existingPayment) {
                $providerMetadata = $providerPayment['metadata'] ?? [];
                if (!is_array($providerMetadata)) {
                    $providerMetadata = [];
                }

                // The amount includes any joining fee. Say how much of it was
                // the fee, so it can be told apart from the membership price.
                $joiningFee = $this->intentJoiningFee($lockedIntent);
                if ($joiningFee > 0) {
                    $providerMetadata['joining_fee'] = $joiningFee;
                }

                Payment::create([
                    'gym_id' => (int) $lockedIntent->gym_id,
                    'user_id' => (int) $member->id,
                    'membership_id' => (int) $membership->id,
                    'payment_method' => 'card',
                    'payment_provider' => $provider,
                    'provider_payment_id' => $providerPaymentId,
                    'provider_customer_id' => trim((string) ($providerPayment['provider_customer_id'] ?? '')),
                    'amount' => (float) ($providerPayment['amount'] ?? $plan->price),
                    'currency' => strtoupper((string) ($providerPayment['currency'] ?? ($plan->currency ?: 'GBP'))),
                    'status' => 'succeeded',
                    'processed_at' => now(),
                    'is_recurring' => $isRecurringPayment,
                    'metadata' => array_merge($providerMetadata, [
                        'source' => 'public_website_checkout',
                        'intent_uuid' => (string) $lockedIntent->uuid,
                        'membership_plan_id' => (int) $plan->id,
                    ]),
                ]);
            }

            // A Stripe subscription keeps billing at Stripe. Remember it against
            // the member so the invoice webhooks can find their membership and a
            // failed card stops them at the door.
            $stripeSubscriptionId = trim((string) data_get($providerPayment, 'metadata.stripe_subscription_id', ''));
            if ($provider === 'stripe' && $isRecurringPayment && $stripeSubscriptionId !== '' && MemberBillingProfile::storageReady()) {
                $stripeBilling = app(\App\Services\StripeMemberBillingService::class);
                $stripeAccountId = (string) data_get($providerPayment, 'metadata.stripe_connected_account_id', '');

                // A customer, card or subscription from the gym's old Stripe
                // account is set aside before the new ones replace it, so
                // support can still find it there. Only bookkeeping: it must
                // never undo recording the payment.
                try {
                    $existingStripeProfile = MemberBillingProfile::findForGymMember((int) $lockedIntent->gym_id, (int) $member->id, 'stripe');
                    if ($existingStripeProfile) {
                        $stripeBilling->setAsideOtherAccountIds($existingStripeProfile, $stripeAccountId);
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Could not set aside old Stripe account ids on a website checkout billing profile', [
                        'gym_id' => (int) $lockedIntent->gym_id,
                        'user_id' => (int) $member->id,
                        'error' => $e->getMessage(),
                    ]);
                }

                $stripeProfile = MemberBillingProfile::query()->updateOrCreate(
                    [
                        'gym_id' => (int) $lockedIntent->gym_id,
                        'user_id' => (int) $member->id,
                        'provider' => 'stripe',
                    ],
                    [
                        'payment_mode' => 'card',
                        'provider_customer_id' => trim((string) ($providerPayment['provider_customer_id'] ?? '')) ?: null,
                        'provider_subscription_id' => $stripeSubscriptionId,
                        'subscription_status' => 'active',
                        'last_successful_payment_at' => now(),
                        'action_required' => false,
                        'action_reason' => null,
                    ]
                );

                // Note which Stripe account this customer is on, so a later
                // change of account can tell it apart from the new one's.
                // Only a note: it must never undo recording the payment.
                try {
                    $stripeBilling->noteProfileAccount($stripeProfile, $stripeAccountId);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Could not note the Stripe account on a website checkout billing profile', [
                        'gym_id' => (int) $lockedIntent->gym_id,
                        'user_id' => (int) $member->id,
                        'error' => $e->getMessage(),
                    ]);
                }

                app(\App\Services\MembershipBillingStateService::class)->clearPaymentMethodRequired($membership->fresh() ?? $membership);
            }

            $intentMetadata = is_array($lockedIntent->metadata) ? $lockedIntent->metadata : [];
            $intentMetadata['payment_provider'] = $provider;
            $intentMetadata['provider_payment_id'] = $providerPaymentId;
            $intentMetadata['completed_via'] = 'hosted_checkout';

            $lockedIntent->forceFill([
                'membership_id' => (int) $membership->id,
                'user_id' => (int) $member->id,
                'status' => 'completed',
                'completed_at' => now(),
                'failed_at' => null,
                'metadata' => $intentMetadata,
            ])->save();

            return $lockedIntent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $lockedIntent;
        });
    }

    private function resolveOrCreateDeferredWebsiteMember(
        BillingIntent $intent,
        MembershipService $membershipService
    ): User {
        $profile = data_get($intent->metadata, 'pending_member_profile');
        if (!is_array($profile) || $profile === []) {
            throw new RuntimeException('Checkout intent is missing member details.');
        }

        $email = strtolower(trim((string) ($profile['email'] ?? '')));
        if ($email === '') {
            throw new RuntimeException('Checkout intent is missing member details.');
        }

        $gym = $intent->gym;
        if (!$gym instanceof Gym) {
            $gym = Gym::query()->find((int) $intent->gym_id);
        }
        if (!$gym instanceof Gym) {
            throw new RuntimeException('Checkout intent is missing gym details.');
        }

        $member = $membershipService->findOrCreatePublicWebsiteMember($gym, $profile);
        if ((int) ($intent->user_id ?? 0) !== (int) $member->id) {
            $intent->forceFill([
                'user_id' => (int) $member->id,
            ])->save();
        }

        return $member;
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyStripeWebsiteCheckoutPayment(
        string $sessionId,
        BillingIntent $intent,
        MembershipPlan $plan,
        Gym $gym
    ): array {
        $stripeCredentials = $this->resolveStripeCheckoutCredentials($gym);
        $stripeAccountId = trim((string) ($stripeCredentials['connected_account_id'] ?? ''));

        Stripe::setApiKey((string) $stripeCredentials['secret']);

        $requestOptions = [];
        if ($stripeAccountId !== '') {
            $requestOptions['stripe_account'] = $stripeAccountId;
        }

        $session = StripeCheckoutSession::retrieve($sessionId, $requestOptions);

        if (!is_object($session) || (string) ($session->id ?? '') === '') {
            throw new \InvalidArgumentException('Stripe checkout session was not found.');
        }

        $sessionMode = strtolower(trim((string) ($session->mode ?? 'payment')));
        $isRecurringPayment = $sessionMode === 'subscription';

        if ((string) ($session->payment_status ?? '') !== 'paid') {
            throw new \InvalidArgumentException('Stripe payment has not completed yet.');
        }

        // The session must be the one this checkout created. Every website
        // session carries its intent's uuid, and the intent records the
        // session id. The uuid check used to be skipped when the session had
        // none, so a paid session from the kiosk or the member portal (which
        // carry no intent uuid) could be replayed here for any number of free
        // memberships.
        $sessionIntentUuid = trim((string) data_get($session, 'metadata.intent_uuid', ''));
        if ($sessionIntentUuid === '' || $sessionIntentUuid !== (string) $intent->uuid) {
            throw new \InvalidArgumentException('Stripe payment does not match this checkout intent.');
        }

        $expectedSessionId = trim((string) data_get($intent->metadata, 'stripe_checkout_session_id', ''));
        if ($expectedSessionId !== '' && $expectedSessionId !== (string) ($session->id ?? '')) {
            throw new \InvalidArgumentException('Stripe payment does not match this checkout intent.');
        }

        $sessionPlanId = (int) data_get($session, 'metadata.membership_plan_id', 0);
        if ($sessionPlanId > 0 && $sessionPlanId !== (int) $plan->id) {
            throw new \InvalidArgumentException('Stripe payment does not match the selected package.');
        }

        $paidCurrency = strtoupper((string) ($session->currency ?? 'GBP'));
        $paidAmount = StripeMinorUnits::toAmount($session->amount_total ?? 0, $paidCurrency);
        $sessionPaymentIntent = data_get($session, 'payment_intent');
        $sessionSubscription = data_get($session, 'subscription');

        // Compared the way Stripe was asked for it: the plan line and any
        // joining fee line, each converted to minor units on its own, in the
        // currency and at the price this checkout recorded when it started.
        // A yen price saved with a fraction (5000.5) is charged 5001, so a
        // comparison of decimal amounts turned a paid session away.
        if ((int) ($session->amount_total ?? -1) !== $this->expectedStripeMinorTotal($plan, $intent)) {
            throw new \InvalidArgumentException('Stripe payment amount does not match the selected plan.');
        }

        if (!$this->providerCurrencyMatchesPlan($paidCurrency, $plan, $intent)) {
            throw new \InvalidArgumentException('Stripe payment currency does not match the selected plan.');
        }

        return [
            'payment_provider' => 'stripe',
            'provider_payment_id' => (string) ($session->id ?? $sessionId),
            'provider_customer_id' => (string) ($session->customer ?? ''),
            'amount' => $paidAmount,
            'currency' => $paidCurrency,
            'is_recurring' => $isRecurringPayment,
            'metadata' => array_filter([
                'stripe_checkout_session_id' => (string) ($session->id ?? $sessionId),
                'stripe_payment_intent_id' => is_object($sessionPaymentIntent)
                    ? (string) ($sessionPaymentIntent->id ?? '')
                    : (string) ($sessionPaymentIntent ?? ''),
                'stripe_subscription_id' => is_object($sessionSubscription)
                    ? (string) ($sessionSubscription->id ?? '')
                    : (string) ($sessionSubscription ?? ''),
                'stripe_connected_account_id' => $stripeAccountId !== '' ? $stripeAccountId : null,
                'membership_plan_id' => $sessionPlanId > 0 ? $sessionPlanId : (int) $plan->id,
                'intent_uuid' => (string) $intent->uuid,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyPayPalWebsiteCheckoutPayment(
        string $orderToken,
        BillingIntent $intent,
        MembershipPlan $plan,
        Gym $gym
    ): array {
        $baseUrl = $this->paypalBaseUrlForGym($gym);
        if ($baseUrl === '') {
            throw new RuntimeException('PayPal is not configured for this environment.');
        }

        // The token goes into the API path, so it must look like a PayPal
        // order id, and it must be the order this checkout opened.
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderToken) !== 1) {
            throw new \InvalidArgumentException('PayPal order token is not valid.');
        }

        $expectedOrderId = trim((string) data_get($intent->metadata, 'paypal_order_id', ''));
        if ($expectedOrderId !== '' && !hash_equals($expectedOrderId, $orderToken)) {
            throw new \InvalidArgumentException('PayPal order does not match this checkout.');
        }

        $accessToken = $this->paypalAccessToken($gym);

        // The same request id on every try, so PayPal answers a repeat of
        // this capture with the first result instead of refusing it.
        $captureResponse = Http::withToken($accessToken)
            ->withHeaders([
                'Prefer' => 'return=representation',
                'PayPal-Request-Id' => 'website-checkout-capture-' . $orderToken,
            ])
            ->post("{$baseUrl}/v2/checkout/orders/{$orderToken}/capture");

        $order = $captureResponse->successful() ? $captureResponse->json() : null;
        if (!is_array($order) || strtoupper((string) ($order['status'] ?? '')) !== 'COMPLETED') {
            // A capture PayPal refused may have been made already, by an
            // earlier return for this checkout. Read the order: when PayPal
            // holds it as paid, that payment is checked and recorded below
            // like any other, so the buyer is not told to pay again.
            $order = $this->capturedPayPalOrder($baseUrl, $accessToken, $orderToken, $intent);
        }

        if (!is_array($order)) {
            throw new \InvalidArgumentException('PayPal payment could not be captured.');
        }

        $purchaseUnit = $order['purchase_units'][0] ?? [];
        $capture = $purchaseUnit['payments']['captures'][0] ?? [];
        $amountNode = $capture['amount'] ?? ($purchaseUnit['amount'] ?? null);
        $customId = trim((string) ($purchaseUnit['custom_id'] ?? ''));

        $customIntentUuid = '';
        $customPlanId = 0;
        if ($customId !== '' && preg_match('/^website_checkout:([^:]+):(\d+)$/', $customId, $matches) === 1) {
            $customIntentUuid = (string) ($matches[1] ?? '');
            $customPlanId = (int) ($matches[2] ?? 0);
        }

        if ($customIntentUuid !== '' && $customIntentUuid !== (string) $intent->uuid) {
            throw new \InvalidArgumentException('PayPal payment does not match this checkout intent.');
        }

        if ($customPlanId > 0 && $customPlanId !== (int) $plan->id) {
            throw new \InvalidArgumentException('PayPal payment does not match the selected package.');
        }

        $paidAmount = (float) ($amountNode['value'] ?? 0);
        $paidCurrency = strtoupper((string) ($amountNode['currency_code'] ?? 'GBP'));

        if (!$this->providerAmountMatchesPlan($paidAmount, $plan, $intent)) {
            throw new \InvalidArgumentException('PayPal payment amount does not match the selected plan.');
        }

        if (!$this->providerCurrencyMatchesPlan($paidCurrency, $plan, $intent)) {
            throw new \InvalidArgumentException('PayPal payment currency does not match the selected plan.');
        }

        return [
            'payment_provider' => 'paypal',
            'provider_payment_id' => $orderToken,
            'provider_customer_id' => (string) ($order['payer']['payer_id'] ?? ''),
            'amount' => $paidAmount,
            'currency' => $paidCurrency,
            'metadata' => [
                'paypal_order_id' => (string) ($order['id'] ?? $orderToken),
                'paypal_capture_id' => (string) ($capture['id'] ?? ''),
                'paypal_custom_id' => $customId !== '' ? $customId : null,
                'membership_plan_id' => $customPlanId > 0 ? $customPlanId : (int) $plan->id,
                'intent_uuid' => (string) $intent->uuid,
            ],
        ];
    }

    /**
     * The order as PayPal holds it, when it has been paid already. Only an
     * order this checkout opened counts: its custom id names this checkout.
     *
     * @return array<string, mixed>|null
     */
    private function capturedPayPalOrder(
        string $baseUrl,
        string $accessToken,
        string $orderToken,
        BillingIntent $intent
    ): ?array {
        $orderResponse = Http::withToken($accessToken)
            ->get("{$baseUrl}/v2/checkout/orders/{$orderToken}");

        if (!$orderResponse->successful()) {
            return null;
        }

        $order = $orderResponse->json();
        if (!is_array($order) || strtoupper((string) ($order['status'] ?? '')) !== 'COMPLETED') {
            return null;
        }

        $customId = trim((string) data_get($order, 'purchase_units.0.custom_id', ''));
        if (!str_starts_with($customId, 'website_checkout:' . (string) $intent->uuid . ':')) {
            return null;
        }

        if (trim((string) data_get($order, 'purchase_units.0.payments.captures.0.id', '')) === '') {
            return null;
        }

        return $order;
    }

    /**
     * @param array<string, mixed> $extraMetadata
     */
    private function markIntentFailed(BillingIntent $intent, string $reason, array $extraMetadata = []): BillingIntent
    {
        // Read the row again under its lock. The copy passed in can be out of
        // date: another request or Stripe's webhook may have completed the
        // checkout since it was loaded, and writing 'failed' over that told a
        // buyer who had paid that it did not go through, and threw away the
        // payment details saved on the intent.
        return DB::transaction(function () use ($intent, $reason, $extraMetadata): BillingIntent {
            $lockedIntent = BillingIntent::query()
                ->whereKey((int) $intent->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedIntent instanceof BillingIntent) {
                return $intent;
            }

            if ((string) $lockedIntent->status === 'completed') {
                return $lockedIntent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $lockedIntent;
            }

            $metadata = is_array($lockedIntent->metadata) ? $lockedIntent->metadata : [];
            $metadata = array_merge($metadata, $extraMetadata, [
                'failure_reason' => trim($reason) !== '' ? trim($reason) : 'Checkout did not complete.',
            ]);

            $lockedIntent->forceFill([
                'status' => 'failed',
                'failed_at' => now(),
                'completed_at' => null,
                'metadata' => $metadata,
            ])->save();

            return $lockedIntent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $lockedIntent;
        });
    }

    private function planSupportsRecurringCollection(MembershipPlan $plan): bool
    {
        if (!(bool) $plan->auto_renew) {
            return false;
        }

        $billingPeriod = MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period);

        return in_array($billingPeriod, ['daily', 'weekly', 'monthly', 'bi_annual', 'yearly'], true);
    }

    private function stripeRecurringIntervalForPlan(MembershipPlan $plan): ?string
    {
        return match (MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period)) {
            'daily' => 'day',
            'weekly' => 'week',
            'monthly' => 'month',
            'bi_annual' => 'month',
            'yearly' => 'year',
            default => null,
        };
    }

    private function stripeRecurringIntervalCountForPlan(MembershipPlan $plan): int
    {
        $interval = max(1, (int) ($plan->billing_interval ?: 1));

        return MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period) === 'bi_annual'
            ? 6 * $interval
            : $interval;
    }

    /**
     * The buyer must have paid what this checkout asked for: the amount the
     * intent recorded when it started, plan price and any joining fee
     * together. Checking against the plan's price now turned away a payment
     * already taken whenever the owner changed the price while the buyer was
     * paying. An intent with no amount on file is checked against the plan
     * price and the fee it recorded.
     */
    /**
     * The total Stripe was asked for, in minor units: the plan line plus the
     * joining fee line, converted the same way the lines were. The plan part
     * is taken from the intent, which recorded the price when the checkout
     * started, so an owner changing the price while the buyer pays does not
     * turn the payment away.
     */
    private function expectedStripeMinorTotal(MembershipPlan $plan, BillingIntent $intent): int
    {
        $currency = strtoupper(trim((string) ($intent->currency ?? ''))) ?: (string) ($plan->currency ?: 'GBP');
        $fee = $this->intentJoiningFee($intent);
        $planPart = (float) $intent->amount > 0
            ? round((float) $intent->amount - $fee, 2)
            : (float) $plan->price;

        return StripeMinorUnits::fromAmount($planPart, $currency)
            + StripeMinorUnits::fromAmount($fee, $currency);
    }

    private function providerAmountMatchesPlan(float $providerAmount, MembershipPlan $plan, ?BillingIntent $intent = null): bool
    {
        $expected = $intent !== null ? round((float) $intent->amount, 2) : 0.0;
        if ($expected <= 0) {
            $expected = (float) $plan->price + ($intent !== null ? $this->intentJoiningFee($intent) : 0.0);
        }

        return abs($providerAmount - $expected) < 0.01;
    }

    /**
     * The plan's one-off joining fee, or 0 when it has none.
     */
    private function joiningFeeFor(MembershipPlan $plan): float
    {
        return max(0.0, round((float) ($plan->joining_fee ?? 0), 2));
    }

    /**
     * The joining fee this checkout asked for. A checkout started before the
     * fee was charged has none recorded: it asked for the plan price alone.
     */
    private function intentJoiningFee(BillingIntent $intent): float
    {
        return max(0.0, round((float) data_get($intent->metadata, 'joining_fee', 0), 2));
    }

    /**
     * Creates a membership sold here. One that does not renew by itself (a
     * day pass, or one period paid for once) is created on the gym's clock
     * and dated today at the gym; $create is given that date. One that
     * renews by itself is given null and created on the request's clock,
     * as before.
     *
     * A visitor who is not signed in, and the Stripe webhook, run on the
     * server's UTC clock, which east of UTC is still yesterday in the gym's
     * early morning. A day pass bought then was dated yesterday and had run
     * out before the visitor reached the door, so they were asked to pay
     * again. The check for a membership they already hold runs on the gym's
     * clock too, and so does the retiring of a day pass whose day has gone:
     * on the UTC clock yesterday's pass, dated on the gym's calendar, had
     * not run out yet, so a pass bought the next morning was refused as a
     * second membership after the money had been taken.
     *
     * The renewal code is built around the UTC date of one that renews by
     * itself: the first invoice.paid webhook moves a Stripe subscription
     * onto the gym's calendar, and east of UTC a contract dated in UTC ends
     * the day before Stripe's renewal, so the nightly run on the end date
     * still cancels the subscription before a 13th payment if Stripe was
     * not told to stop (ProcessBilling::contractsEndingBeforeTheirDueDate).
     * Dated on the gym's calendar, the contract would end on the renewal day
     * itself, after Stripe had taken it.
     *
     * @param callable(?Carbon): Membership $create
     */
    private function createMembershipForSale(?Gym $gym, MembershipPlan $plan, bool $renews, callable $create): Membership
    {
        if ($renews || $plan->forcesAutomaticRenewal()) {
            return $create(null);
        }

        $previousTimezone = (string) config('app.timezone', 'UTC');
        $gymTimezone = trim((string) ($gym?->timezone ?? ''));
        TenantContext::applyGymTimezone($gymTimezone !== '' ? $gymTimezone : $previousTimezone);

        try {
            // Midnight today at the gym, so the end date worked out from it
            // lands on the right day too.
            return $create(Carbon::today());
        } finally {
            TenantContext::applyGymTimezone($previousTimezone);
        }
    }

    /**
     * The currency the buyer paid must be the one this checkout asked for,
     * which the intent recorded when it started. The plan's own currency can
     * change while the buyer is paying (the owner changes the gym's currency
     * and the plans follow it), and checking against that turned away a
     * payment the provider had already taken.
     */
    private function providerCurrencyMatchesPlan(string $providerCurrency, MembershipPlan $plan, ?BillingIntent $intent = null): bool
    {
        $expected = strtoupper(trim((string) ($intent?->currency ?? '')));
        if ($expected === '') {
            $expected = strtoupper((string) ($plan->currency ?: 'GBP'));
        }

        return strtoupper(trim($providerCurrency)) === $expected;
    }

    private function resolveStripeSecret(): string
    {
        $secret = trim((string) config('services.stripe.secret', ''));
        if ($secret !== '') {
            return $secret;
        }

        throw new RuntimeException('Stripe is not configured for this environment.');
    }

    /**
     * @return array{secret: string, connected_account_id: ?string}
     */
    private function resolveStripeCheckoutCredentials(Gym $gym): array
    {
        $connection = GymPaymentConnection::findForGym((int) $gym->id, 'stripe', 'connected', latest: true);
        if (!$connection instanceof GymPaymentConnection) {
            throw new RuntimeException('Stripe is not configured for this gym.');
        }

        $stripePartnerService = app(StripePartnerService::class);
        $connection = $stripePartnerService->refreshConnectionVerificationStatus($connection);
        $verification = $stripePartnerService->connectionVerificationSummary($connection);
        if (!(bool) ($verification['is_ready_for_payments'] ?? false)) {
            throw new RuntimeException('Stripe is not configured for this gym.');
        }

        $connectedAccountId = trim((string) ($connection->provider_account_id ?? ''));
        if ($connectedAccountId === '') {
            throw new RuntimeException('Stripe is not configured for this gym.');
        }

        $platformSecret = trim((string) config('services.stripe.secret', ''));
        if ($platformSecret !== '') {
            return [
                'secret' => $platformSecret,
                'connected_account_id' => $connectedAccountId,
            ];
        }

        $connectedAccountToken = trim((string) ($connection->access_token ?? ''));
        if ($connectedAccountToken !== '') {
            return [
                'secret' => $connectedAccountToken,
                'connected_account_id' => null,
            ];
        }

        return [
            'secret' => $this->resolveStripeSecret(),
            'connected_account_id' => null,
        ];
    }

    private function paypalAccessToken(?Gym $gym = null): string
    {
        $clientId = trim((string) ($gym?->getSetting('integrations.paypal.client_id', '') ?? ''));
        $secret = trim((string) ($gym?->getSetting('integrations.paypal.secret', '') ?? ''));

        if ($clientId === '') {
            $clientId = (string) config('services.paypal.client_id', '');
        }
        if ($secret === '') {
            $secret = (string) config('services.paypal.secret', '');
        }

        $baseUrl = $this->paypalBaseUrlForGym($gym);

        if ($clientId === '' || $secret === '' || $baseUrl === '') {
            throw new RuntimeException('PayPal is not configured for this environment.');
        }

        $response = Http::asForm()
            ->withBasicAuth($clientId, $secret)
            ->post("{$baseUrl}/v1/oauth2/token", [
                'grant_type' => 'client_credentials',
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Unable to authenticate with PayPal.');
        }

        $token = (string) $response->json('access_token', '');
        if ($token === '') {
            throw new RuntimeException('PayPal access token is missing.');
        }

        return $token;
    }

    private function paypalEnvironmentForGym(?Gym $gym = null): string
    {
        $value = strtolower(trim((string) ($gym?->getSetting('integrations.paypal.environment', 'sandbox') ?? 'sandbox')));

        return in_array($value, ['sandbox', 'live'], true) ? $value : 'sandbox';
    }

    private function paypalBaseUrlForGym(?Gym $gym = null): string
    {
        $defaultBaseUrl = trim((string) config('services.paypal.base_url', ''));
        $sandboxUrl = trim((string) config('services.paypal.base_url_sandbox', $defaultBaseUrl !== '' ? $defaultBaseUrl : 'https://api-m.sandbox.paypal.com'));
        $liveUrl = trim((string) config('services.paypal.base_url_live', $defaultBaseUrl !== '' ? $defaultBaseUrl : 'https://api-m.paypal.com'));

        $environment = $this->paypalEnvironmentForGym($gym);
        $baseUrl = $environment === 'live' ? $liveUrl : $sandboxUrl;

        return rtrim($baseUrl, '/');
    }

    private function memberPortalCheckoutUrlForPlan(?MembershipPlan $plan): string
    {
        $query = [];
        if ($plan instanceof MembershipPlan) {
            $query['plan'] = $plan->id;
        }

        return route('member.billing.setup.show', $query, absolute: false);
    }

    private function findMemberByEmail(Gym $gym, string $email): ?User
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('role', 'member')
            ->whereRaw('LOWER(email) = ?', [$normalized])
            ->whereNull('deleted_at')
            ->first();

        return $member instanceof User ? $member : null;
    }

    private function websiteIsPublished(Gym $gym): bool
    {
        return $gym->hasFeature('website')
            && strtolower((string) data_get($gym->settings, 'website.status', 'draft')) === 'published';
    }
}
