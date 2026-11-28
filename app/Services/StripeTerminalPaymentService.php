<?php

namespace App\Services;

use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\KioskLink;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\StripeTerminalReader;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * Putting an amount on a card reader and finding out how it went.
 *
 * A reader payment is not a request and a reply. We ask Stripe to show an amount
 * on the device, a member taps some seconds later, and the answer comes back by
 * webhook or because the kiosk asked again. The middle of that is a
 * BillingIntent row, which is the only handle either side holds.
 *
 * Three rules come from Stripe's own guidance and are load-bearing here:
 *
 *  - never make a second PaymentIntent for the same sale. A decline is retried
 *    on the same one, because a second one is how a member gets charged twice;
 *  - a timeout is not a failure. The reader may have taken the money and lost
 *    the reply, so a stalled payment is settled by reading the PaymentIntent
 *    rather than by assuming the worst;
 *  - a reader's reported status is not permission to charge. It is shown to the
 *    owner and never gates a payment.
 */
class StripeTerminalPaymentService
{
    public const PROVIDER = 'stripe_terminal';

    public const FLOW_REGISTRATION = 'kiosk_registration';

    public const FLOW_RENEWAL = 'kiosk_renewal';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELED = 'canceled';

    /**
     * How long past its expiry a payment stays open when Stripe refused to
     * cancel it. A refusal usually means a card is being authorised, and the
     * PaymentIntent can still read "waiting for a card" for a few seconds
     * before the result lands. The polls in this window see it succeed.
     */
    public const CANCEL_REFUSED_GRACE_SECONDS = 60;

    /**
     * Currencies Stripe counts in whole units. Charging one of these as if it
     * had pence multiplies the amount by a hundred, so the list is worth
     * carrying even though most gyms will never see it.
     */
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    /**
     * PaymentIntent client secrets created during this request, by intent id.
     *
     * A secret is what lets the Terminal SDK on a till take over a payment the
     * server started. It is never stored: it lives here until the response
     * that hands it to the till has gone out.
     *
     * @var array<int, string>
     */
    private array $clientSecrets = [];

    public function __construct(
        private readonly StripeMemberBillingService $billing,
        private readonly StripeApplicationFeeService $applicationFees,
    ) {}

    /**
     * The secret the Terminal SDK needs to collect a payment we started.
     *
     * Only ever handed to a till that is about to collect on a reader paired
     * with it. Reading the PaymentIntent back is the fallback for a caller on
     * a later request than the one that created it.
     */
    public function clientSecret(BillingIntent $intent): string
    {
        $cached = trim((string) ($this->clientSecrets[(int) $intent->id] ?? ''));
        if ($cached !== '') {
            return $cached;
        }

        $gym = $intent->gym;
        $paymentIntentId = trim((string) $intent->provider_billing_request_id);

        if (! $gym instanceof Gym || $paymentIntentId === '') {
            return '';
        }

        try {
            $credentials = $this->billing->credentialsForGym($gym);
            $client = new StripeClient((string) $credentials['secret']);
            $paymentIntent = $client->paymentIntents->retrieve($paymentIntentId, [], [
                'stripe_account' => (string) $credentials['connected_account_id'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not read back a card reader payment secret.', [
                'billing_intent_id' => (int) $intent->id,
                'error' => $e->getMessage(),
            ]);

            return '';
        }

        return (string) ($paymentIntent->client_secret ?? '');
    }

    /**
     * Whether this payment is being collected by a till's Terminal SDK.
     *
     * Old rows carry no collection_mode. Those are all server-driven, which is
     * the only thing that existed when they were written.
     */
    public function isNativeSdkCollection(BillingIntent $intent): bool
    {
        $metadata = is_array($intent->metadata) ? $intent->metadata : [];

        return (string) ($metadata['collection_mode'] ?? StripeTerminalReader::COLLECTION_MODE_SERVER)
            === StripeTerminalReader::COLLECTION_MODE_NATIVE_SDK;
    }

    /**
     * The reader's Stripe id, for the calls that address the device itself.
     *
     * Empty for a Bluetooth reader Stripe has issued no id for, and every
     * caller treats empty as "there is nothing to ask Stripe about".
     */
    private function stripeReaderIdFor(BillingIntent $intent): string
    {
        $metadata = is_array($intent->metadata) ? $intent->metadata : [];

        if (array_key_exists('stripe_terminal_reader_id', $metadata)) {
            return trim((string) $metadata['stripe_terminal_reader_id']);
        }

        // Written before the two were told apart, when the lock key was always
        // the reader id.
        return trim((string) $intent->provider_flow_id);
    }

    /**
     * Put an amount on a reader and record what we are waiting for.
     *
     * @param  array{
     *     gym: Gym,
     *     reader: StripeTerminalReader,
     *     link?: KioskLink|null,
     *     flow: string,
     *     amount: float,
     *     joining_fee?: float,
     *     currency: string,
     *     plan?: MembershipPlan|null,
     *     membership?: Membership|null,
     *     member?: User|null,
     *     save_card?: bool,
     *     member_chose_auto_renew?: bool,
     *     customer_name?: string,
     *     customer_email?: string,
     *     description?: string,
     * }  $context
     */
    public function startPayment(array $context): BillingIntent
    {
        $gym = $context['gym'];
        $reader = $context['reader'];
        $currency = strtoupper(trim((string) $context['currency'])) ?: 'GBP';
        $amount = round((float) $context['amount'], 2);

        if ($amount <= 0) {
            throw new RuntimeException('There is nothing to charge on the reader.');
        }

        $this->assertReaderIsFree($reader, $context['link'] ?? null);

        $alreadyPaid = $this->paidRenewalNotYetRecorded($context, $amount, $currency);
        if ($alreadyPaid instanceof BillingIntent) {
            return $alreadyPaid;
        }

        $credentials = $this->billing->credentialsForGym($gym);
        $accountId = (string) $credentials['connected_account_id'];

        if (! $reader->belongsToStripeAccount($accountId)) {
            throw new RuntimeException('This reader belongs to a Stripe account this gym no longer uses. Register it again.');
        }

        $client = new StripeClient((string) $credentials['secret']);
        $options = ['stripe_account' => $accountId];

        $saveCard = (bool) ($context['save_card'] ?? false);
        $customerId = $saveCard
            ? $this->resolveCustomerId($client, $options, $gym, $context)
            : '';

        // Without a customer there is nothing for Stripe to attach the reusable
        // card to, so asking to keep it would only fail at charge time.
        if ($customerId === '') {
            $saveCard = false;
        }

        $plan = $context['plan'] ?? null;
        $membership = $context['membership'] ?? null;
        $member = $context['member'] ?? null;
        $link = $context['link'] ?? null;

        $intentPayload = [
            'amount' => $this->minorUnits($amount, $currency),
            'currency' => strtolower($currency),
            'payment_method_types' => ['card_present'],
            'capture_method' => 'automatic',
            'description' => (string) ($context['description'] ?? 'Gym membership'),
            'metadata' => array_filter([
                'gym_id' => (string) $gym->id,
                'source' => (string) $context['flow'],
                // Which device took it, for a gym reading this back in Stripe.
                // A Bluetooth reader may have no id yet, and its serial is
                // what is printed on the back of the thing in their hand.
                'stripe_terminal_reader_id' => $reader->readerKey(),
                'membership_plan_id' => $plan ? (string) $plan->id : null,
                'membership_id' => $membership ? (string) $membership->id : null,
            ], static fn ($value): bool => $value !== null),
        ];

        if ($customerId !== '') {
            $intentPayload['customer'] = $customerId;
        }

        if ($saveCard) {
            $intentPayload['setup_future_usage'] = 'off_session';
        }

        if ($this->applicationFees->appliesToGym($gym)) {
            $feeMinor = $this->applicationFees->feeMinorForAmount($amount, $currency);
            if ($feeMinor !== null) {
                $intentPayload['application_fee_amount'] = $feeMinor;
            }
        }

        $paymentIntent = $client->paymentIntents->create($intentPayload, $options);
        $collectionMode = $reader->collectionMode();

        $intent = BillingIntent::create([
            'gym_id' => (int) $gym->id,
            'user_id' => $member ? (int) $member->id : null,
            'membership_id' => $membership ? (int) $membership->id : null,
            'membership_plan_id' => $plan ? (int) $plan->id : null,
            'provider' => self::PROVIDER,
            'flow_type' => (string) $context['flow'],
            'status' => self::STATUS_PENDING,
            'amount' => $amount,
            'currency' => $currency,
            'provider_billing_request_id' => (string) $paymentIntent->id,
            'provider_flow_id' => $reader->readerKey(),
            'expires_at' => now()->addSeconds($this->timeoutSeconds($collectionMode)),
            'metadata' => array_filter([
                'stripe_account_id' => $accountId,
                'stripe_customer_id' => $customerId !== '' ? $customerId : null,
                'stripe_terminal_reader_row_id' => (int) $reader->id,
                // Who is going to collect the card. Everything downstream that
                // must not call Stripe about a Bluetooth reader — the reader
                // action read, the cancel, the timeout release — turns on this.
                'collection_mode' => $collectionMode,
                // The reader's Stripe id, kept apart from provider_flow_id
                // because that is now a lock key and a Bluetooth reader's lock
                // key is its serial. Written even when blank, so a missing key
                // means an old row and can fall back to the lock key.
                'stripe_terminal_reader_id' => (string) ($reader->stripe_reader_id ?? ''),
                'kiosk_link_id' => $link ? (int) $link->id : null,
                // How much of the amount is a new member's joining fee, so the
                // payment can say so once it is recorded.
                'joining_fee' => (float) ($context['joining_fee'] ?? 0) > 0 ? round((float) $context['joining_fee'], 2) : null,
                'save_card' => $saveCard,
                // "Renew automatically from now on?" answered yes before the
                // tap. Held here so the renewal is switched over by what was
                // agreed when the card was charged, not by the kiosk's say-so.
                'member_chose_auto_renew' => ($context['member_chose_auto_renew'] ?? false) ? true : null,
                // A rehearsal on a test-mode account still writes a real
                // membership and a real ledger row. Stamping the mode is what
                // lets a gym find those afterwards and clear them out.
                'livemode' => (bool) $reader->livemode,
            ], static fn ($value): bool => $value !== null),
        ]);

        // Remember the secret for the caller. A Bluetooth reader's payment is
        // collected by the Terminal SDK on the till, and the secret is how the
        // SDK gets hold of this PaymentIntent. Holding it for the rest of the
        // request saves reading the PaymentIntent straight back, and keeps it
        // out of the database, where a payment secret has no business being.
        $this->clientSecrets[(int) $intent->id] = (string) ($paymentIntent->client_secret ?? '');

        if ($collectionMode === StripeTerminalReader::COLLECTION_MODE_NATIVE_SDK) {
            // Nothing to push. Stripe has no way to put an amount on a reader
            // that reaches it through a tablet — process_payment_intent would
            // be refused — so the till's SDK takes it from here, and the poll
            // finds out how it went from the PaymentIntent exactly as before.
            $intent->forceFill(['status' => self::STATUS_PROCESSING])->save();

            return $intent->refresh();
        }

        try {
            $processConfig = [
                'enable_customer_cancellation' => true,
                // A gym membership is not a tipped purchase, and the prompt
                // would sit between the member and the door.
                'skip_tipping' => true,
            ];

            if ($saveCard) {
                // The member agreed to the renewal terms on the screen before
                // this point; that consent is what this flag records.
                $processConfig['allow_redisplay'] = 'always';
            }

            $client->terminal->readers->processPaymentIntent((string) $reader->stripe_reader_id, [
                'payment_intent' => (string) $paymentIntent->id,
                'process_config' => $processConfig,
            ], $options);
        } catch (ApiErrorException $e) {
            $code = $this->stripeErrorCode($e);

            // Stripe documents a reader timeout as sometimes a false negative:
            // the reader did get the command and the amount is on its screen.
            // Cancelling here would be cancelling a payment a member is about
            // to make, so the payment stays open and the poll settles it from
            // the PaymentIntent, which is the only thing that knows the truth.
            if ($this->isUncertainPushFailure($code)) {
                $intent->forceFill(['status' => self::STATUS_PROCESSING])->save();

                return $intent->refresh();
            }

            // A definite refusal. Nothing is on the reader, so release the
            // amount rather than leaving an uncollectable intent behind.
            $this->failIntent($intent, $code, $e->getMessage());
            $this->cancelPaymentIntentQuietly($client, $options, (string) $paymentIntent->id);

            throw new RuntimeException($this->readablePushFailure($e), previous: $e);
        }

        $intent->forceFill(['status' => self::STATUS_PROCESSING])->save();

        return $intent->refresh();
    }

    /**
     * Ask Stripe where a waiting payment got to, and settle it if it is done.
     *
     * The PaymentIntent is read first because it is the authority on whether
     * money moved — a reader that lost its network mid-authorisation reports a
     * connection error over a payment that actually went through. The reader's
     * own action is only consulted afterwards, for the reason to show a member.
     */
    /**
     * How much of a reader payment Stripe has given back, in minor units,
     * read from Stripe itself. Null when Stripe cannot be asked right now.
     */
    public function amountRefundedMinor(BillingIntent $intent): ?int
    {
        $gym = $intent->gym;
        $paymentIntentId = trim((string) $intent->provider_billing_request_id);
        if (! $gym instanceof Gym || $paymentIntentId === '') {
            return null;
        }

        try {
            $credentials = $this->billing->credentialsForGym($gym);
            $client = new StripeClient((string) $credentials['secret']);
            $paymentIntent = $client->paymentIntents->retrieve($paymentIntentId, [
                'expand' => ['latest_charge'],
            ], ['stripe_account' => (string) $credentials['connected_account_id']]);
        } catch (\Throwable $e) {
            Log::warning('Could not read a card reader payment back to check for refunds.', [
                'billing_intent_id' => (int) $intent->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $charge = $paymentIntent->latest_charge ?? null;

        return is_object($charge) ? (int) ($charge->amount_refunded ?? 0) : 0;
    }

    public function refresh(BillingIntent $intent): BillingIntent
    {
        if ($this->isSettled($intent)) {
            return $intent;
        }

        $gym = $intent->gym;
        if (! $gym instanceof Gym) {
            return $intent;
        }

        $paymentIntentId = trim((string) $intent->provider_billing_request_id);
        if ($paymentIntentId === '') {
            return $this->failIntent($intent, 'missing_payment_intent', 'This payment was never started on Stripe.');
        }

        $credentials = $this->billing->credentialsForGym($gym);
        $client = new StripeClient((string) $credentials['secret']);
        $options = ['stripe_account' => (string) $credentials['connected_account_id']];

        try {
            $paymentIntent = $client->paymentIntents->retrieve($paymentIntentId, [
                'expand' => ['latest_charge'],
            ], $options);
        } catch (ApiErrorException $e) {
            Log::warning('Could not read a card reader PaymentIntent back.', [
                'billing_intent_id' => (int) $intent->id,
                'error' => $e->getMessage(),
            ]);

            return $intent;
        }

        $status = (string) ($paymentIntent->status ?? '');

        if ($status === 'succeeded' || $status === 'requires_capture') {
            return $this->succeedIntent($intent, $paymentIntent);
        }

        if ($status === 'canceled') {
            return $this->markCanceled($intent);
        }

        // Past this point the payment is not finished. Whether it is safe to
        // write it off turns on one thing: has a card been collected? While the
        // PaymentIntent is anywhere past requires_payment_method the money may
        // be moving, and a failure written now is a payment thrown away.
        $collectionStarted = ! in_array($status, ['requires_payment_method', ''], true);

        // A Bluetooth reader has no action to read. Nothing was pushed to it,
        // and Stripe is not part of the conversation between the till and the
        // device — so a decline shows up only as last_payment_error on the
        // PaymentIntent. Without that the till would sit on "waiting for card"
        // until the timeout, long after the card came back declined.
        if ($this->isNativeSdkCollection($intent)) {
            $intent = $this->recordLastPaymentError($intent, $paymentIntent);

            if (! $collectionStarted && $intent->expires_at !== null && $intent->expires_at->isPast()) {
                $cancelAccepted = $this->releaseReader($client, $options, $intent);

                return $this->settleAfterTimeout($client, $options, $intent, $cancelAccepted);
            }

            return $intent;
        }

        // The reader's own action says why it is taking so long, and whether
        // the member already gave up.
        $action = $this->readReaderAction($client, $options, $intent);
        $failureCode = trim((string) ($action['failure_code'] ?? ''));

        if (! $collectionStarted && (string) ($action['status'] ?? '') === 'failed' && $failureCode !== '') {
            return $this->failIntent(
                $intent,
                $failureCode,
                $this->readableActionFailure($failureCode, (string) ($action['failure_message'] ?? ''))
            );
        }

        if (! $collectionStarted && $intent->expires_at !== null && $intent->expires_at->isPast()) {
            // Nothing was collected, so there is nothing to lose by releasing
            // the amount — and leaving it would keep the reader showing a
            // charge the next member could pay by mistake.
            $cancelAccepted = $this->releaseReader($client, $options, $intent);

            return $this->settleAfterTimeout($client, $options, $intent, $cancelAccepted);
        }

        return $intent;
    }

    /**
     * Decide what a timed-out payment really came to, after the release.
     *
     * The "nobody tapped" reading was taken before the release, and a card
     * can arrive in between: the member taps just as the time runs out, the
     * reader is busy authorising, and Stripe refuses to cancel. releaseReader
     * swallows that refusal, so writing the payment off here recorded a
     * failure for a card that was then charged, and the member was never
     * renewed. The PaymentIntent is read again, as cancel() does, and only a
     * payment that is still waiting for a card, or was cancelled, is failed.
     *
     * "Still waiting for a card" is only trusted when Stripe accepted the
     * cancel. If it refused, a card is most likely being confirmed and the
     * re-read came back before the result did. Failing it then made a charged
     * card a permanent failure, so the payment stays open for a short grace
     * period and the next poll sees it succeed. Past that it is failed.
     *
     * @param  array<string, mixed>  $options
     */
    private function settleAfterTimeout(StripeClient $client, array $options, BillingIntent $intent, bool $cancelAccepted = true): BillingIntent
    {
        try {
            $paymentIntent = $client->paymentIntents->retrieve((string) $intent->provider_billing_request_id, [
                'expand' => ['latest_charge'],
            ], $options);
        } catch (ApiErrorException) {
            // Stripe did not answer. Leave the payment open; the next poll
            // asks again rather than guessing that no money moved.
            return $intent->refresh();
        }

        $status = (string) ($paymentIntent->status ?? '');

        if ($status === 'succeeded' || $status === 'requires_capture') {
            return $this->succeedIntent($intent, $paymentIntent);
        }

        if ($status === 'canceled' || $status === '') {
            return $this->failIntent($intent, 'timed_out', 'Nobody tapped a card in time.');
        }

        if ($status === 'requires_payment_method') {
            if ($this->stillInCancelRefusedGrace($intent, $cancelAccepted)) {
                return $intent->refresh();
            }

            return $this->failIntent($intent, 'timed_out', 'Nobody tapped a card in time.');
        }

        // Mid-authorisation. The next poll sees a collection under way and
        // waits for Stripe's answer instead of timing it out.
        return $intent->refresh();
    }

    /**
     * Stripe refused the cancel and the payment is not yet far enough past
     * its expiry to rule out a card that is still being confirmed.
     */
    private function stillInCancelRefusedGrace(BillingIntent $intent, bool $cancelAccepted): bool
    {
        // Every payment is started with an expiry. One without has no window
        // to wait out, and holding it open would hold the reader for good.
        if ($cancelAccepted || $intent->expires_at === null) {
            return false;
        }

        return now()->lt($intent->expires_at->copy()->addSeconds(self::CANCEL_REFUSED_GRACE_SECONDS));
    }

    /**
     * Take a still-uncollected amount back off the reader.
     *
     * Only ever called once the PaymentIntent has been read and shown to be
     * waiting for a card. Both calls are best-effort: the point is to leave the
     * device free, not to prove anything.
     *
     * Returns whether Stripe accepted the PaymentIntent cancel, which is what
     * tells a payment nobody paid from one being confirmed right now.
     *
     * @param  array<string, mixed>  $options
     */
    private function releaseReader(StripeClient $client, array $options, BillingIntent $intent): bool
    {
        // Nothing was pushed to a Bluetooth reader, so there is no action to
        // take off it. Cancelling the PaymentIntent is the whole job, and the
        // till's own SDK stops prompting when the collection is cancelled
        // there. Asking Stripe about a reader it is not talking to would only
        // return an error we would have to ignore.
        $readerId = $this->isNativeSdkCollection($intent) ? '' : $this->stripeReaderIdFor($intent);

        if ($readerId !== '') {
            try {
                $client->terminal->readers->cancelAction($readerId, [], $options);
            } catch (ApiErrorException) {
                // Busy, or already clear. The next payment's own busy check
                // deals with whichever it was.
            }
        }

        return $this->cancelPaymentIntentQuietly($client, $options, (string) $intent->provider_billing_request_id);
    }

    /**
     * Stop a payment that is still waiting for a card.
     *
     * Stripe refuses this once a card has been presented and the authorisation
     * is running, which is correct — the money may already be moving. That
     * refusal leaves the payment open and the caller polls again, rather than
     * being told the cancel failed when the real answer is seconds away.
     */
    public function cancel(BillingIntent $intent): BillingIntent
    {
        if ($this->isSettled($intent)) {
            return $intent;
        }

        $gym = $intent->gym;
        if (! $gym instanceof Gym) {
            return $intent;
        }

        // Somebody may have tapped between the screen drawing a Cancel button
        // and their finger reaching it. Ask Stripe before touching anything.
        $intent = $this->refresh($intent);
        if ($this->isSettled($intent)) {
            return $intent;
        }

        try {
            $credentials = $this->billing->credentialsForGym($gym);
            $client = new StripeClient((string) $credentials['secret']);
            $options = ['stripe_account' => (string) $credentials['connected_account_id']];

            // As in releaseReader: a Bluetooth reader has no Stripe-side action
            // to cancel. The till cancels its own collection; cancelling the
            // PaymentIntent below is what stops the money.
            $readerId = $this->isNativeSdkCollection($intent) ? '' : $this->stripeReaderIdFor($intent);
            if ($readerId !== '') {
                try {
                    $client->terminal->readers->cancelAction($readerId, [], $options);
                } catch (ApiErrorException $e) {
                    if (! $this->isReaderBusy($e)) {
                        throw $e;
                    }

                    // Busy means a card is being authorised right now. There is
                    // nothing to cancel and the money may already be moving.
                }
            }

            $cancelAccepted = $this->cancelPaymentIntentQuietly($client, $options, (string) $intent->provider_billing_request_id);

            // Whatever the two calls above did or did not manage, the
            // PaymentIntent is the only thing that knows whether this member
            // has been charged. Never record a cancellation on faith.
            return $this->settleAfterCancel($client, $options, $intent, $cancelAccepted);
        } catch (\Throwable $e) {
            Log::warning('Could not cancel a card reader payment.', [
                'billing_intent_id' => (int) $intent->id,
                'error' => $e->getMessage(),
            ]);

            // Leave it open rather than guessing. The poll settles it.
            return $intent->refresh();
        }
    }

    /**
     * Decide what a cancel attempt actually achieved, from Stripe's answer.
     *
     * @param  array<string, mixed>  $options
     */
    private function settleAfterCancel(StripeClient $client, array $options, BillingIntent $intent, bool $cancelAccepted = true): BillingIntent
    {
        try {
            $paymentIntent = $client->paymentIntents->retrieve((string) $intent->provider_billing_request_id, [
                'expand' => ['latest_charge'],
            ], $options);
        } catch (ApiErrorException) {
            return $intent->refresh();
        }

        $status = (string) ($paymentIntent->status ?? '');

        // The member got their card in first. Their money moved, so this is a
        // completed payment however hard the screen was trying to cancel it.
        if ($status === 'succeeded' || $status === 'requires_capture') {
            return $this->succeedIntent($intent, $paymentIntent);
        }

        // Stripe refused the cancel but the re-read still says "waiting for a
        // card": the same race as a timeout (see settleAfterTimeout). The
        // payment stays open and the polls settle it once Stripe has an
        // answer, or fail it after the grace period.
        if ($status === 'requires_payment_method' && $this->stillInCancelRefusedGrace($intent, $cancelAccepted)) {
            return $intent->refresh();
        }

        // Cancelled outright, or still sitting there waiting for a card that
        // will now never come. Either way nobody has been charged.
        if ($status === 'canceled' || $status === 'requires_payment_method') {
            return $this->markCanceled($intent);
        }

        // Mid-authorisation. Not ours to call yet.
        return $intent->refresh();
    }

    /**
     * Free a reader an operator says is stuck.
     *
     * A reader that lost its network mid-payment can sit at in_progress forever
     * with no webhook ever arriving, and until somebody clears it the device
     * takes no further payments.
     */
    public function resetReader(StripeTerminalReader $reader): void
    {
        $gym = $reader->gym;
        if (! $gym instanceof Gym) {
            return;
        }

        // A Bluetooth reader cannot be stuck showing an amount Stripe put
        // there, because Stripe never put one there. Clearing the payments
        // holding the reader is all that is left to do, and that is below.
        if (! $reader->isMobile() && trim((string) $reader->stripe_reader_id) !== '') {
            $credentials = $this->billing->credentialsForGym($gym);
            $client = new StripeClient((string) $credentials['secret']);

            try {
                $client->terminal->readers->cancelAction((string) $reader->stripe_reader_id, [], [
                    'stripe_account' => (string) $credentials['connected_account_id'],
                ]);
            } catch (ApiErrorException $e) {
                if (! $this->isReaderBusy($e)) {
                    throw $e;
                }
            }
        }

        foreach ($this->openIntentsForReader($reader) as $intent) {
            $this->cancel($intent);
        }
    }

    public function findByReference(Gym $gym, string $reference): ?BillingIntent
    {
        $uuid = trim($reference);
        if ($uuid === '') {
            return null;
        }

        return BillingIntent::query()
            ->where('gym_id', (int) $gym->id)
            ->where('provider', self::PROVIDER)
            ->where('uuid', $uuid)
            ->first();
    }

    /**
     * Whether Stripe is currently unreachable for this gym.
     *
     * A disconnected or half-configured account makes credentialsForGym throw,
     * and that exception escaping a poll would answer a waiting kiosk with a
     * 500 instead of the payment's last known state.
     */
    public function connectionUnavailableFor(Gym $gym): bool
    {
        try {
            $this->billing->credentialsForGym($gym);

            return false;
        } catch (\Throwable) {
            return true;
        }
    }

    public function isSettled(BillingIntent $intent): bool
    {
        return in_array((string) $intent->status, [
            self::STATUS_SUCCEEDED,
            self::STATUS_FAILED,
            self::STATUS_CANCELED,
        ], true);
    }

    /**
     * What the kiosk needs to know about a payment, and nothing else.
     *
     * @return array<string, mixed>
     */
    public function publicState(BillingIntent $intent): array
    {
        $metadata = is_array($intent->metadata) ? $intent->metadata : [];

        return [
            'reference' => (string) $intent->uuid,
            'status' => (string) $intent->status,
            'settled' => $this->isSettled($intent),
            'succeeded' => (string) $intent->status === self::STATUS_SUCCEEDED,
            'amount' => (float) $intent->amount,
            'currency' => (string) $intent->currency,
            'failure_code' => (string) ($metadata['failure_code'] ?? ''),
            'failure_message' => (string) ($metadata['failure_message'] ?? ''),
            // What the card itself said, when it said anything. On a Bluetooth
            // reader this is the only sign of a decline, because there is no
            // reader action to read one off.
            'last_payment_error_code' => (string) ($metadata['last_payment_error_code'] ?? ''),
            'last_payment_error_message' => (string) ($metadata['last_payment_error_message'] ?? ''),
            'collection_mode' => $this->isNativeSdkCollection($intent)
                ? StripeTerminalReader::COLLECTION_MODE_NATIVE_SDK
                : StripeTerminalReader::COLLECTION_MODE_SERVER,
            'expires_at' => optional($intent->expires_at)->toIso8601String(),
        ];
    }

    /**
     * The provider metadata a completed reader payment hands back.
     *
     * This is deliberately the same shape the hosted-checkout verifier returns,
     * so the registration and renewal paths can keep the card for the next
     * period without knowing which of the two took the money.
     *
     * @return array<string, mixed>
     */
    public function providerMetadata(BillingIntent $intent): array
    {
        $metadata = is_array($intent->metadata) ? $intent->metadata : [];

        return [
            'stripe_payment_intent_id' => (string) $intent->provider_billing_request_id,
            'stripe_connected_account_id' => (string) ($metadata['stripe_account_id'] ?? ''),
            'stripe_terminal_reader_id' => $this->stripeReaderIdFor($intent),
            'stripe_customer_id' => (string) ($metadata['stripe_customer_id'] ?? ''),
            'stripe_payment_method_id' => (string) ($metadata['generated_card_payment_method_id'] ?? ''),
            'stripe_card_brand' => (string) ($metadata['card_brand'] ?? ''),
            'stripe_card_last4' => (string) ($metadata['card_last4'] ?? ''),
            'stripe_livemode' => (bool) ($metadata['livemode'] ?? false),
            'member_chose_auto_renew' => (bool) ($metadata['member_chose_auto_renew'] ?? false),
        ];
    }

    /**
     * Refuse to push a second amount at a device that is already showing one.
     *
     * One exception: a Bluetooth reader's payment that the same tablet is now
     * replacing. After a decline, or a cancel pressed on the reader, the
     * tablet's SDK gives up on the old payment but nothing tells the server,
     * and a decline leaves the PaymentIntent open for another card. The
     * member's "Try again" then came back as "already taking a payment" until
     * the old one timed out, about four minutes later. Only that tablet can
     * collect on its own Bluetooth reader, so a new payment from it means the
     * old one is finished with. It is cancelled the careful way: cancel()
     * asks Stripe first, keeps a payment that went through, and leaves one
     * that is mid-authorisation open, which still blocks the new one.
     */
    private function assertReaderIsFree(StripeTerminalReader $reader, ?KioskLink $link = null): void
    {
        foreach ($this->openIntentsForReader($reader) as $open) {
            $open = $this->refresh($open);
            if ($this->isSettled($open)) {
                continue;
            }

            if ($this->isSameTabletsBluetoothPayment($open, $link) && $this->isSettled($this->cancel($open))) {
                continue;
            }

            throw new RuntimeException('That card reader is already taking a payment. Finish or cancel it first.');
        }
    }

    /**
     * A renewal this member has already paid for on a reader, which nothing
     * has recorded yet.
     *
     * A tablet can lose its network as the card is confirmed. The member is
     * charged, the tablet's SDK reports a failure, and the kiosk asks for the
     * payment again. Starting a second one charged the member twice. The
     * payment already made is handed back instead, and the kiosk records the
     * renewal from it exactly as it would have the first time.
     *
     * Renewals only. A sign-up payment names no member, so there is no
     * telling whose it was.
     *
     * @param  array<string, mixed>  $context
     */
    private function paidRenewalNotYetRecorded(array $context, float $amount, string $currency): ?BillingIntent
    {
        $membership = $context['membership'] ?? null;
        $plan = $context['plan'] ?? null;

        if ((string) $context['flow'] !== self::FLOW_RENEWAL || ! $membership instanceof Membership) {
            return null;
        }

        $paid = BillingIntent::query()
            ->where('gym_id', (int) $context['gym']->id)
            ->where('provider', self::PROVIDER)
            ->where('flow_type', self::FLOW_RENEWAL)
            ->where('membership_id', (int) $membership->id)
            ->where('status', self::STATUS_SUCCEEDED)
            ->where('created_at', '>=', now()->subDay())
            ->latest('id')
            ->get()
            ->first(function (BillingIntent $intent) use ($plan, $amount, $currency): bool {
                $paymentIntentId = trim((string) $intent->provider_billing_request_id);

                return $paymentIntentId !== ''
                    && (int) ($intent->membership_plan_id ?? 0) === (int) ($plan?->id ?? 0)
                    && abs(round((float) $intent->amount, 2) - $amount) < 0.005
                    && strtoupper(trim((string) $intent->currency)) === $currency
                    // Staff have been told to refund this one or record it by
                    // hand (kiosk:record-reader-renewals).
                    && empty(data_get($intent->metadata, 'needs_staff_at'))
                    && ! Payment::query()
                        ->withoutGlobalScopes()
                        ->where('payment_provider', 'stripe')
                        ->where('provider_payment_id', $paymentIntentId)
                        ->exists();
            });

        // Money already given back does not pay for a renewal. Null is Stripe
        // not answering, and then a new payment could not be started either.
        if (! $paid instanceof BillingIntent || $this->amountRefundedMinor($paid) !== 0) {
            return null;
        }

        return $paid;
    }

    private function isSameTabletsBluetoothPayment(BillingIntent $intent, ?KioskLink $link): bool
    {
        if (! $link instanceof KioskLink || ! $this->isNativeSdkCollection($intent)) {
            return false;
        }

        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $startedBy = (int) ($metadata['kiosk_link_id'] ?? 0);

        return $startedBy > 0 && $startedBy === (int) $link->id;
    }

    /**
     * @return Collection<int, BillingIntent>
     */
    private function openIntentsForReader(StripeTerminalReader $reader): Collection
    {
        return BillingIntent::query()
            ->where('provider', self::PROVIDER)
            ->where('provider_flow_id', $reader->readerKey())
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_PROCESSING])
            ->get();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function readReaderAction(StripeClient $client, array $options, BillingIntent $intent): array
    {
        $readerId = $this->stripeReaderIdFor($intent);
        if ($readerId === '') {
            return [];
        }

        try {
            $reader = $client->terminal->readers->retrieve($readerId, [], $options);
        } catch (ApiErrorException) {
            return [];
        }

        $action = $reader->action ?? null;
        if (! is_object($action)) {
            return [];
        }

        // The action on the reader is only the most recent one, which is not
        // necessarily this payment — a later push would have replaced it.
        $actionIntentId = data_get($action, 'process_payment_intent.payment_intent');
        $actionIntentId = is_object($actionIntentId)
            ? (string) ($actionIntentId->id ?? '')
            : (string) ($actionIntentId ?? '');

        if ($actionIntentId !== '' && $actionIntentId !== (string) $intent->provider_billing_request_id) {
            return [];
        }

        return [
            'status' => (string) ($action->status ?? ''),
            'failure_code' => (string) ($action->failure_code ?? ''),
            'failure_message' => (string) ($action->failure_message ?? ''),
        ];
    }

    private function succeedIntent(BillingIntent $intent, object $paymentIntent): BillingIntent
    {
        $card = $this->readGeneratedCard($paymentIntent);

        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $metadata['generated_card_payment_method_id'] = $card['payment_method_id'];
        $metadata['card_brand'] = $card['brand'];
        $metadata['card_last4'] = $card['last4'];

        if (($metadata['save_card'] ?? false) && $card['payment_method_id'] === '') {
            // Digital wallets and some single-brand cards produce no reusable
            // card. The sale still stands; the member has to give a card
            // another way before the next renewal.
            $metadata['card_not_reusable'] = true;
        }

        $customerId = trim((string) ($paymentIntent->customer ?? ''));
        if ($customerId !== '') {
            $metadata['stripe_customer_id'] = $customerId;
        }

        $intent->forceFill([
            'status' => self::STATUS_SUCCEEDED,
            'completed_at' => now(),
            'metadata' => $metadata,
        ])->save();

        return $intent->refresh();
    }

    /**
     * The reusable card Stripe minted from the tap, if it made one.
     *
     * @return array{payment_method_id: string, brand: string, last4: string}
     */
    private function readGeneratedCard(object $paymentIntent): array
    {
        $charge = $paymentIntent->latest_charge ?? null;

        if (! is_object($charge)) {
            return ['payment_method_id' => '', 'brand' => '', 'last4' => ''];
        }

        return [
            'payment_method_id' => (string) data_get($charge, 'payment_method_details.card_present.generated_card', ''),
            'brand' => (string) data_get($charge, 'payment_method_details.card_present.brand', ''),
            'last4' => (string) data_get($charge, 'payment_method_details.card_present.last4', ''),
        ];
    }

    /**
     * Keep the card's own refusal, so the till can say what went wrong.
     *
     * Deliberately does not fail the payment. Stripe's rule is that a declined
     * card is retried on the same PaymentIntent, and the member standing there
     * may well have another card — so the payment stays open and whoever is at
     * the screen decides. Recording the reason is all this does.
     */
    private function recordLastPaymentError(BillingIntent $intent, object $paymentIntent): BillingIntent
    {
        $code = trim((string) data_get($paymentIntent, 'last_payment_error.code', ''));
        $declineCode = trim((string) data_get($paymentIntent, 'last_payment_error.decline_code', ''));
        $message = trim((string) data_get($paymentIntent, 'last_payment_error.message', ''));

        if ($code === '' && $declineCode === '' && $message === '') {
            return $intent;
        }

        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $stored = $code !== '' ? $code : $declineCode;

        if ((string) ($metadata['last_payment_error_code'] ?? '') === $stored
            && (string) ($metadata['last_payment_error_message'] ?? '') === $message) {
            return $intent;
        }

        $metadata['last_payment_error_code'] = $stored;
        $metadata['last_payment_error_message'] = $message !== ''
            ? $message
            : 'The card was declined. Try another card.';

        $intent->forceFill(['metadata' => $metadata])->save();

        return $intent->refresh();
    }

    private function failIntent(BillingIntent $intent, string $code, string $message): BillingIntent
    {
        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $metadata['failure_code'] = $code;
        $metadata['failure_message'] = $message;

        $intent->forceFill([
            'status' => self::STATUS_FAILED,
            'failed_at' => now(),
            'metadata' => $metadata,
        ])->save();

        return $intent->refresh();
    }

    private function markCanceled(BillingIntent $intent): BillingIntent
    {
        $intent->forceFill([
            'status' => self::STATUS_CANCELED,
            'failed_at' => now(),
        ])->save();

        return $intent->refresh();
    }

    /**
     * Returns true only when Stripe accepted the cancel. A refusal is not an
     * error for the caller, but it is not proof that nobody paid either.
     *
     * @param  array<string, mixed>  $options
     */
    private function cancelPaymentIntentQuietly(StripeClient $client, array $options, string $paymentIntentId): bool
    {
        $id = trim($paymentIntentId);
        if ($id === '') {
            return false;
        }

        try {
            $client->paymentIntents->cancel($id, [], $options);

            return true;
        } catch (ApiErrorException $e) {
            // Already captured, already cancelled, or mid-authorisation. None
            // of those are worth failing the caller over.
            Log::debug('Card reader PaymentIntent could not be cancelled.', [
                'payment_intent' => $id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * A Stripe customer to hang the reusable card on.
     *
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $context
     */
    private function resolveCustomerId(StripeClient $client, array $options, Gym $gym, array $context): string
    {
        $member = $context['member'] ?? null;

        if ($member instanceof User && MemberBillingProfile::storageReady()) {
            $profile = MemberBillingProfile::findForGymMember((int) $gym->id, (int) $member->id, 'stripe');
            $existing = trim((string) ($profile?->provider_customer_id ?? ''));
            if ($existing !== '') {
                return $existing;
            }
        }

        // A renewal passes these keys as empty strings, because nothing was
        // typed at the kiosk. The member on file is who the card belongs to.
        $email = trim((string) ($context['customer_email'] ?? ''));
        $name = trim((string) ($context['customer_name'] ?? ''));

        if ($email === '' && $member instanceof User) {
            $email = trim((string) $member->email);
        }

        if ($name === '' && $member instanceof User) {
            $name = trim((string) $member->name);
        }

        if ($email === '' && $name === '') {
            return '';
        }

        try {
            $customer = $client->customers->create(array_filter([
                'email' => $email !== '' ? $email : null,
                'name' => $name !== '' ? $name : null,
                'metadata' => array_filter([
                    'gym_id' => (string) $gym->id,
                    'user_id' => $member instanceof User ? (string) $member->id : null,
                ], static fn ($value): bool => $value !== null),
            ], static fn ($value): bool => $value !== null), $options);

            return (string) $customer->id;
        } catch (ApiErrorException $e) {
            Log::warning('Could not create a Stripe customer for a card reader payment.', [
                'gym_id' => (int) $gym->id,
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }

    private function minorUnits(float $amount, string $currency): int
    {
        if (in_array(strtoupper($currency), self::ZERO_DECIMAL_CURRENCIES, true)) {
            return (int) round($amount);
        }

        return (int) round($amount * 100);
    }

    /**
     * How long a payment is given before nobody tapping counts as a failure.
     *
     * A handheld reader gets longer. Somebody has to pick it up and pass it
     * across a desk, and a WisePad 3 asks for a PIN, which the two minutes a
     * countertop reader gets is not always enough for.
     */
    private function timeoutSeconds(string $collectionMode = StripeTerminalReader::COLLECTION_MODE_SERVER): int
    {
        $configured = $collectionMode === StripeTerminalReader::COLLECTION_MODE_NATIVE_SDK
            ? (int) config('services.stripe_terminal.mobile_payment_timeout_seconds', 240)
            : (int) config('services.stripe_terminal.payment_timeout_seconds', 120);

        return max(30, min(600, $configured));
    }

    private function isReaderBusy(ApiErrorException $e): bool
    {
        return $this->stripeErrorCode($e) === 'terminal_reader_busy';
    }

    /**
     * Push failures that do not prove the reader missed the command.
     *
     * Stripe says a reader timeout is on rare occasions a false negative, and a
     * failure with no error code at all is the network dropping on our side —
     * neither is evidence that the amount is not sitting on the screen in front
     * of a member. Treating them as refusals is how a paid card gets cancelled.
     */
    private function isUncertainPushFailure(string $code): bool
    {
        return $code === 'terminal_reader_timeout' || $code === '';
    }

    private function stripeErrorCode(ApiErrorException $e): string
    {
        return (string) ($e->getError()->code ?? '');
    }

    /**
     * Stripe's reader errors name a device state the person at the kiosk can
     * usually fix, so they are turned into that instruction rather than shown
     * raw or flattened into one generic failure.
     */
    private function readablePushFailure(ApiErrorException $e): string
    {
        return match ($this->stripeErrorCode($e)) {
            'terminal_reader_offline' => 'The card reader is offline. Check its power and network, then try again.',
            'terminal_reader_busy' => 'The card reader is busy with another payment. Finish or cancel it first.',
            'terminal_reader_timeout' => 'The card reader did not answer. Try again in a moment.',
            'intent_invalid_state' => 'This payment has already been taken.',
            default => 'The card reader could not be started. Try again.',
        };
    }

    /**
     * Stripe's own decline text is the useful part for a card problem, but its
     * cancellation and reader-fault messages are generic, so those are replaced.
     */
    private function readableActionFailure(string $code, string $stripeMessage): string
    {
        return match ($code) {
            'customer_canceled' => 'The payment was cancelled on the reader.',
            'connection_error' => 'The card reader lost its connection before the payment finished.',
            default => trim($stripeMessage) !== ''
                ? trim($stripeMessage)
                : 'The card was declined. Try another card.',
        };
    }
}
