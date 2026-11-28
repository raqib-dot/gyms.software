<?php

namespace App\Http\Controllers\Webhooks;

use App\Exceptions\MembershipException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\TenantWebsite\WebsiteMembershipCheckoutController;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\ShopOrder;
use App\Models\StripePaymentFailure;
use App\Notifications\PlatformBillingFailedNotification;
use App\Services\ClusterContext;
use App\Services\ClusterSyncJobService;
use App\Services\GymStaffNotifier;
use App\Services\HardwareCheckoutService;
use App\Services\MemberPayNowRecorder;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipService;
use App\Services\SkipBillingService;
use App\Services\SmsBillingService;
use App\Services\StripePartnerService;
use App\Services\StripeSubscriptionPackageSyncService;
use App\Support\Billing\PlatformGymLocator;
use App\Support\Billing\PlatformTrialUsage;
use App\Support\Payments\StripeMinorUnits;
use App\Support\Payments\StripeSubscriptionPeriod;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Stripe\Stripe;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;

class StripeWebhookController extends Controller
{
    public const FORWARD_ENDPOINT = '/api/internal/billing/stripe-events/forwarded';

    /**
     * How many times the retry queue tries to pass an event on before it
     * gives up. Stripe was told the event arrived and will not send it
     * again, so the default (about 9 hours) lost renewals and failed payments
     * whenever a node was down overnight. The queue waits at most 30 minutes
     * between tries, so 340 tries is about a week. Stripe keeps events for
     * 30 days and the node reads the event back from Stripe, so a late try
     * still works.
     */
    public const FORWARD_MAX_ATTEMPTS = 340;

    /**
     * Set when the admin node passed this event on because this node hosts
     * the gym. A forwarded event is never passed on again.
     */
    protected bool $forwarded = false;

    /**
     * On a forwarded event, the uuid of the gym the admin node matched it
     * to (by the event's own gym uuid, or by Stripe's subscription id).
     */
    protected string $forwardedGymUuid = '';

    /**
     * The subscription this request asked Stripe to end after its month,
     * so it can be set back when the gym turns out to have just moved to a
     * paid plan.
     */
    protected ?string $trialStopSentFor = null;

    public function __construct()
    {
        $secret = (string) config('services.stripe.secret', '');
        if ($secret !== '') {
            Stripe::setApiKey($secret);
        }
    }

    /**
     * Handle incoming Stripe webhooks.
     */
    public function handle(Request $request): Response
    {
        $startedAt = microtime(true);
        $diagnostics = [
            'verification_status' => 'error',
            'event_type' => null,
            'event_id' => null,
            'livemode' => null,
            'connected_account_id' => null,
            'gym_id' => null,
        ];

        $response = $this->processWebhook($request, $diagnostics);

        $this->recordWebhookAttempt($request, $diagnostics, $response, $startedAt);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $diagnostics
     */
    protected function processWebhook(Request $request, array &$diagnostics): Response
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $webhookSecret = trim((string) config('services.stripe.webhook_secret', ''));

        // Stripe signs the endpoint for gyms' own accounts (member invoices,
        // pay-now checkouts, off-session charges) with a secret of its own,
        // saved on the admin Stripe Connect page. Checking only the platform
        // secret turned every one of those events away as a bad signature.
        $connectSecrets = array_values(array_filter(
            app(StripePartnerService::class)->connectWebhookSecrets(),
            static fn (string $secret): bool => $secret !== $webhookSecret,
        ));

        if ($webhookSecret === '' && $connectSecrets === []) {
            Log::warning('Stripe webhook received but no webhook secret configured');
            $diagnostics['verification_status'] = 'missing_secret';
            return response('Webhook secret not configured', 500);
        }

        $candidates = [];
        if ($webhookSecret !== '') {
            $candidates[] = ['secret' => $webhookSecret, 'connect' => false];
        }
        foreach ($connectSecrets as $connectSecret) {
            $candidates[] = ['secret' => $connectSecret, 'connect' => true];
        }

        $event = null;
        $verifiedWithConnectSecret = false;
        $signatureError = null;

        try {
            foreach ($candidates as $candidate) {
                try {
                    $event = Webhook::constructEvent($payload, $sigHeader, $candidate['secret']);
                    $verifiedWithConnectSecret = $candidate['connect'];
                    break;
                } catch (SignatureVerificationException $e) {
                    $signatureError = $e;
                }
            }
        } catch (\Exception $e) {
            Log::error('Stripe webhook error', [
                'error' => $e->getMessage(),
            ]);
            return response('Webhook error', 400);
        }

        if ($event === null && $webhookSecret === '') {
            // Most likely a platform-account event, which cannot be checked
            // until the platform secret is saved. Same answer as before the
            // Connect secret was tried.
            Log::warning('Stripe webhook received but no webhook secret configured');
            $diagnostics['verification_status'] = 'missing_secret';
            return response('Webhook secret not configured', 500);
        }

        if ($event === null) {
            Log::warning('Stripe webhook signature verification failed', [
                'error' => $signatureError?->getMessage(),
            ]);
            $diagnostics['verification_status'] = 'invalid_signature';
            return response('Invalid signature', 400);
        }

        // The Connect secret only vouches for events from gyms' accounts. An
        // event without one would drive the owner-subscription handlers, which
        // only the platform endpoint's own secret may do.
        if ($verifiedWithConnectSecret && trim((string) ($event->account ?? '')) === '') {
            Log::warning('Stripe webhook signed with the Connect secret carries no connected account', [
                'type' => (string) ($event->type ?? ''),
                'id' => (string) ($event->id ?? ''),
            ]);
            $diagnostics['verification_status'] = 'invalid_signature';
            return response('Invalid signature', 400);
        }

        $diagnostics['verification_status'] = 'verified';
        $diagnostics['event_type'] = (string) $event->type;
        $diagnostics['event_id'] = (string) $event->id;
        $diagnostics['livemode'] = (bool) ($event->livemode ?? false);

        $connectContext = $this->resolveConnectGymContext($event);
        $diagnostics['connected_account_id'] = $connectContext['connected_account_id'] ?? null;
        $diagnostics['gym_id'] = $connectContext['connected_gym']?->id ?? null;
        if (!empty($connectContext['error']) && ($connectContext['not_held'] ?? false) === true) {
            // Stripe sends this endpoint the events of every gym's own
            // account, and a gym hosted on another node is not in this node's
            // database. Retrying cannot change that, and days of failed
            // deliveries can get the endpoint switched off for the gyms that
            // are here. Answered as received, as the account-events endpoint
            // does. Nothing forwards it to the node that hosts the gym yet, so
            // it is logged as a warning: that gym's event is not recorded.
            Log::warning('Stripe webhook is for a connected account this node does not hold; not recorded', [
                'type' => $event->type,
                'id' => $event->id,
                'account' => $connectContext['connected_account_id'] ?? null,
            ]);

            return response('Account is not held on this node', 200);
        }

        if (!empty($connectContext['error'])) {
            Log::warning('Stripe webhook connect-account resolution failed', [
                'type' => $event->type,
                'id' => $event->id,
                'account' => $connectContext['connected_account_id'] ?? null,
                'error' => $connectContext['error'],
            ]);

            return response((string) $connectContext['error'], 400);
        }

        // A gym's account has the same id in test and live mode, and Stripe
        // sends test-mode events from connected accounts to a live Connect
        // endpoint as well. Without this a test charge on a live gym's
        // account would be written into its real ledger.
        if ($verifiedWithConnectSecret && ($connectContext['connected_gym'] ?? null) instanceof Gym) {
            $expectedLivemode = $this->connectedAccountLivemode($connectContext['connection'] ?? null);
            $eventLivemode = (bool) ($event->livemode ?? false);

            if ($expectedLivemode !== null && $eventLivemode !== $expectedLivemode) {
                Log::warning('Stripe webhook from a gym account is in the other mode (test or live); not recorded', [
                    'type' => $event->type,
                    'id' => $event->id,
                    'account' => $connectContext['connected_account_id'] ?? null,
                    'gym_id' => $connectContext['connected_gym']->id,
                    'event_livemode' => $eventLivemode,
                ]);

                return response('Event mode does not match this gym\'s Stripe account', 200);
            }
        }

        Log::info('Stripe webhook received', [
            'type' => $event->type,
            'id' => $event->id,
            'account' => $connectContext['connected_account_id'] ?? null,
            'gym_id' => $connectContext['connected_gym']?->id ?? null,
        ]);

        return $this->dispatchEvent($event, $connectContext);
    }

    /**
     * Handle a platform event the admin node passed on because this node
     * hosts the gym it is about. The caller read the event back from Stripe
     * by its id, so it is Stripe's own record, not a body anyone could post.
     *
     * $gymUuid is the gym the admin node matched the event to. It is used
     * when the event itself does not say which gym it is for: subscriptions
     * made before the uuid was added to their metadata, on a gym whose copy
     * here does not store the subscription id.
     */
    public function handleForwardedEvent(object $event, ?string $gymUuid = null): Response
    {
        // Events on a gym's connected account reach the node through the
        // gym's own connection, never by forwarding.
        if (trim((string) ($event->account ?? '')) !== '') {
            return response('Connected account events are not forwarded', 200);
        }

        $this->forwarded = true;
        $this->forwardedGymUuid = trim((string) $gymUuid);

        Log::info('Stripe webhook forwarded by the admin node', [
            'type' => (string) ($event->type ?? ''),
            'id' => (string) ($event->id ?? ''),
        ]);

        return $this->dispatchEvent($event, $this->resolveConnectGymContext($event));
    }

    /**
     * @param  array<string, mixed>  $connectContext
     */
    protected function dispatchEvent(object $event, array $connectContext): Response
    {
        return match ($event->type) {
            'customer.subscription.created' => $this->handleSubscriptionCreated($event, $connectContext),
            'customer.subscription.updated' => $this->handleSubscriptionUpdated($event, $connectContext),
            'customer.subscription.deleted' => $this->handleSubscriptionDeleted($event, $connectContext),
            'invoice.paid',
            // Stripe raises payment_succeeded rather than paid when an invoice
            // is settled from an account's Stripe balance, which is how a
            // balance-funded platform subscription renews.
            'invoice.payment_succeeded' => $this->handleInvoicePaid($event, $connectContext),
            'invoice.payment_failed' => $this->handleInvoicePaymentFailed($event, $connectContext),
            'checkout.session.completed' => $this->handleCheckoutSessionCompleted($event, $connectContext),
            'payment_intent.succeeded',
            'payment_intent.payment_failed' => $this->handleConnectPaymentIntent($event, $connectContext),
            'charge.refunded' => $this->handleConnectChargeRefunded($event, $connectContext),
            default => response('Unhandled event type', 200),
        };
    }

    /**
     * A card payment refunded on a gym's own Stripe account, most often by
     * the gym in its Stripe dashboard. Until this was handled, such a refund
     * never reached the app: the sale stayed in the takings at full value
     * and a membership sold with it stayed active.
     *
     * Only the gym whose account sent the event, and each refund only once
     * (StripeChargeRefundRecorder). When Stripe cannot be read the answer is
     * an error, so Stripe sends the event again.
     *
     * @param  array<string, mixed>  $connectContext
     */
    protected function handleConnectChargeRefunded(object $event, array $connectContext): Response
    {
        /** @var Gym|null $gym */
        $gym = $connectContext['connected_gym'] ?? null;
        $charge = $event->data->object ?? null;

        if (!$this->isConnectScopedEvent($connectContext) || !$gym instanceof Gym || !is_object($charge)) {
            return response('OK', 200);
        }

        try {
            $outcome = app(\App\Services\StripeChargeRefundRecorder::class)
                ->record($gym, (string) ($connectContext['connected_account_id'] ?? ''), $charge);
        } catch (\Throwable $e) {
            Log::warning('A refund made in Stripe could not be booked yet; Stripe will send it again', [
                'gym_id' => $gym->id,
                'event' => (string) ($event->id ?? ''),
                'charge' => (string) data_get($charge, 'id', ''),
                'error' => $e->getMessage(),
            ]);

            return response('Refund could not be booked', 500);
        }

        return response($outcome === 'booked' ? 'Refund booked' : 'OK', 200);
    }

    /**
     * Persist one delivery record so the admin Stripe partner overview can
     * report webhook health from real delivery history.
     *
     * @param  array<string, mixed>  $diagnostics
     */
    protected function recordWebhookAttempt(Request $request, array $diagnostics, Response $response, float $startedAt): void
    {
        try {
            AuditLog::query()->create([
                'gym_id' => $diagnostics['gym_id'] ?? null,
                'user_id' => null,
                'auditable_type' => 'App\\Models\\System',
                'auditable_id' => 0,
                'event' => 'stripe_webhook',
                'old_values' => null,
                'new_values' => [
                    'verification_status' => (string) $diagnostics['verification_status'],
                    'event_type' => $diagnostics['event_type'],
                    'event_id' => $diagnostics['event_id'],
                    'livemode' => $diagnostics['livemode'],
                    'connected_account_id' => $diagnostics['connected_account_id'],
                    'response_status' => $response->getStatusCode(),
                    'response_message' => mb_substr((string) $response->getContent(), 0, 240),
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ],
                'ip_address' => $request->ip(),
                'user_agent' => (string) $request->userAgent(),
                'url' => $request->fullUrl(),
                'notes' => 'Stripe webhook ' . (string) $diagnostics['verification_status'],
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Failed to persist Stripe webhook diagnostics record', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    protected function handleSubscriptionCreated($event, array $connectContext = []): Response
    {
        if ($this->isConnectScopedEvent($connectContext)) {
            return $this->acknowledgeConnectScopedEvent($event, 'customer.subscription.created', $connectContext);
        }

        $subscription = $event->data->object;
        $gymId = $subscription->metadata->gym_id ?? null;

        if (!$gymId
            && trim((string) data_get($subscription, 'metadata.gym_uuid', '')) === ''
            && !($this->forwarded && $this->forwardedGymUuid !== '')) {
            Log::warning('Stripe subscription created but no gym_id in metadata', [
                'subscription_id' => $subscription->id,
            ]);
            return response('Missing gym_id', 200);
        }

        $gym = PlatformGymLocator::hostedGymForSubscription($subscription)
            ?? $this->gymNamedByAdminNode((string) data_get($subscription, 'metadata.gym_uuid', ''));
        if (!$gym) {
            return $this->platformGymNotHostedHere($event, $subscription, 'customer.subscription.created');
        }

        // This event can be a late one about a subscription that has since
        // ended: Stripe resends for up to three days. Writing it would put
        // the gym on the dead subscription, and from then on every event
        // about its real one would be ignored as old.
        $storedSubscriptionId = trim((string) $gym->stripe_subscription_id);
        $current = null;
        if ($this->forwarded) {
            // Passed on by the admin node, which keeps trying for about a
            // week and sends again the events it once gave up on. By then
            // the subscription can have ended, or the gym can have moved on
            // to another plan or missed a payment. So the subscription as
            // Stripe has it now is written, never the event's old copy.
            $current = $this->retrieveCurrentSubscription($gym, (string) $subscription->id);
            if ($current === null) {
                // The admin node tries again.
                return response('Subscription could not be checked', 500);
            }
            if ($this->isLateForwardedCreatedEvent($event, $gym, $current)) {
                return response('OK', 200);
            }
            $subscription = $current;
        } elseif ($storedSubscriptionId !== '' && $storedSubscriptionId !== (string) $subscription->id) {
            // The gym is on another subscription.
            $late = $this->isLateCreatedEvent($event, $gym, $subscription);
            if ($late === null) {
                // Stripe resends on an error.
                return response('Subscription could not be checked', 500);
            }
            if ($late) {
                return response('OK', 200);
            }
        }

        $updates = [
            'stripe_subscription_id' => $subscription->id,
            'gym_package_id' => $subscription->metadata->package_id ?? null,
            'subscription_status' => $this->mapStripeStatus((string) $subscription->status),
            'subscription_ends_at' => StripeSubscriptionPeriod::currentPeriodEndsAt($subscription),
        ];
        // Only a subscription read back from Stripe can already be set to
        // end. The trial terms below still put a running trial on "trial".
        if ((bool) data_get($subscription, 'cancel_at_period_end', false)) {
            $updates['subscription_status'] = 'cancelling';
        }
        // An owner who paid for the trial and closed the tab never reaches
        // the success page, so the trial terms are set here as well.
        $isTrial = $this->applyTrialTerms($gym, $subscription, $updates);

        if ($isTrial) {
            $current ??= $this->retrieveCurrentSubscription($gym, (string) $subscription->id);
            if ($current === null) {
                // Stripe resends on an error.
                return response('Trial subscription could not be checked', 500);
            }
            if (!$this->isRunningTrial($current)) {
                return $this->ignoreOutdatedTrialEvent($gym, $subscription, 'customer.subscription.created');
            }
            // Straight after the read, so an owner who moves to a paid plan
            // meanwhile is not set to end. On an error nothing is written
            // and Stripe resends the event.
            if (!$this->stopTrialRenewing($gym, $current)) {
                return response('Trial subscription not set to end', 500);
            }
            if ($this->planChangedAfterTrialStop($gym, $current)) {
                return response('Gym plan changed while the trial was checked', 500);
            }
        }

        $gym->update($updates);
        $this->endBillingSkip($gym, (string) $subscription->id);
        $this->syncPackageFromStripePrice($gym->fresh() ?? $gym, $subscription);

        Log::info('Gym subscription created via webhook', [
            'gym_id' => $gym->id,
            'subscription_id' => $subscription->id,
            'status' => $subscription->status,
        ]);

        return response('OK', 200);
    }

    protected function handleSubscriptionUpdated($event, array $connectContext = []): Response
    {
        if ($this->isConnectScopedEvent($connectContext)) {
            return $this->syncConnectMemberSubscription($event, 'customer.subscription.updated', $connectContext);
        }

        $subscription = $event->data->object;

        $gym = PlatformGymLocator::hostedGymForSubscription($subscription)
            ?? $this->gymNamedByAdminNode((string) data_get($subscription, 'metadata.gym_uuid', ''));

        if (!$gym) {
            return $this->platformGymNotHostedHere($event, $subscription, 'customer.subscription.updated');
        }

        if ($this->isOldSubscriptionOf($gym, $subscription)) {
            return response('OK', 200);
        }

        // Webhooks can arrive out of order. Ignore stale subscription.updated events so
        // we don't regress a freshly-upgraded active plan back to a deferred/cancelling state.
        // Not for a passed-on event: that one writes the subscription as
        // Stripe has it now (below), so its age cannot undo anything. It can
        // wait in the admin's retry queue for days while the gym changes
        // here, and dropping it then lost an "unpaid" or a cancellation.
        if (!$this->forwarded && isset($event->created) && is_numeric($event->created) && $gym->updated_at) {
            $eventCreatedAt = \Carbon\Carbon::createFromTimestamp((int) $event->created, date_default_timezone_get());
            if ($eventCreatedAt->lt($gym->updated_at->copy()->subSeconds(5))) {
                Log::info('Ignoring stale Stripe subscription.updated event', [
                    'gym_id' => $gym->id,
                    'subscription_id' => $subscription->id,
                    'event_created_at' => $eventCreatedAt->toIso8601String(),
                    'gym_updated_at' => $gym->updated_at->toIso8601String(),
                ]);

                return response('OK', 200);
            }
        }

        $current = null;
        if ($this->forwarded) {
            // Passed on by the admin node, which keeps trying for about a
            // week and sends again the events it once gave up on, each on
            // its own schedule. So one gym's events can arrive in any order,
            // and an older one can find the gym unchanged: an "unpaid" sent
            // before the owner paid would lock out a gym that has paid. The
            // subscription as Stripe has it now is written instead, never
            // the event's old copy, so every order ends in Stripe's state.
            $current = $this->retrieveCurrentSubscription($gym, (string) $subscription->id);
            if ($current === null) {
                // The admin node tries again.
                return response('Subscription could not be checked', 500);
            }
            if ($this->subscriptionHasEnded($current) && trim((string) $gym->stripe_subscription_id) === '') {
                // The plan's end has already cleared it here. The gym may
                // have been given another plan since, which this must not end.
                Log::info('Ignoring a forwarded update about a subscription that has ended and the gym no longer stores', [
                    'gym_id' => $gym->id,
                    'subscription_id' => (string) $subscription->id,
                    'subscription_status' => (string) data_get($current, 'status', ''),
                ]);

                return response('OK', 200);
            }
            $subscription = $current;
        }

        $mappedStatus = $this->mapStripeStatus((string) $subscription->status);
        $hasEnded = in_array($mappedStatus, ['cancelled', 'expired'], true);

        $updates = [
            'subscription_status' => $mappedStatus,
        ];

        $periodEndsAt = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription);
        if ($periodEndsAt !== null) {
            $updates['subscription_ends_at'] = $periodEndsAt;
        }

        // A subscription read back from Stripe after it ended can still say
        // it was set to end at the period end. It has ended, so it is
        // cleared below rather than shown as cancelling.
        $endsAtPeriodEnd = (bool) ($subscription->cancel_at_period_end ?? false)
            && !($this->forwarded && $hasEnded);

        // If subscription is being cancelled at period end
        if ($endsAtPeriodEnd) {
            $updates['subscription_status'] = 'cancelling';
        } elseif ($hasEnded) {
            // Subscription has fully ended; the gym now has no active platform plan.
            $updates['gym_package_id'] = null;
            $updates['stripe_subscription_id'] = null;
            $updates['subscription_ends_at'] = $periodEndsAt ?? now();
            $this->clearPackageAssignment($gym, $updates);
            PlatformTrialUsage::rememberIfWasOnTrial($gym, [data_get($subscription, 'metadata.package_id')], $updates);
        }

        // Update package if changed. Metadata that still names the trial on
        // a subscription billed at a paid price (changed by hand in Stripe)
        // is not the plan the gym pays for: the price sync below sets that
        // one, so the gym does not flip back to the trial on every update.
        $packageId = $subscription->metadata->package_id ?? null;
        if ($packageId && !array_key_exists('gym_package_id', $updates)
            && !(PlatformTrialUsage::isTrialPackageId($packageId) && PlatformTrialUsage::isPricedOnPaidPackage($subscription))) {
            $updates['gym_package_id'] = $packageId;
        }

        // A running trial stays a trial that ends after its month. Without
        // this a trial set to end shows as "cancelling", which offers the
        // owner a Resume button, and one turned back on in Stripe would
        // renew at the trial price every month.
        $trialUpdates = $updates;
        $isTrial = !$hasEnded
            && $this->applyTrialTerms($gym, $subscription, $trialUpdates);

        // An event sent while the gym was on its trial can arrive after the
        // owner moved to a paid plan or the trial ended. Writing it then
        // would put a paying gym back on a trial that locks it out. A
        // passed-on event has already been read back above.
        if ($isTrial) {
            $current ??= $this->retrieveCurrentSubscription($gym, (string) $subscription->id);
            if ($current === null) {
                return response('Trial subscription could not be checked', 500);
            }
            if (!$this->isRunningTrial($current)) {
                return $this->ignoreOutdatedTrialEvent($gym, $subscription, 'customer.subscription.updated');
            }

            if ($this->isTrialRenewingPastFirstMonth($current)) {
                // Set up before trials were stopped here, and paid for month
                // after month. Ending it now would lock the gym out at the
                // end of this month with no warning, so it keeps running on
                // its current terms until support has told the owner.
                $this->leaveRenewedTrialRunning($gym, $current, 'customer.subscription.updated');
                PlatformTrialUsage::markUsed($gym, $updates);
            } else {
                if (!$this->stopTrialRenewing($gym, $current)) {
                    return response('Trial subscription not set to end', 500);
                }
                if ($this->planChangedAfterTrialStop($gym, $current)) {
                    return response('Gym plan changed while the trial was checked', 500);
                }
                $updates = $trialUpdates;
            }
        }

        $gym->update($updates);
        if (! in_array((string) ($updates['subscription_status'] ?? ''), ['cancelled', 'expired'], true)) {
            $this->syncPackageFromStripePrice($gym->fresh() ?? $gym, $subscription);
        }

        Log::info('Gym subscription updated via webhook', [
            'gym_id' => $gym->id,
            'subscription_id' => $subscription->id,
            'status' => $subscription->status,
        ]);

        return response('OK', 200);
    }

    /**
     * Stripe is billing this gym's package now, so a skip on it is over: the
     * gym pays like any other and counts towards platform revenue again.
     */
    protected function endBillingSkip(Gym $gym, string $subscriptionId): void
    {
        try {
            if (app(SkipBillingService::class)->endForStripeBilling($gym, $subscriptionId)) {
                Log::info('Billing skip ended because Stripe is billing the gym', [
                    'gym_id' => $gym->id,
                    'subscription_id' => $subscriptionId,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Unable to end the billing skip after a Stripe billing event', [
                'gym_id' => $gym->id,
                'subscription_id' => $subscriptionId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    protected function syncPackageFromStripePrice(Gym $gym, mixed $subscription): void
    {
        try {
            app(StripeSubscriptionPackageSyncService::class)->syncGymPackageFromSubscription($gym, $subscription);
        } catch (\Throwable $e) {
            Log::warning('Unable to sync gym package from Stripe subscription price', [
                'gym_id' => $gym->id,
                'subscription_id' => (string) data_get($subscription, 'id', ''),
                'message' => $e->getMessage(),
            ]);
        }
    }

    protected function handleSubscriptionDeleted($event, array $connectContext = []): Response
    {
        if ($this->isConnectScopedEvent($connectContext)) {
            return $this->syncConnectMemberSubscription($event, 'customer.subscription.deleted', $connectContext);
        }

        $subscription = $event->data->object;

        $gym = PlatformGymLocator::hostedGymForSubscription($subscription)
            ?? $this->gymNamedByAdminNode((string) data_get($subscription, 'metadata.gym_uuid', ''));

        if (!$gym) {
            return $this->platformGymNotHostedHere($event, $subscription, 'customer.subscription.deleted');
        }

        if ($this->isOldSubscriptionOf($gym, $subscription)) {
            return response('OK', 200);
        }

        $updates = [
            'subscription_status' => 'cancelled',
            'gym_package_id' => null,
            'stripe_subscription_id' => null,
            'trial_ends_at' => null,
            'subscription_ends_at' => StripeSubscriptionPeriod::currentPeriodEndsAt($subscription) ?? now(),
        ];
        $this->clearPackageAssignment($gym, $updates);
        // The subscription id and trial end date are cleared here, and those
        // were all checkout looked at, so keep a note that the trial is used.
        PlatformTrialUsage::rememberIfWasOnTrial($gym, [data_get($subscription, 'metadata.package_id')], $updates);

        $gym->update($updates);

        Log::info('Gym subscription cancelled via webhook', [
            'gym_id' => $gym->id,
            'subscription_id' => $subscription->id,
        ]);

        return response('OK', 200);
    }

    /**
     * The gym's settings name its package too, and the effective package is
     * read from there before the gym_package_id column. Left on a plan that
     * has ended, billing showed it as the current plan and would not sell it
     * to the gym again.
     *
     * @param  array<string, mixed>  $updates
     */
    protected function clearPackageAssignment(Gym $gym, array &$updates): void
    {
        $settings = is_array($updates['settings'] ?? null)
            ? $updates['settings']
            : (is_array($gym->settings) ? $gym->settings : []);

        if (data_get($settings, 'package_assignment.gym_package_id') === null
            && data_get($settings, 'package_assignment.effective_package_id') === null) {
            return;
        }

        data_set($settings, 'package_assignment.gym_package_id', null);
        data_set($settings, 'package_assignment.effective_package_id', null);
        $updates['settings'] = $settings;
    }

    /**
     * Put a running £0.99 trial subscription on its trial terms: status
     * "trial", ending with the paid month, and marked as used. This is what
     * the success page does when the owner comes back from Checkout.
     *
     * Returns whether the subscription is a trial subscription at all. One
     * that Stripe bills at a paid plan's price is not, whatever its metadata
     * says.
     *
     * @param  array<string, mixed>  $updates
     */
    protected function applyTrialTerms(Gym $gym, object $subscription, array &$updates): bool
    {
        if (!PlatformTrialUsage::isTrialPackageId(data_get($subscription, 'metadata.package_id'))) {
            return false;
        }

        // Support can move a trial onto a paid price in the Stripe dashboard,
        // which leaves the metadata on the trial. Stripe bills it as a paid
        // plan from then on, so it is written like one. Taken for a trial,
        // every update about it was thrown away as an old trial event: its
        // package never moved to the paid plan, and a gym Stripe marked
        // unpaid or set to cancel kept its access.
        if (PlatformTrialUsage::isPricedOnPaidPackage($subscription)) {
            return false;
        }

        // A trial whose payment has not gone through (incomplete, past_due,
        // unpaid) keeps the status Stripe gives it; only a paid one runs as
        // a trial. Stripe's own status decides, not "cancelling": a past-due
        // trial is also set to end, and invoice.paid and the repair command
        // leave it past due too.
        $stripeStatus = $this->mapStripeStatus((string) data_get($subscription, 'status', ''));
        if (in_array($stripeStatus, ['active', 'trial'], true)) {
            $updates['subscription_status'] = 'trial';
            // A trial with no end date would never end, so fall back to a month.
            $updates['trial_ends_at'] = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription)
                ?? $gym->trial_ends_at
                ?? now()->addMonthNoOverflow();
            PlatformTrialUsage::markUsed($gym, $updates);
        } elseif (($updates['subscription_status'] ?? null) === 'cancelling' && $stripeStatus !== 'none') {
            // "Cancelling" offers the owner a Resume button, which a trial
            // must not have.
            $updates['subscription_status'] = $stripeStatus;
        }

        return true;
    }

    /**
     * Whether a £0.99 trial has already renewed into a later month and is
     * still set to renew. Only trials set up before the webhook stopped
     * them look like this: their owners have paid month after month.
     */
    protected function isTrialRenewingPastFirstMonth(object $current): bool
    {
        if ((bool) data_get($current, 'cancel_at_period_end', false)) {
            return false;
        }

        $startedAt = data_get($current, 'start_date');
        $periodStart = StripeSubscriptionPeriod::currentPeriodStart($current);
        if (!is_numeric($startedAt) || $periodStart === null) {
            return false;
        }

        // Only a trial bought before this node began ending trials can have
        // renewed with the owner expecting it to. A later one renewed only
        // because its stop was missed (a failed forward, Stripe errors), so
        // it is ended like any other trial instead of renewing at £0.99 for
        // good.
        $stopStartedAt = PlatformTrialUsage::trialStopStartedAt();
        if ($stopStartedAt !== null && (int) $startedAt >= $stopStartedAt->getTimestamp()) {
            return false;
        }

        // The first month starts when the subscription does. A day of slack
        // covers a first period that starts a little after the sign-up.
        return $periodStart > (int) $startedAt + 86400;
    }

    /**
     * Leave a trial that has renewed for months running as it is, and tell
     * support. billing:repair-platform-trials ends it once the owner knows.
     */
    protected function leaveRenewedTrialRunning(Gym $gym, object $current, string $type): void
    {
        Log::warning('A £0.99 trial has renewed past its first month and is still set to renew. It was left running so the gym is not locked out without warning. Tell the owner, then run billing:repair-platform-trials --gym=' . $gym->id . ' to end it.', [
            'gym_id' => $gym->id,
            'gym_name' => (string) $gym->name,
            'subscription_id' => (string) data_get($current, 'id', ''),
            'paid_until' => StripeSubscriptionPeriod::currentPeriodEndsAt($current)?->toDateString(),
            'event_type' => $type,
        ]);
    }

    /**
     * Whether the gym's plan changed here while an event about its trial was
     * being checked with Stripe, for example the owner switching to a paid
     * plan in that moment. Writing the older trial terms then would put a
     * paying gym back on a trial, so the caller asks Stripe to send the
     * event again and it is checked afresh.
     */
    protected function gymPlanChangedSince(Gym $gym): bool
    {
        $now = Gym::query()
            ->whereKey($gym->id)
            ->first(['id', 'gym_package_id', 'stripe_subscription_id', 'subscription_status']);

        if (!$now instanceof Gym) {
            return true;
        }

        return (string) $now->gym_package_id !== (string) $gym->gym_package_id
            || (string) $now->stripe_subscription_id !== (string) $gym->stripe_subscription_id
            || (string) $now->subscription_status !== (string) $gym->subscription_status;
    }

    /**
     * Run straight after stopTrialRenewing(). When the gym's plan changed
     * meanwhile, the owner most likely switched to a paid plan in place,
     * and the switch can reach Stripe just before this request's "end after
     * this month". The paid plan would then end at the period end without
     * the owner knowing, so it is set back to renew. Returns whether the
     * plan changed; the caller then asks Stripe to send the event again.
     */
    protected function planChangedAfterTrialStop(Gym $gym, object $current): bool
    {
        if (!$this->gymPlanChangedSince($gym)) {
            return false;
        }

        $subscriptionId = trim((string) data_get($current, 'id', ''));
        if ($subscriptionId !== '' && $this->trialStopSentFor === $subscriptionId) {
            $this->undoTrialStopOnPaidPlan($gym, $subscriptionId);
        }

        return true;
    }

    /**
     * Set a subscription back to renew when this request set it to end as a
     * trial but Stripe now bills it as a paid plan.
     */
    protected function undoTrialStopOnPaidPlan(Gym $gym, string $subscriptionId): void
    {
        try {
            $now = \Stripe\Subscription::retrieve($subscriptionId);
            $status = strtolower((string) data_get($now, 'status', ''));

            if ($this->isRunningTrial($now)
                || !(bool) data_get($now, 'cancel_at_period_end', false)
                || in_array($status, ['canceled', 'cancelled', 'incomplete_expired'], true)) {
                return;
            }

            \Stripe\Subscription::update($subscriptionId, ['cancel_at_period_end' => false]);
        } catch (\Throwable $e) {
            report($e);
            Log::error('A trial was set to end just as the gym moved to a paid plan, and it could not be set back to renew. Turn renewal back on for this subscription in Stripe.', [
                'gym_id' => $gym->id,
                'gym_name' => (string) $gym->name,
                'subscription_id' => $subscriptionId,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        Log::warning('A trial was set to end just as the gym moved to a paid plan. The paid plan was set back to renew.', [
            'gym_id' => $gym->id,
            'subscription_id' => $subscriptionId,
        ]);
    }

    /**
     * Whether the event is about a subscription the gym has since left. The
     * gym is found by its uuid or id, not the subscription, so a late event
     * about an ended subscription would otherwise change or end the plan the
     * gym is on now.
     */
    protected function isOldSubscriptionOf(Gym $gym, object $subscription): bool
    {
        $currentSubscriptionId = trim((string) $gym->stripe_subscription_id);
        $eventSubscriptionId = trim((string) data_get($subscription, 'id', ''));
        if ($currentSubscriptionId === '' || $currentSubscriptionId === $eventSubscriptionId) {
            return false;
        }

        Log::info('Ignoring an event about a Stripe subscription the gym is no longer on', [
            'gym_id' => $gym->id,
            'subscription_id' => $eventSubscriptionId,
            'current_subscription_id' => $currentSubscriptionId,
        ]);

        return true;
    }

    /**
     * Whether a customer.subscription.created event, for a gym that stores a
     * different subscription, is a late one to ignore: its subscription has
     * ended in Stripe, or the event is older than the gym's last change.
     * Null when Stripe could not be asked, so the caller asks Stripe to
     * send the event again.
     */
    protected function isLateCreatedEvent(object $event, Gym $gym, object $subscription): ?bool
    {
        $subscriptionId = trim((string) data_get($subscription, 'id', ''));
        $current = $this->retrieveCurrentSubscription($gym, $subscriptionId);
        if ($current === null) {
            return null;
        }

        $ended = $this->subscriptionHasEnded($current);
        $olderThanGym = $this->eventIsOlderThanGym($event, $gym);

        if (!$ended && !$olderThanGym) {
            return false;
        }

        Log::info('Ignoring a late subscription created event: the gym is on another subscription', [
            'gym_id' => $gym->id,
            'subscription_id' => $subscriptionId,
            'current_subscription_id' => (string) $gym->stripe_subscription_id,
            'subscription_status' => (string) data_get($current, 'status', ''),
            'older_than_gym' => $olderThanGym,
        ]);

        return true;
    }

    /**
     * Whether a customer.subscription.created event the admin node passed on
     * is a late one to ignore. $current is the subscription as Stripe has it
     * now.
     *
     * A subscription that has ended is never written: after the gym's plan
     * ended it would open the cancelled gym again, with nothing left to
     * close it. A gym that stores a subscription (this one or another) was
     * written after an older event was sent, so that event has nothing new.
     * A gym that stores none is waiting for this one: a new sign-up, or a
     * gym that subscribes again, whose other changes since say nothing
     * about the subscription.
     */
    protected function isLateForwardedCreatedEvent(object $event, Gym $gym, object $current): bool
    {
        $ended = $this->subscriptionHasEnded($current);
        $storedSubscriptionId = trim((string) $gym->stripe_subscription_id);
        $olderThanGym = $storedSubscriptionId !== '' && $this->eventIsOlderThanGym($event, $gym);

        if (!$ended && !$olderThanGym) {
            return false;
        }

        Log::info('Ignoring a late forwarded subscription created event', [
            'gym_id' => $gym->id,
            'subscription_id' => (string) data_get($current, 'id', ''),
            'current_subscription_id' => $storedSubscriptionId,
            'subscription_status' => (string) data_get($current, 'status', ''),
            'older_than_gym' => $olderThanGym,
        ]);

        return true;
    }

    /**
     * Whether Stripe says the subscription has ended for good.
     */
    protected function subscriptionHasEnded(object $subscription): bool
    {
        return in_array(
            strtolower((string) data_get($subscription, 'status', '')),
            ['canceled', 'cancelled', 'incomplete_expired'],
            true
        );
    }

    /**
     * Whether the event was sent before the gym's last change here, with a
     * few seconds' slack for the write the event itself caused.
     */
    protected function eventIsOlderThanGym(object $event, Gym $gym): bool
    {
        if (!isset($event->created) || !is_numeric($event->created) || !$gym->updated_at) {
            return false;
        }

        $eventCreatedAt = Carbon::createFromTimestamp((int) $event->created, date_default_timezone_get());

        return $eventCreatedAt->lt($gym->updated_at->copy()->subSeconds(5));
    }

    /**
     * On an event the admin node passed on, the hosted gym it matched the
     * event to. The admin found its copy of the gym by the event's own gym
     * uuid or by Stripe's subscription id, which is unique. This is only
     * for events that carry no gym uuid of their own (older subscriptions)
     * on a gym whose copy here does not store the subscription id.
     *
     * With $subscriptionId, a gym that stores a different subscription is
     * not returned: the event is about a subscription it has left.
     */
    protected function gymNamedByAdminNode(string $eventGymUuid, ?string $subscriptionId = null): ?Gym
    {
        if (!$this->forwarded || $this->forwardedGymUuid === '') {
            return null;
        }

        $eventGymUuid = trim($eventGymUuid);
        if ($eventGymUuid !== '' && $eventGymUuid !== $this->forwardedGymUuid) {
            return null;
        }

        $gym = PlatformGymLocator::gymPlacedHereByUuid($this->forwardedGymUuid);
        if (!$gym instanceof Gym) {
            return null;
        }

        $storedSubscriptionId = trim((string) $gym->stripe_subscription_id);
        if ($subscriptionId !== null && $storedSubscriptionId !== '' && $storedSubscriptionId !== trim($subscriptionId)) {
            Log::info('Forwarded Stripe event is about a subscription the gym is no longer on', [
                'gym_id' => $gym->id,
                'subscription_id' => $subscriptionId,
                'current_subscription_id' => $storedSubscriptionId,
            ]);

            return null;
        }

        // A gym that stores no subscription can have had its plan end (which
        // clears the id), or can be subscribing again with the new plan's
        // created event still to come. The invoice handlers ask Stripe
        // which, rather than go by the gym's status here.
        return $gym;
    }

    /**
     * For an invoice event the admin node passed on, about a gym that stores
     * no subscription: whether Stripe says the invoice's subscription has
     * ended. The admin retries passing events on for about a week, so an old
     * paid or failed invoice can arrive after the plan ended. It must not
     * open a cancelled gym again, set it past due, or tell its staff about
     * an old failed payment. The first invoice of a new plan still counts.
     *
     * Null when Stripe could not be asked, so the admin node tries again.
     */
    protected function forwardedInvoiceForEndedSubscription(Gym $gym, string $subscriptionId): ?bool
    {
        if (!$this->forwarded || trim((string) $gym->stripe_subscription_id) !== '') {
            return false;
        }

        $current = $this->retrieveCurrentSubscription($gym, $subscriptionId);
        if ($current === null) {
            return null;
        }

        if (!$this->subscriptionHasEnded($current)) {
            return false;
        }

        Log::info('Forwarded Stripe invoice event ignored: its subscription has ended', [
            'gym_id' => $gym->id,
            'subscription_id' => $subscriptionId,
            'subscription_status' => (string) data_get($current, 'status', ''),
        ]);

        return true;
    }

    /**
     * Whether this request is Stripe calling the admin node, which receives
     * every platform webhook, rather than an event passed on to a node.
     */
    protected function isAdminNodeReceivingFromStripe(): bool
    {
        return !$this->forwarded && app(ClusterContext::class)->role() === 'admin';
    }

    /**
     * End the billing skip on the admin node's copy of a gym hosted on
     * another node, once Stripe bills that gym. The hosting node ends its
     * own; without this the admin copy keeps the skip, leaves the gym out
     * of platform revenue once its subscription ends, and sends the skip
     * back to the hosting node on the next save of the gym here.
     */
    protected function endBillingSkipOnAdminCopy(?Gym $copy, string $subscriptionId): void
    {
        if (!$copy instanceof Gym || !$this->isAdminNodeReceivingFromStripe()) {
            return;
        }

        // A copy on another subscription is not billed by this one.
        $storedSubscriptionId = trim((string) $copy->stripe_subscription_id);
        if ($storedSubscriptionId !== '' && $storedSubscriptionId !== trim($subscriptionId)) {
            return;
        }

        $this->endBillingSkip($copy, $subscriptionId);
    }

    /**
     * A platform subscription event for a gym this node does not host. On
     * the admin node, pass it to the node that hosts the gym; otherwise
     * write nothing, since the gym with the same id here can be another gym.
     */
    protected function platformGymNotHostedHere(object $event, object $subscription, string $type): Response
    {
        $subscriptionId = (string) data_get($subscription, 'id', '');
        $elsewhere = PlatformGymLocator::gymHostedElsewhere(
            (string) data_get($subscription, 'metadata.gym_uuid', ''),
            $subscriptionId
        );

        $forwarded = $this->forwardToHostingNode($event, $elsewhere);
        if ($forwarded !== null) {
            if ($type === 'customer.subscription.created' && $forwarded->isSuccessful()) {
                $this->endBillingSkipOnAdminCopy($elsewhere, $subscriptionId);
            }

            return $forwarded;
        }

        Log::warning('Stripe subscription event is not for a gym hosted on this node; nothing written', [
            'event_type' => $type,
            'subscription_id' => $subscriptionId,
            'gym_id' => (string) data_get($subscription, 'metadata.gym_id', ''),
            'gym_uuid' => (string) data_get($subscription, 'metadata.gym_uuid', ''),
        ]);

        return response('Gym not found', 200);
    }

    /**
     * Stripe sends platform webhooks to the admin node only. When the gym is
     * hosted on another node, pass the event id on; that node reads the
     * event back from Stripe itself and writes it to its own gym. Returns
     * null when the event cannot be passed on.
     */
    protected function forwardToHostingNode(object $event, ?Gym $gym): ?Response
    {
        if ($this->forwarded || !$gym instanceof Gym) {
            return null;
        }

        $eventId = trim((string) ($event->id ?? ''));
        if ($eventId === '' || app(ClusterContext::class)->role() !== 'admin') {
            return null;
        }

        $node = PlatformGymLocator::hostingNode($gym);
        if ($node === null) {
            return null;
        }

        try {
            $dispatch = app(ClusterSyncJobService::class)->dispatchToNodeOrQueue(
                node: $node,
                eventType: 'stripe_platform_event',
                endpoint: self::FORWARD_ENDPOINT,
                payload: [
                    'event_id' => $eventId,
                    'gym_uuid' => (string) $gym->uuid,
                ],
                direction: 'admin_to_client',
                // The node's own timeout and retry settings apply to this
                // call. On a failure it waits in the retry queue, which
                // cluster:process-sync-jobs works through every minute.
                // The same key each time Stripe resends this event. The
                // retry queue stores it in a uuid column, so it is uuid shaped.
                idempotencyKey: \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'stripe-event:' . $eventId)->toString(),
                queueOnFailure: true,
                maxAttempts: self::FORWARD_MAX_ATTEMPTS,
            );
        } catch (\Throwable $e) {
            report($e);

            // Stripe resends on an error.
            return response('Could not pass the event to the gym\'s node', 500);
        }

        $delivered = (bool) ($dispatch['success'] ?? false) || (bool) ($dispatch['queued'] ?? false);

        Log::info('Stripe webhook passed to the node that hosts the gym', [
            'event_id' => $eventId,
            'type' => (string) ($event->type ?? ''),
            'gym_uuid' => (string) $gym->uuid,
            'node_id' => $node->id,
            'queued' => (bool) ($dispatch['queued'] ?? false),
            'message' => $dispatch['message'] ?? null,
        ]);

        return $delivered
            ? response('Passed to the gym\'s node', 200)
            : response('Could not pass the event to the gym\'s node', 500);
    }

    /**
     * Read a subscription back from Stripe before acting on an event about
     * it. Returns null when Stripe could not be reached, so the caller can
     * ask Stripe to send the event again.
     */
    protected function retrieveCurrentSubscription(Gym $gym, string $subscriptionId): ?object
    {
        try {
            return \Stripe\Subscription::retrieve($subscriptionId);
        } catch (\Throwable $e) {
            report($e);
            Log::error('Could not read a subscription back from Stripe', [
                'gym_id' => $gym->id,
                'subscription_id' => $subscriptionId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Whether Stripe still has this subscription on the £0.99 trial and it
     * has not ended. A subscription billed at a paid plan's price is not a
     * trial, even if its metadata was never changed.
     */
    protected function isRunningTrial(object $current): bool
    {
        return PlatformTrialUsage::isRunningTrial($current);
    }

    protected function ignoreOutdatedTrialEvent(Gym $gym, object $subscription, string $type): Response
    {
        Log::info('Ignoring an older trial subscription event: Stripe no longer has it on the trial', [
            'gym_id' => $gym->id,
            'subscription_id' => (string) data_get($subscription, 'id', ''),
            'event_type' => $type,
        ]);

        return response('OK', 200);
    }

    /**
     * Make sure a £0.99 trial subscription ends after its month instead of
     * renewing at the trial price.
     *
     * $current must be the subscription as Stripe has it now, not an event
     * payload: events arrive out of order, and one sent before the owner
     * moved to a paid plan must not set the paid plan to end. Returns false
     * when Stripe could not be told, so the caller can ask Stripe to send
     * the event again.
     */
    protected function stopTrialRenewing(Gym $gym, object $current): bool
    {
        $this->trialStopSentFor = null;
        $subscriptionId = trim((string) data_get($current, 'id', ''));
        if ($subscriptionId === ''
            || (bool) data_get($current, 'cancel_at_period_end', false)
            || !$this->isRunningTrial($current)
            // Stripe only lets an incomplete subscription change its payment
            // details. The event sent when the first payment goes through
            // sets it to end.
            || strtolower((string) data_get($current, 'status', '')) === 'incomplete') {
            return true;
        }

        try {
            \Stripe\Subscription::update($subscriptionId, ['cancel_at_period_end' => true]);
        } catch (\Throwable $e) {
            report($e);
            Log::error('Could not set a trial subscription to end after its month', [
                'gym_id' => $gym->id,
                'subscription_id' => $subscriptionId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $this->trialStopSentFor = $subscriptionId;

        Log::info('Trial subscription set to end after its month', [
            'gym_id' => $gym->id,
            'subscription_id' => $subscriptionId,
        ]);

        return true;
    }

    protected function handleInvoicePaid($event, array $connectContext = []): Response
    {
        if ($this->isConnectScopedEvent($connectContext)) {
            return $this->handleConnectMemberInvoice($event, (string) ($event->type ?? 'invoice.paid'), $connectContext);
        }

        $invoice = $event->data->object;
        $subscriptionId = $this->invoiceSubscriptionId($invoice);

        if (!$subscriptionId) {
            return response('Not a subscription invoice', 200);
        }

        $gym = PlatformGymLocator::hostedGymForSubscriptionId($subscriptionId)
            ?? $this->gymNamedByAdminNode($this->invoiceGymUuid($invoice), $subscriptionId);

        if (!$gym) {
            $elsewhere = PlatformGymLocator::gymHostedElsewhere($this->invoiceGymUuid($invoice), $subscriptionId);
            $forwarded = $this->forwardToHostingNode($event, $elsewhere);
            if ($forwarded !== null) {
                if ($forwarded->isSuccessful()) {
                    $this->endBillingSkipOnAdminCopy($elsewhere, $subscriptionId);
                }

                return $forwarded;
            }

            Log::info('Invoice paid but no matching gym subscription', [
                'subscription_id' => $subscriptionId,
            ]);
            return response('No matching gym', 200);
        }

        // Ensure subscription is active after successful payment unless Stripe itself
        // confirms the subscription is still set to cancel at period end.
        $isCancellingAtPeriodEnd = false;
        $subscription = null;
        try {
            $subscription = \Stripe\Subscription::retrieve($subscriptionId);
            $isCancellingAtPeriodEnd = (bool) ($subscription->cancel_at_period_end ?? false);
        } catch (\Throwable $e) {
            Log::warning('Unable to retrieve Stripe subscription during invoice.paid handling', [
                'subscription_id' => $subscriptionId,
                'error' => $e->getMessage(),
            ]);
        }

        if ($this->forwarded) {
            // Passed on by the admin node, possibly days late and after newer
            // events. Only the subscription as Stripe has it now says what
            // the gym owes, so without it nothing is written and the admin
            // node tries again.
            if (!is_object($subscription)) {
                return response('Subscription could not be checked', 500);
            }
            // An invoice paid before the plan ended must not open the
            // cancelled gym again.
            if ($this->subscriptionHasEnded($subscription)) {
                Log::info('Forwarded Stripe invoice.paid ignored: its subscription has ended', [
                    'gym_id' => $gym->id,
                    'subscription_id' => $subscriptionId,
                    'invoice_id' => (string) ($invoice->id ?? ''),
                    'subscription_status' => (string) data_get($subscription, 'status', ''),
                ]);

                return response('OK', 200);
            }
        }

        if (is_object($subscription)) {
            // A paid trial invoice keeps the gym on its trial, which ends with
            // the month. Marking it "active" would keep it open for good, and
            // a trial that renewed (set up before this check) is stopped here.
            // Stripe's own status is the start: a paid invoice on a trial
            // that is still past due or unpaid (an older invoice paid late)
            // must not open the gym as a running trial.
            $trialUpdates = ['subscription_status' => $this->mapStripeStatus((string) ($subscription->status ?? ''))];
            $isRunningTrial = $this->isRunningTrial($subscription);

            if ($isRunningTrial && $this->isTrialRenewingPastFirstMonth($subscription)) {
                // Paid for month after month since before trials were
                // stopped here. Ending it now would lock the gym out with no
                // warning, so it stays on its current terms (below) until
                // support has told the owner. The trial counts as used.
                $this->leaveRenewedTrialRunning($gym, $subscription, 'invoice.paid');
                $usedUpdates = [];
                PlatformTrialUsage::markUsed($gym, $usedUpdates);
                if ($usedUpdates !== []) {
                    $gym->update($usedUpdates);
                }
            } elseif ($isRunningTrial && $this->applyTrialTerms($gym, $subscription, $trialUpdates)) {
                // Set it to end before the local write, so a Stripe error
                // leaves nothing half done and Stripe resends the event.
                if (!$this->stopTrialRenewing($gym, $subscription)) {
                    return response('Trial subscription not set to end', 500);
                }
                if ($this->planChangedAfterTrialStop($gym, $subscription)) {
                    return response('Gym plan changed while the trial was checked', 500);
                }

                if (($trialUpdates['subscription_status'] ?? null) === 'none') {
                    // A Stripe status this code does not know: leave the
                    // gym's status as it is rather than guess.
                    unset($trialUpdates['subscription_status']);
                }
                if ($trialUpdates !== []) {
                    $gym->update($trialUpdates);
                }
                $this->endBillingSkip($gym, (string) $subscriptionId);

                Log::info('Gym invoice paid', [
                    'gym_id' => $gym->id,
                    'invoice_id' => $invoice->id,
                    'amount' => $invoice->amount_paid,
                    'trial' => true,
                ]);

                return response('OK', 200);
            }
        }

        if (!$isCancellingAtPeriodEnd) {
            // On a passed-on event, the status Stripe gives the subscription
            // now: an older invoice paid late leaves a gym whose latest
            // invoice is still unpaid past due.
            $paidStatus = $this->forwarded
                ? $this->mapStripeStatus((string) data_get($subscription, 'status', ''))
                : 'active';

            // 'none' is a Stripe status this code does not know: leave the
            // gym's status as it is rather than guess.
            if ($paidStatus !== 'none' && $gym->subscription_status !== $paidStatus) {
                $gym->update([
                    'subscription_status' => $paidStatus,
                ]);
            }
        }

        $this->endBillingSkip($gym, (string) $subscriptionId);

        Log::info('Gym invoice paid', [
            'gym_id' => $gym->id,
            'invoice_id' => $invoice->id,
            'amount' => $invoice->amount_paid,
        ]);

        return response('OK', 200);
    }

    protected function handleInvoicePaymentFailed($event, array $connectContext = []): Response
    {
        if ($this->isConnectScopedEvent($connectContext)) {
            return $this->handleConnectMemberInvoice($event, 'invoice.payment_failed', $connectContext);
        }

        $invoice = $event->data->object;
        $subscriptionId = $this->invoiceSubscriptionId($invoice);
        $invoiceId = (string) ($invoice->id ?? '');
        $eventId = trim((string) ($event->id ?? ''));
        if ($eventId === '') {
            $eventId = 'stripe_evt_' . md5($invoiceId . '|' . ((string) ($subscriptionId ?? '')) . '|' . ((string) ($event->created ?? time())));
        }

        if (!$subscriptionId) {
            return response('Not a subscription invoice', 200);
        }

        $gym = PlatformGymLocator::hostedGymForSubscriptionId($subscriptionId)
            ?? $this->gymNamedByAdminNode($this->invoiceGymUuid($invoice), $subscriptionId);

        if (!$gym) {
            $elsewhere = PlatformGymLocator::gymHostedElsewhere($this->invoiceGymUuid($invoice), $subscriptionId);

            // The admin node's failure list, its 30-day count and its "retry
            // failed invoices" tool read only the admin's own database, so
            // the admin keeps the record for its copy of the gym. The node
            // that hosts the gym keeps its own record, sets the gym past due
            // and tells its staff. The admin copy's status comes back with
            // that node's next plan sync.
            if ($elsewhere instanceof Gym && $this->isAdminNodeReceivingFromStripe()) {
                $settled = $this->invoiceSettledInStripe($invoiceId);
                $this->recordPlatformPaymentFailure($elsewhere, $event, $invoice, $eventId, $invoiceId, (string) $subscriptionId, $settled);
            }

            $forwarded = $this->forwardToHostingNode($event, $elsewhere);

            return $forwarded ?? response('No matching gym', 200);
        }

        $ended = $this->forwardedInvoiceForEndedSubscription($gym, (string) $subscriptionId);
        if ($ended === null) {
            // The admin node tries again.
            return response('Subscription could not be checked', 500);
        }
        if ($ended) {
            return response('OK', 200);
        }

        // Stripe does not promise the order of events: a failed attempt can
        // arrive after a retry already paid the invoice. A paid or voided
        // invoice is no longer owed, so the gym is not put back to past due
        // and staff are not told about a payment that has gone through.
        $settled = $this->invoiceSettledInStripe($invoiceId);
        if (!$settled) {
            $gym->update([
                'subscription_status' => 'past_due',
            ]);
        }

        $failure = $this->recordPlatformPaymentFailure($gym, $event, $invoice, $eventId, $invoiceId, (string) $subscriptionId, $settled);

        // Only a freshly recorded failure notifies staff; Stripe retries the
        // same event id, and each retry hits this updateOrCreate again.
        if ($failure->wasRecentlyCreated && !$settled) {
            try {
                app(GymStaffNotifier::class)->send($gym, 'platform_billing_failed', new PlatformBillingFailedNotification($failure));
            } catch (\Throwable $e) {
                Log::warning('Platform billing failure notification failed', [
                    'gym_id' => $gym->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response('OK', 200);
    }

    /**
     * Keep a failed platform invoice payment for the platform team. Keyed on
     * the event id, so a resent event updates the same row.
     */
    protected function recordPlatformPaymentFailure(
        Gym $gym,
        object $event,
        object $invoice,
        string $eventId,
        string $invoiceId,
        string $subscriptionId,
        bool $settled,
    ): StripePaymentFailure {
        $rawPaymentMethodReference = trim((string) data_get($invoice, 'default_payment_method.id', data_get($invoice, 'default_payment_method', data_get($invoice, 'payment_settings.default_payment_method', ''))));
        $paymentMethodReference = $rawPaymentMethodReference;

        if ($rawPaymentMethodReference !== '') {
            try {
                $paymentMethod = \Stripe\PaymentMethod::retrieve($rawPaymentMethodReference);
                $paymentMethodReference = $this->formatPaymentMethodReference($paymentMethod, $rawPaymentMethodReference);
            } catch (\Throwable $e) {
                Log::warning('Unable to resolve payment method details for failed Stripe invoice', [
                    'invoice_id' => $invoiceId,
                    'payment_method_id' => $rawPaymentMethodReference,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $eventPayload = json_decode(json_encode($event), true);
        if (!is_array($eventPayload)) {
            $eventPayload = [];
        }

        $failure = StripePaymentFailure::query()->updateOrCreate(
            ['stripe_event_id' => $eventId],
            [
                'gym_id' => $gym->id,
                'stripe_invoice_id' => $invoiceId !== '' ? $invoiceId : null,
                'stripe_subscription_id' => $subscriptionId,
                'stripe_customer_id' => trim((string) ($invoice->customer ?? '')) ?: null,
                'amount_due_minor' => is_numeric($invoice->amount_due ?? null) ? (int) $invoice->amount_due : null,
                'currency' => trim((string) ($invoice->currency ?? '')) ?: null,
                'failure_code' => trim((string) ($invoice->last_finalization_error->code ?? $invoice->last_payment_error->code ?? $invoice->collection_method ?? '')) ?: null,
                'failure_message' => trim((string) ($invoice->last_finalization_error->message ?? $invoice->last_payment_error->message ?? '')) ?: null,
                'payment_method_reference' => $paymentMethodReference !== '' ? $paymentMethodReference : null,
                'occurred_at' => isset($event->created) && is_numeric($event->created)
                    ? \Carbon\Carbon::createFromTimestamp((int) $event->created, date_default_timezone_get())
                    : now(),
                'payload' => $eventPayload,
            ]
        );

        Log::warning('Gym invoice payment failed', [
            'gym_id' => $gym->id,
            'gym_uuid' => (string) $gym->uuid,
            'invoice_id' => $invoiceId,
            'event_id' => $eventId,
            'payment_method_reference' => $paymentMethodReference !== '' ? $paymentMethodReference : 'unavailable',
            'settled_since' => $settled,
        ]);

        return $failure;
    }

    /**
     * The subscription a platform invoice bills. Newer Stripe API versions
     * moved it from invoice.subscription to the invoice's parent.
     */
    protected function invoiceSubscriptionId(object $invoice): ?string
    {
        $subscription = data_get($invoice, 'subscription') ?: data_get($invoice, 'parent.subscription_details.subscription');
        $subscriptionId = trim((string) (is_object($subscription) ? data_get($subscription, 'id', '') : $subscription));

        return $subscriptionId !== '' ? $subscriptionId : null;
    }

    protected function invoiceGymUuid(object $invoice): string
    {
        return trim((string) (data_get($invoice, 'subscription_details.metadata.gym_uuid')
            ?: data_get($invoice, 'parent.subscription_details.metadata.gym_uuid', '')));
    }

    /**
     * Whether Stripe now shows the invoice as paid or voided. Unsure (no
     * Stripe key, or Stripe cannot be reached) counts as not settled, so a
     * real failure is never lost.
     */
    protected function invoiceSettledInStripe(string $invoiceId): bool
    {
        if (trim($invoiceId) === '' || trim((string) config('services.stripe.secret', '')) === '') {
            return false;
        }

        try {
            $current = \Stripe\Invoice::retrieve($invoiceId);
        } catch (\Throwable $e) {
            Log::warning('Could not read a failed platform invoice back from Stripe; treating the failure as current', [
                'invoice_id' => $invoiceId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $settled = in_array(strtolower((string) data_get($current, 'status', '')), ['paid', 'void'], true);
        if ($settled) {
            Log::info('Platform invoice failure arrived after the invoice was settled; gym left as it is', [
                'invoice_id' => $invoiceId,
                'invoice_status' => (string) data_get($current, 'status', ''),
            ]);
        }

        return $settled;
    }

    /**
     * A member's Stripe subscription (set up through the gym's website
     * checkout) has just billed, or failed to. Record it against the member's
     * membership so a failed card stops them at the door and tells the owner,
     * and a paid invoice clears that.
     *
     * @param  array<string, mixed>  $connectContext
     */
    protected function handleConnectMemberInvoice(object $event, string $eventType, array $connectContext): Response
    {
        /** @var Gym|null $gym */
        $gym = $connectContext['connected_gym'] ?? null;
        $invoice = $event->data->object ?? null;
        $subscriptionId = is_object($invoice) ? $this->memberInvoiceSubscriptionId($invoice) : '';
        $invoiceId = trim((string) ($invoice->id ?? ''));

        if (!$gym instanceof Gym || $subscriptionId === '' || $invoiceId === '') {
            return $this->acknowledgeConnectScopedEvent($event, $eventType, $connectContext);
        }

        $membership = $this->resolveMembershipForConnectSubscription($gym, $subscriptionId);
        if (!$membership) {
            return $this->acknowledgeConnectScopedEvent($event, $eventType, $connectContext);
        }

        $membership->loadMissing('membershipPlan');
        // Stripe says paid for a card invoice and payment_succeeded for one
        // settled from a Stripe balance. Both mean the money arrived.
        $paid = in_array($eventType, ['invoice.paid', 'invoice.payment_succeeded'], true);
        $amountMinor = (int) ($paid ? ($invoice->amount_paid ?? $invoice->amount_due ?? 0) : ($invoice->amount_due ?? 0));
        $currency = strtoupper(trim((string) ($invoice->currency ?? $membership->currency ?? 'GBP')));
        [$periodStart, $periodEnd] = $this->invoicePeriod($invoice, is_string($gym->timezone ?? null) ? $gym->timezone : null);
        $failureMessage = trim((string) ($invoice->last_payment_error->message
            ?? $invoice->last_finalization_error->message
            ?? ''));
        if ($failureMessage === '') {
            $failureMessage = 'Card payment failed';
        }

        // One delivery at a time per member. Stripe sends invoice.paid and
        // invoice.payment_succeeded for the same invoice together, and two
        // deliveries that each found no row would record the money twice.
        [$payment, $action] = DB::transaction(function () use (
            $gym,
            $membership,
            $invoice,
            $invoiceId,
            $subscriptionId,
            $paid,
            $amountMinor,
            $currency,
            $periodStart,
            $periodEnd,
            $failureMessage
        ): array {
            Membership::query()->whereKey((int) $membership->id)->lockForUpdate()->first();

            $payment = Payment::query()
                ->where('payment_provider', 'stripe')
                ->where('provider_payment_id', $invoiceId)
                ->first();

            if (!$payment) {
                // The first month of a website signup. The checkout return
                // has already written it down against the checkout session,
                // so this invoice is the same money, not a second payment.
                $checkoutPayment = $this->websiteCheckoutPaymentForFirstInvoice($gym, $invoice, $invoiceId, $subscriptionId);
                if ($checkoutPayment) {
                    return $this->linkFirstInvoiceToCheckoutPayment($checkoutPayment, $invoiceId, $paid, $periodStart, $periodEnd);
                }

                $payment = Payment::query()->create([
                    'gym_id' => (int) $gym->id,
                    'membership_id' => (int) $membership->id,
                    'user_id' => (int) $membership->user_id,
                    'payment_method' => 'card',
                    'payment_provider' => 'stripe',
                    'provider_payment_id' => $invoiceId,
                    'provider_customer_id' => trim((string) ($invoice->customer ?? '')) ?: null,
                    'amount' => StripeMinorUnits::toAmount($amountMinor, $currency),
                    'currency' => $currency,
                    'status' => 'pending',
                    'scheduled_date' => $periodStart?->toDateString() ?? today()->toDateString(),
                    'is_recurring' => true,
                    'billing_period_start' => $periodStart,
                    'billing_period_end' => $periodEnd,
                    'metadata' => [
                        'stripe_subscription_id' => $subscriptionId,
                        'stripe_invoice_id' => $invoiceId,
                        'source' => 'stripe_connect_invoice',
                    ],
                ]);
            }

            if ($paid) {
                if ($payment->status === 'succeeded' || $payment->status === 'refunded') {
                    // A redelivery, or invoice.paid and invoice.payment_succeeded
                    // for the same payment. It was recorded the first time;
                    // recording it again only tells the gym twice.
                    return [$payment, 'none'];
                }

                if ($payment->status === 'cancelled' && data_get($payment->metadata, 'duplicate_of_payment_id') !== null) {
                    // Marked as a second copy of a payment already recorded
                    // (see the doubled website first payment repair). The
                    // money is on the other row, so this is a redelivery.
                    return [$payment, 'none'];
                }

                if ($payment->status === 'cancelled') {
                    // Withdrawn because the period was paid another way, and
                    // Stripe collected the invoice anyway. Recording it would
                    // cancel the member's other open payments. The row keeps
                    // a note for staff to refund one of the two.
                    $metadata = is_array($payment->metadata) ? $payment->metadata : [];
                    $metadata['paid_after_withdrawal'] = [
                        'invoice_id' => $invoiceId,
                        'noted_at' => now()->toIso8601String(),
                    ];
                    $payment->forceFill(['metadata' => $metadata])->saveQuietly();

                    return [$payment, 'paid_after_withdrawal'];
                }

                $payment->forceFill([
                    'status' => 'succeeded',
                    'processed_at' => $payment->processed_at ?? now(),
                    'failure_reason' => null,
                    'failure_code' => null,
                ])->save();

                return [$payment, 'paid'];
            }

            if ($payment->status === 'succeeded' || $payment->status === 'refunded') {
                return [$payment, 'late_failure'];
            }

            if ($payment->status === 'cancelled') {
                // Withdrawn when the period was paid another way. A failure
                // for it must not put the member back to past due.
                return [$payment, 'withdrawn_failure'];
            }

            if ($payment->status !== 'failed') {
                $payment->forceFill([
                    'status' => 'failed',
                    'failure_reason' => Str::limit($failureMessage, 250),
                    'failure_code' => trim((string) ($invoice->last_payment_error->code ?? '')) ?: null,
                ])->save();
            }

            return [$payment, 'failed'];
        });

        $billingState = app(MembershipBillingStateService::class);

        switch ($action) {
            case 'paid':
                $billingState->recordSuccess($membership, $payment);
                // The last period a contract owes: Stripe must not renew it.
                app(MembershipRenewalChargeService::class)->stopCollectingAfterLastContractPayment($membership, 'stripe');
                break;

            case 'linked':
                // Recorded once already, by the checkout return. Only the
                // dates Stripe billed for are brought in line; nobody is told
                // about the payment a second time.
                $payment->loadMissing('membership');
                $paidMembership = $payment->membership instanceof Membership ? $payment->membership : $membership;
                $billingState->recordSuccess($paidMembership, $payment, fireEvent: false);
                app(MembershipRenewalChargeService::class)->stopCollectingAfterLastContractPayment($paidMembership, 'stripe');
                break;

            case 'failed':
                $billingState->recordFailure($payment, $failureMessage);
                break;

            case 'late_failure':
                // Stripe does not promise order. A failed attempt reported
                // after the retry that paid the invoice must not mark a paid
                // member past due.
                Log::info('Ignored a late Stripe invoice failure for an invoice already paid', [
                    'gym_id' => $gym->id,
                    'membership_id' => $membership->id,
                    'invoice_id' => $invoiceId,
                ]);

                return response('OK', 200);

            case 'withdrawn_failure':
                Log::info('Ignored a Stripe invoice failure for a payment that was already withdrawn', [
                    'gym_id' => $gym->id,
                    'membership_id' => $membership->id,
                    'payment_id' => $payment->id,
                    'invoice_id' => $invoiceId,
                ]);

                return response('OK', 200);

            case 'paid_after_withdrawal':
                Log::warning('Stripe collected a member invoice that had already been withdrawn; the member may have paid twice for this period', [
                    'gym_id' => $gym->id,
                    'membership_id' => $membership->id,
                    'payment_id' => $payment->id,
                    'invoice_id' => $invoiceId,
                    'superseded_by_payment_id' => data_get($payment->metadata, 'superseded_by_payment_id'),
                ]);

                return response('OK', 200);

            default:
                return response('OK', 200);
        }

        Log::info('Stripe member invoice recorded from connect webhook', [
            'type' => $eventType,
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'invoice_id' => $invoiceId,
        ]);

        return response('OK', 200);
    }

    /**
     * The subscription a member invoice bills for. From Stripe API version
     * 2025-03-31 the invoice carries it under parent.subscription_details
     * instead of at the top, and an endpoint created on a recent version
     * sends that shape. Reading only the old field acknowledged every such
     * invoice without recording it.
     */
    protected function memberInvoiceSubscriptionId(object $invoice): string
    {
        foreach ([
            $invoice->subscription ?? null,
            data_get($invoice, 'parent.subscription_details.subscription'),
        ] as $candidate) {
            $id = is_object($candidate)
                ? trim((string) data_get($candidate, 'id', ''))
                : (is_scalar($candidate) ? trim((string) $candidate) : '');

            if ($id !== '') {
                return $id;
            }
        }

        return '';
    }

    /**
     * Keep the member's Stripe subscription status current so the nightly job
     * knows whether Stripe is still collecting for them. A deleted or unpaid
     * subscription hands collection back to us (saved card) or, with nothing
     * on file, leaves the member needing a payment method.
     *
     * @param  array<string, mixed>  $connectContext
     */
    protected function syncConnectMemberSubscription(object $event, string $eventType, array $connectContext): Response
    {
        /** @var Gym|null $gym */
        $gym = $connectContext['connected_gym'] ?? null;
        $subscription = $event->data->object ?? null;
        $subscriptionId = trim((string) ($subscription->id ?? ''));

        if (!$gym instanceof Gym || $subscriptionId === '' || !MemberBillingProfile::storageReady()) {
            return $this->acknowledgeConnectScopedEvent($event, $eventType, $connectContext);
        }

        $profile = MemberBillingProfile::query()
            ->where('gym_id', (int) $gym->id)
            ->where('provider', 'stripe')
            ->where('provider_subscription_id', $subscriptionId)
            ->first();

        if (!$profile) {
            return $this->acknowledgeConnectScopedEvent($event, $eventType, $connectContext);
        }

        $status = $eventType === 'customer.subscription.deleted'
            ? 'cancelled'
            : $this->mapStripeStatus((string) ($subscription->status ?? ''));
        // On the gym's calendar, as the membership's own dates are
        // (invoicePeriod): a renewal at 09:00 on 28 Oct in Sydney is still
        // 27 Oct in UTC.
        $periodEnd = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription);
        $gymZone = trim((string) ($gym->timezone ?? ''));
        if ($periodEnd !== null && $gymZone !== '') {
            try {
                $periodEnd = $periodEnd->copy()->setTimezone($gymZone);
            } catch (\Throwable) {
                // An unknown zone name: keep the server's, as before.
            }
        }
        $collectionStopped = in_array($status, ['cancelled', 'expired', 'unpaid'], true);

        // Told to stop at the end of the last period a contract owes
        // (stopCollectingAfterLastContractPayment). Nothing is wrong, and the
        // member is not asked for a card: the contract is over.
        $stoppedAtContractEnd = $collectionStopped
            && (string) data_get($profile->metadata, MembershipRenewalChargeService::PROFILE_STOPS_AT_CONTRACT_END . '.subscription_id') === $subscriptionId;

        $profile->forceFill([
            'subscription_status' => $status,
            'next_billing_date' => $collectionStopped ? null : $periodEnd?->toDateString(),
        ])->save();

        if ($collectionStopped && !$stoppedAtContractEnd) {
            $membership = $this->resolveMembershipForConnectSubscription($gym, $subscriptionId);
            if ($membership && $membership->auto_renew && trim((string) data_get($profile->metadata, 'payment_method_id', '')) === '') {
                app(MembershipBillingStateService::class)->markPaymentMethodRequired($membership);
            }
        }

        return response('OK', 200);
    }

    /**
     * A charge we started ourselves (metadata.payment_uuid) whose answer may
     * never have reached us: settle the Payment row from what Stripe says.
     *
     * @param  array<string, mixed>  $connectContext
     */
    protected function handleConnectPaymentIntent(object $event, array $connectContext): Response
    {
        if (!$this->isConnectScopedEvent($connectContext)) {
            return response('Unhandled event type', 200);
        }

        $intent = $event->data->object ?? null;
        $paymentUuid = trim((string) data_get($intent, 'metadata.payment_uuid', ''));
        if ($paymentUuid === '') {
            return response('OK', 200);
        }

        // Only a payment of the gym whose account sent the event. The owner of
        // a full-dashboard account can put any metadata on a charge there, and
        // without this could mark another gym's member as paid when that gym
        // received nothing.
        /** @var Gym|null $gym */
        $gym = $connectContext['connected_gym'] ?? null;
        if (!$gym instanceof Gym) {
            return response('OK', 200);
        }

        $payment = Payment::query()
            ->where('uuid', $paymentUuid)
            ->where('gym_id', (int) $gym->id)
            ->first();
        if (!$payment || !$payment->membership) {
            if (!$payment && Payment::query()->where('uuid', $paymentUuid)->exists()) {
                Log::warning('Stripe payment_intent names a payment of another gym; nothing recorded', [
                    'gym_id' => $gym->id,
                    'account' => $connectContext['connected_account_id'] ?? null,
                    'payment_intent' => (string) ($intent->id ?? ''),
                    'payment_uuid' => $paymentUuid,
                ]);
            }

            return response('OK', 200);
        }

        $succeeded = (string) $event->type === 'payment_intent.succeeded';
        $intentId = trim((string) ($intent->id ?? ''));
        $message = trim((string) data_get($intent, 'last_payment_error.message', 'Card payment failed'));
        if ($message === '') {
            $message = 'Card payment failed';
        }

        // Only a row that is still open is settled here. Stripe retries a
        // delivery for days, so an event can arrive long after the row was
        // settled some other way: a retry that claimed it, a payment at the
        // desk, a refund. The row is locked so the charge that is waiting on
        // Stripe's answer (StripeMemberBillingService::chargeSavedCard) and
        // this delivery cannot both record the same charge.
        [$payment, $action, $statusBefore] = DB::transaction(function () use ($payment, $succeeded, $intentId, $message, $intent): array {
            /** @var Payment|null $locked */
            $locked = Payment::query()->whereKey((int) $payment->id)->lockForUpdate()->first();
            if (!$locked instanceof Payment) {
                return [$payment, 'ignore', (string) $payment->status];
            }

            $status = (string) $locked->status;

            if ($succeeded) {
                if ($status === 'succeeded') {
                    return [$locked, 'none', $status];
                }

                if ($status === 'cancelled') {
                    // Money arrived for an attempt that had already been
                    // replaced (a retry, or the member paid another way).
                    // Recording it would clear or cancel the member's other
                    // payments. The row keeps a note for staff to refund one.
                    $metadata = is_array($locked->metadata) ? $locked->metadata : [];
                    $metadata['paid_after_withdrawal'] = [
                        'payment_intent_id' => $intentId !== '' ? $intentId : null,
                        'noted_at' => now()->toIso8601String(),
                    ];
                    $locked->forceFill(['metadata' => $metadata])->saveQuietly();

                    return [$locked, 'paid_after_withdrawal', $status];
                }

                if (!in_array($status, ['pending', 'processing', 'failed'], true)) {
                    // Refunded, or anything else no longer open.
                    return [$locked, 'ignore', $status];
                }

                $locked->forceFill([
                    'status' => 'succeeded',
                    'processed_at' => $locked->processed_at ?? now(),
                    'provider_payment_id' => $intentId !== '' ? $intentId : $locked->provider_payment_id,
                    'failure_reason' => null,
                    'failure_code' => null,
                    'next_retry_at' => null,
                ])->save();

                return [$locked, 'paid', $status];
            }

            if (!in_array($status, ['pending', 'processing'], true)) {
                // Already failed (the charge's own answer got here first),
                // paid, refunded, or withdrawn when a retry claimed it or the
                // member paid another way. Failing it again would put a paid
                // member back to past due and queue another charge.
                return [$locked, 'ignore', $status];
            }

            if ($intentId !== '') {
                $locked->forceFill(['provider_payment_id' => $intentId])->save();
            }
            $locked->markAsFailed($message, (string) data_get($intent, 'last_payment_error.code', 'card_declined'));

            return [$locked, 'failed', $status];
        });

        $billingState = app(MembershipBillingStateService::class);

        switch ($action) {
            case 'paid':
                $billingState->recordSuccess($payment->membership, $payment);
                break;

            case 'failed':
                $billingState->recordFailure($payment, $message);
                break;

            case 'paid_after_withdrawal':
                Log::warning('Stripe took a card payment for an attempt that had already been withdrawn; the member may have paid twice for this period', [
                    'gym_id' => $gym->id,
                    'payment_id' => $payment->id,
                    'membership_id' => $payment->membership_id,
                    'payment_intent' => $intentId,
                    'superseded_by_payment_id' => data_get($payment->metadata, 'superseded_by_payment_id'),
                ]);
                break;

            case 'ignore':
                Log::info('Ignored a late Stripe payment_intent event for a payment that is no longer open', [
                    'type' => (string) $event->type,
                    'gym_id' => $gym->id,
                    'payment_id' => $payment->id,
                    'status' => $statusBefore,
                    'payment_intent' => $intentId,
                ]);
                break;
        }

        return response('OK', 200);
    }

    /**
     * A Checkout someone finished paying for.
     *
     * Most of these are also read back when the payer's browser returns to
     * the site. Three are written here as well, because nothing else would
     * record them for a payer who paid and then closed the tab: an owner's
     * SMS top-up (platform account), a member's "Pay now" for a missed
     * payment and a new member's website checkout (both on the gym's
     * connected account). Each is recorded once, whichever of the two
     * arrives first.
     *
     * @param  array<string, mixed>  $connectContext
     */
    protected function handleCheckoutSessionCompleted(object $event, array $connectContext): Response
    {
        $session = $event->data->object ?? null;

        if (!$this->isConnectScopedEvent($connectContext)) {
            if (trim((string) data_get($session, 'metadata.sms_topup_product_id', '')) !== '') {
                return $this->creditSmsTopUp($session, $event);
            }

            if (trim((string) data_get($session, 'metadata.hardware_order_uuid', '')) !== '') {
                return $this->recordHardwareOrderPayment($session);
            }

            // The gym owner's own subscription checkout. SubscriptionController
            // records that when the owner comes back, and doing it twice would
            // race that handler.
            Log::info('Stripe platform checkout completed', [
                'session_id' => (string) data_get($session, 'id', ''),
                'mode' => (string) data_get($session, 'mode', ''),
                'payment_status' => (string) data_get($session, 'payment_status', ''),
            ]);

            return response('OK', 200);
        }

        /** @var Gym|null $gym */
        $gym = $connectContext['connected_gym'] ?? null;

        if ($gym instanceof Gym && (string) data_get($session, 'metadata.source', '') === 'member_portal_pay_now') {
            return $this->recordMemberPayNow($gym, $session);
        }

        if ($gym instanceof Gym && (string) data_get($session, 'metadata.source', '') === 'public_website_checkout') {
            return $this->completeWebsiteCheckout($gym, $session);
        }

        Log::info('Stripe member checkout completed', [
            'gym_id' => $gym?->id,
            'account' => $connectContext['connected_account_id'] ?? null,
            'session_id' => (string) data_get($session, 'id', ''),
            'mode' => (string) data_get($session, 'mode', ''),
            'payment_status' => (string) data_get($session, 'payment_status', ''),
            'amount_total' => data_get($session, 'amount_total'),
            'currency' => (string) data_get($session, 'currency', ''),
            'membership_id' => (string) data_get($session, 'metadata.membership_id', ''),
            'source' => (string) data_get($session, 'metadata.source', ''),
        ]);

        return response('OK', 200);
    }

    /**
     * An owner paid for a hardware order. The return page records it when
     * the owner comes back; this records it when they do not. Orders live on
     * the admin node only, so other nodes have nothing to write.
     */
    protected function recordHardwareOrderPayment(object $session): Response
    {
        $orderUuid = trim((string) data_get($session, 'metadata.hardware_order_uuid', ''));
        $context = [
            'session_id' => (string) data_get($session, 'id', ''),
            'hardware_order_uuid' => $orderUuid,
            'payment_status' => (string) data_get($session, 'payment_status', ''),
        ];

        if ((string) data_get($session, 'payment_status', '') !== 'paid') {
            Log::info('Stripe hardware order checkout completed without payment; order left unpaid', $context);

            return response('OK', 200);
        }

        if (app(ClusterContext::class)->role() !== 'admin') {
            Log::info('Stripe hardware order payment received on a client node; the admin node records it', $context);

            return response('OK', 200);
        }

        $order = ShopOrder::query()->where('uuid', $orderUuid)->first();
        if (!$order instanceof ShopOrder) {
            Log::error('Paid Stripe hardware order checkout has no matching order', $context);

            return response('OK', 200);
        }

        try {
            app(HardwareCheckoutService::class)->markPaid($order, $session);
        } catch (\Throwable $e) {
            report($e);

            // Stripe resends on an error, so a passing database fault still
            // ends with the order marked paid.
            return response('Hardware order payment not recorded', 500);
        }

        Log::info('Stripe hardware order payment recorded from webhook', $context + [
            'order_number' => $order->order_number,
        ]);

        return response('OK', 200);
    }

    /**
     * An owner paid for SMS credit. The success page adds it when the owner
     * comes back; this adds it when they do not.
     */
    protected function creditSmsTopUp(object $session, ?object $event = null): Response
    {
        $sessionId = trim((string) data_get($session, 'id', ''));
        $context = [
            'session_id' => $sessionId,
            'gym_id' => (string) data_get($session, 'metadata.gym_id', ''),
            'sms_topup_product_id' => (string) data_get($session, 'metadata.sms_topup_product_id', ''),
            'payment_status' => (string) data_get($session, 'payment_status', ''),
        ];

        if ($sessionId === '' || (string) data_get($session, 'payment_status', '') !== 'paid') {
            Log::info('Stripe SMS top-up checkout completed without payment; no credit added', $context);

            return response('OK', 200);
        }

        $smsBilling = app(SmsBillingService::class);

        try {
            // On a passed-on event, the gym the admin named for this node.
            $gym = $smsBilling->gymForTopUpWebhook($session, $this->forwarded ? $this->forwardedGymUuid : null);
        } catch (\Throwable $e) {
            report($e);

            return response('SMS top-up not credited', 500);
        }

        if (!$gym instanceof Gym) {
            // The gym is hosted on another node: pass the event there, so
            // the credit is added even if the owner never comes back.
            if ($event !== null) {
                $forwarded = $this->forwardToHostingNode($event, PlatformGymLocator::gymHostedElsewhere(
                    (string) data_get($session, 'metadata.gym_uuid', '')
                ));
                if ($forwarded !== null) {
                    return $forwarded;
                }
            }

            // Crediting a gym that only shares the id would give the credit
            // to the wrong gym. The gym's own node adds it on the owner's return.
            Log::warning('Paid Stripe SMS top-up is not for a gym hosted on this node; no credit added here', $context + [
                'gym_uuid' => (string) data_get($session, 'metadata.gym_uuid', ''),
            ]);

            return response('OK', 200);
        }

        try {
            $addon = $smsBilling->creditPaidTopUpSession($session, $sessionId);
        } catch (ModelNotFoundException $e) {
            // A retry cannot bring back a deleted gym or product, so say so
            // loudly and stop Stripe resending.
            Log::error('Paid Stripe SMS top-up could not be credited: gym or top-up product not found', $context);

            return response('OK', 200);
        } catch (\Throwable $e) {
            report($e);

            // Stripe resends on an error, so a passing database fault still
            // ends with the credit added.
            return response('SMS top-up not credited', 500);
        }

        Log::info('Stripe SMS top-up credited from webhook', $context + [
            'credit_balance_pence' => (int) $addon->credit_balance_pence,
        ]);

        return response('OK', 200);
    }

    /**
     * A member paid a missed membership payment with "Pay now". The billing
     * page records it when the member comes back; this records it when they
     * do not, so the money is not lost and the member stops being chased
     * (and the nightly retry does not charge the same period again).
     */
    protected function recordMemberPayNow(Gym $gym, object $session): Response
    {
        $sessionId = trim((string) data_get($session, 'id', ''));
        $context = [
            'gym_id' => $gym->id,
            'session_id' => $sessionId,
            'membership_id' => (string) data_get($session, 'metadata.membership_id', ''),
            'member_id' => (string) data_get($session, 'metadata.member_id', ''),
            'payment_status' => (string) data_get($session, 'payment_status', ''),
        ];

        if ($sessionId === ''
            || (string) data_get($session, 'mode', '') !== 'payment'
            || (string) data_get($session, 'payment_status', '') !== 'paid') {
            Log::info('Stripe pay-now checkout completed without payment; nothing recorded', $context);

            return response('OK', 200);
        }

        // Only a membership of this gym that belongs to the member the
        // checkout was opened for, the same checks the return page makes.
        $membership = (int) data_get($session, 'metadata.gym_id', 0) === (int) $gym->id
            ? Membership::query()
                ->where('gym_id', (int) $gym->id)
                ->where('user_id', (int) data_get($session, 'metadata.member_id', 0))
                ->where('id', (int) data_get($session, 'metadata.membership_id', 0))
                ->with('membershipPlan')
                ->first()
            : null;

        if (!$membership) {
            Log::warning('Paid Stripe pay-now checkout does not match a membership of this gym; nothing recorded', $context);

            return response('OK', 200);
        }

        $intent = data_get($session, 'payment_intent');
        $customer = data_get($session, 'customer');
        $currency = strtoupper(trim((string) data_get($session, 'currency', '')));

        try {
            $payment = app(MemberPayNowRecorder::class)->record($membership, [
                'session_id' => $sessionId,
                'payment_intent_id' => trim((string) (is_object($intent) ? data_get($intent, 'id', '') : $intent)),
                'customer_id' => trim((string) (is_object($customer) ? data_get($customer, 'id', '') : $customer)),
                'amount' => StripeMinorUnits::toAmount(data_get($session, 'amount_total', 0), $currency !== '' ? $currency : 'GBP'),
                'currency' => $currency !== '' ? $currency : 'GBP',
            ]);
        } catch (\Throwable $e) {
            report($e);

            // Stripe resends on an error, so a passing fault still ends with
            // the payment recorded.
            return response('Pay-now payment not recorded', 500);
        }

        Log::info($payment
            ? 'Stripe pay-now payment recorded from webhook'
            : 'Stripe pay-now payment was already recorded', $context);

        return response('OK', 200);
    }

    /**
     * A new member paid for a membership on the gym's website. The return
     * page records it when their browser comes back; this records it when
     * it does not, through the same code, once. The first invoice of a
     * subscription is then matched to this payment rather than recorded
     * again (websiteCheckoutPaymentForFirstInvoice).
     */
    protected function completeWebsiteCheckout(Gym $gym, object $session): Response
    {
        $sessionId = trim((string) data_get($session, 'id', ''));
        $intentUuid = trim((string) data_get($session, 'metadata.intent_uuid', ''));
        $context = [
            'gym_id' => $gym->id,
            'session_id' => $sessionId,
            'intent_uuid' => $intentUuid,
            'mode' => (string) data_get($session, 'mode', ''),
            'payment_status' => (string) data_get($session, 'payment_status', ''),
        ];

        if ($sessionId === '' || $intentUuid === '' || (string) data_get($session, 'payment_status', '') !== 'paid') {
            Log::info('Stripe website checkout completed without payment; nothing recorded', $context);

            return response('OK', 200);
        }

        try {
            $intent = app(WebsiteMembershipCheckoutController::class)->completeStripeCheckoutFromWebhook(
                $gym,
                $intentUuid,
                $sessionId,
                app(MembershipService::class)
            );
        } catch (\InvalidArgumentException|MembershipException $e) {
            // Stripe's session does not match what the checkout asked for, or
            // the member cannot take this membership. Sending the event again
            // changes neither, so it is logged for staff to sort out by hand.
            Log::error('Paid Stripe website checkout could not be recorded', $context + [
                'error' => $e->getMessage(),
            ]);

            return response('OK', 200);
        } catch (\Throwable $e) {
            report($e);

            // Stripe resends on an error, so a passing fault (Stripe or the
            // database briefly out of reach) still ends with it recorded.
            return response('Website checkout not recorded', 500);
        }

        if (!$intent) {
            Log::warning('Paid Stripe website checkout does not match a checkout of this gym; nothing recorded', $context);

            return response('OK', 200);
        }

        Log::info('Stripe website checkout recorded from webhook', $context + [
            'intent_status' => (string) $intent->status,
            'membership_id' => $intent->membership_id,
        ]);

        return response('OK', 200);
    }

    /**
     * The payment the website checkout return wrote for the first month of a
     * member's Stripe subscription, when this invoice is that first month.
     * Found by the subscription id the return put on it, and only while no
     * invoice has been matched to it yet (or this same one, on a redelivery).
     */
    protected function websiteCheckoutPaymentForFirstInvoice(Gym $gym, object $invoice, string $invoiceId, string $subscriptionId): ?Payment
    {
        if (trim((string) ($invoice->billing_reason ?? '')) !== 'subscription_create') {
            return null;
        }

        $candidates = Payment::query()
            ->where('gym_id', (int) $gym->id)
            ->where('payment_provider', 'stripe')
            ->whereNotNull('membership_id')
            ->where('metadata->stripe_subscription_id', $subscriptionId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $invoiceOf = static fn (Payment $payment): string => trim((string) data_get($payment->metadata, 'stripe_invoice_id', ''));

        $alreadyLinked = $candidates->first(static fn (Payment $payment): bool => $invoiceOf($payment) === $invoiceId);
        if ($alreadyLinked instanceof Payment) {
            return $alreadyLinked;
        }

        return $candidates->first(
            static fn (Payment $payment): bool => $invoiceOf($payment) === ''
                && !str_starts_with(trim((string) $payment->provider_payment_id), 'in_')
        );
    }

    /**
     * Note the first invoice on the checkout's payment instead of recording
     * its money a second time.
     *
     * @return array{0: Payment, 1: string}
     */
    protected function linkFirstInvoiceToCheckoutPayment(Payment $payment, string $invoiceId, bool $paid, ?Carbon $periodStart, ?Carbon $periodEnd): array
    {
        $recorded = $payment->status === 'succeeded' || $payment->status === 'refunded';

        if (!$paid) {
            // The checkout only comes back once this invoice is paid, so a
            // failure for it is an earlier attempt reported late.
            return [$payment, $recorded ? 'late_failure' : 'none'];
        }

        if (trim((string) data_get($payment->metadata, 'stripe_invoice_id', '')) === $invoiceId) {
            // A redelivery, or invoice.paid and invoice.payment_succeeded
            // for the same invoice.
            return [$payment, 'none'];
        }

        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        $metadata['stripe_invoice_id'] = $invoiceId;

        $payment->forceFill([
            'billing_period_start' => $payment->billing_period_start ?? $periodStart,
            'billing_period_end' => $payment->billing_period_end ?? $periodEnd,
            'metadata' => $metadata,
        ])->save();

        Log::info('Stripe first subscription invoice matched to the website checkout payment', [
            'gym_id' => $payment->gym_id,
            'payment_id' => $payment->id,
            'invoice_id' => $invoiceId,
        ]);

        return [$payment, $payment->status === 'succeeded' ? 'linked' : 'none'];
    }

    protected function resolveMembershipForConnectSubscription(Gym $gym, string $subscriptionId): ?Membership
    {
        if (MemberBillingProfile::storageReady()) {
            $profile = MemberBillingProfile::query()
                ->where('gym_id', (int) $gym->id)
                ->where('provider', 'stripe')
                ->where('provider_subscription_id', $subscriptionId)
                ->first();

            if ($profile) {
                $membership = Membership::query()
                    ->where('gym_id', (int) $gym->id)
                    ->where('user_id', (int) $profile->user_id)
                    ->whereIn('status', [Membership::STATUS_ACTIVE, Membership::STATUS_PENDING])
                    ->orderByDesc('start_date')
                    ->orderByDesc('id')
                    ->first();

                if ($membership) {
                    return $membership;
                }
            }
        }

        $payment = Payment::query()
            ->where('gym_id', (int) $gym->id)
            ->where('payment_provider', 'stripe')
            ->whereNotNull('membership_id')
            ->where('metadata->stripe_subscription_id', $subscriptionId)
            ->orderByDesc('id')
            ->first();

        return $payment?->membership;
    }

    /**
     * Stripe's period.end is the instant the next period starts; the Payment
     * row stores an inclusive end, so it comes back as the day before.
     *
     * The dates are the gym's. A webhook runs in UTC, and for a gym east of
     * UTC Stripe's renewal at 09:00 in Sydney on 28 Oct is still 27 Oct in
     * UTC. The member was then due on 27 Oct and turned away at the door
     * every renewal morning until Stripe's payment came through.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    protected function invoicePeriod(object $invoice, ?string $timezone = null): array
    {
        $lines = data_get($invoice, 'lines.data', []);
        $first = is_array($lines) && isset($lines[0]) ? $lines[0] : null;
        $start = data_get($first, 'period.start') ?? data_get($invoice, 'period_start');
        $end = data_get($first, 'period.end') ?? data_get($invoice, 'period_end');

        $zone = date_default_timezone_get();
        $candidate = trim((string) $timezone);
        if ($candidate !== '') {
            try {
                new \DateTimeZone($candidate);
                $zone = $candidate;
            } catch (\Throwable) {
                // An unknown zone name: keep the server's, as before.
            }
        }

        $toDate = static fn (mixed $value): ?Carbon => is_numeric($value)
            ? Carbon::createFromTimestamp((int) $value, $zone)->startOfDay()
            : null;

        $periodStart = $toDate($start);
        $periodEnd = $toDate($end);
        if ($periodEnd && $periodStart && $periodEnd->gt($periodStart)) {
            $periodEnd = $periodEnd->copy()->subDay()->endOfDay();
        }

        return [$periodStart, $periodEnd];
    }

    protected function mapStripeStatus(string $stripeStatus): string
    {
        return match ($stripeStatus) {
            'active' => 'active',
            'trialing' => 'trial',
            'past_due' => 'past_due',
            'canceled', 'cancelled' => 'cancelled',
            'unpaid' => 'unpaid',
            'incomplete' => 'incomplete',
            'incomplete_expired' => 'expired',
            default => 'none',
        };
    }

    protected function formatPaymentMethodReference(object $paymentMethod, string $fallback): string
    {
        if (($paymentMethod->type ?? null) === 'card') {
            $brand = strtoupper((string) data_get($paymentMethod, 'card.brand', 'CARD'));
            $last4 = (string) data_get($paymentMethod, 'card.last4', '');
            if ($last4 !== '') {
                return $brand . ' **** ' . $last4;
            }

            return $brand;
        }

        $id = trim((string) ($paymentMethod->id ?? ''));
        if ($id !== '') {
            return $id;
        }

        return $fallback;
    }

    /**
     * not_held: no gym on this node uses the account (it belongs to a gym on
     * another node), as opposed to a lookup that went wrong.
     *
     * @return array{
     *   connected_account_id: ?string,
     *   connected_gym: ?Gym,
     *   connection?: GymPaymentConnection,
     *   error: ?string,
     *   not_held?: bool
     * }
     */
    protected function resolveConnectGymContext(object $event): array
    {
        $connectedAccountId = trim((string) ($event->account ?? ''));
        if ($connectedAccountId === '') {
            return [
                'connected_account_id' => null,
                'connected_gym' => null,
                'error' => null,
            ];
        }

        if (!GymPaymentConnection::storageReady()) {
            return [
                'connected_account_id' => $connectedAccountId,
                'connected_gym' => null,
                'error' => 'Connected-account webhook handling is unavailable because billing connection storage is not ready on this node.',
            ];
        }

        $matchingConnections = GymPaymentConnection::query()
            ->where('provider', 'stripe')
            ->where('provider_account_id', $connectedAccountId)
            ->get();

        if ($matchingConnections->count() !== 1) {
            return [
                'connected_account_id' => $connectedAccountId,
                'connected_gym' => null,
                'error' => $matchingConnections->isEmpty()
                    ? 'Connected account is not linked to any gym on this node.'
                    : 'Connected account is linked to multiple gyms on this node.',
                'not_held' => $matchingConnections->isEmpty(),
            ];
        }

        $connection = $matchingConnections->first();
        if (!$connection instanceof GymPaymentConnection) {
            return [
                'connected_account_id' => $connectedAccountId,
                'connected_gym' => null,
                'error' => 'Connected account lookup returned an invalid connection record.',
            ];
        }

        $gym = Gym::query()->find((int) $connection->gym_id);
        if (!$gym) {
            return [
                'connected_account_id' => $connectedAccountId,
                'connected_gym' => null,
                'error' => 'Connected account is linked to a missing gym record.',
            ];
        }

        return [
            'connected_account_id' => $connectedAccountId,
            'connected_gym' => $gym,
            'connection' => $connection,
            'error' => null,
        ];
    }

    /**
     * Whether charges on this gym's account are live (true) or test (false),
     * or null when that cannot be told.
     *
     * Every charge on a gym's account is made with the platform key when one
     * is set (StripeMemberBillingService::credentialsForGym), so its mode is
     * the key's. The environment on the row is not used first: for an
     * account the owner connected it is what they picked on the connect
     * form, which starts on sandbox, and says nothing about the key used.
     */
    protected function connectedAccountLivemode(?GymPaymentConnection $connection): ?bool
    {
        $platformSecret = trim((string) config('services.stripe.secret', ''));
        if ($platformSecret !== '') {
            return preg_match('/^(sk|rk)_live_/', $platformSecret) === 1;
        }

        if (!$connection instanceof GymPaymentConnection) {
            return null;
        }

        // Without a platform key the owner's own access token is used, and
        // Stripe said which mode it is in when it was issued.
        $tokenLivemode = data_get($connection->metadata, 'livemode');
        if (is_bool($tokenLivemode)) {
            return $tokenLivemode;
        }

        return strtolower(trim((string) $connection->environment)) === 'live';
    }

    /**
     * @param  array<string, mixed>  $connectContext
     */
    protected function isConnectScopedEvent(array $connectContext): bool
    {
        return trim((string) ($connectContext['connected_account_id'] ?? '')) !== '';
    }

    /**
     * @param  array<string, mixed>  $connectContext
     */
    protected function acknowledgeConnectScopedEvent(object $event, string $eventType, array $connectContext): Response
    {
        /** @var Gym|null $gym */
        $gym = $connectContext['connected_gym'] ?? null;

        Log::info('Stripe connect-scoped webhook event acknowledged without platform subscription mutation', [
            'type' => $eventType,
            'id' => (string) ($event->id ?? ''),
            'account' => $connectContext['connected_account_id'] ?? null,
            'gym_id' => $gym?->id,
        ]);

        return response('OK', 200);
    }
}
