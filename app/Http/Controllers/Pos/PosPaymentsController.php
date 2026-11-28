<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesPosContext;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\PosRegister;
use App\Models\StripeTerminalReader;
use App\Models\User;
use App\Services\StripeApplicationFeeService;
use App\Services\StripeMemberBillingService;
use App\Services\StripeTerminalPaymentService;
use App\Services\StripeTerminalService;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * Card payments at the till: the reader on the counter, and the card form in
 * the browser for a till that has no reader.
 *
 * Nothing here is new plumbing. The gym already pushes amounts to its S700
 * readers through App\Services\StripeTerminalPaymentService, records each
 * attempt as a billing_intents row and hands the screen a uuid reference
 * rather than a Stripe id. A shop sale is one more flow through that same
 * path, stamped pos_sale.
 *
 * Nothing here books a sale. A payment that succeeds is recorded by the
 * checkout endpoint, which re-reads it from Stripe before it believes it.
 */
class PosPaymentsController extends Controller
{
    use ResolvesPosContext;

    /**
     * The billing_intents flow a shop sale is stamped with, alongside the
     * service's own kiosk_registration and kiosk_renewal.
     */
    public const FLOW_POS_SALE = 'pos_sale';

    /** Card in the browser, for a till with no reader beside it. */
    private const PROVIDER_WEB_CARD = 'stripe';

    /**
     * Currencies Stripe counts in whole units. Charging one of these as if it
     * had pence multiplies the amount by a hundred.
     */
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    public function __construct(
        private readonly StripeTerminalPaymentService $terminalPayments,
        private readonly StripeMemberBillingService $billing,
        private readonly StripeApplicationFeeService $applicationFees,
        private readonly PaymentMethodAvailabilityService $paymentAvailability,
    ) {}

    /**
     * A card payment taken in the browser, on the gym's own Stripe account.
     *
     * The till confirms this one itself with Stripe Elements, so the answer
     * carries the client secret and the PaymentIntent id. The checkout
     * endpoint re-reads that id from Stripe before it books a card leg.
     */
    public function webIntent(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);
        $staff = $this->staff($request);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'pos_register_id' => ['required', 'integer', 'min:1'],
            'pos_register_session_id' => ['nullable', 'integer', 'min:1'],
            'cart_fingerprint' => ['nullable', 'string', 'max:191'],
            'checkout_attempt_id' => ['nullable', 'string', 'max:64'],
        ], [
            'amount.required' => 'There is nothing to charge.',
            'amount.min' => 'There is nothing to charge.',
        ]);

        $register = $this->tillFor($request, $gym, $staff, (int) $validated['pos_register_id']);
        $amount = round((float) $validated['amount'], 2);
        $currency = $this->currencyFor($gym);

        $reason = $this->paymentAvailability->reasonUnavailable($gym, PaymentSurface::POS, 'card_present');
        if ($reason !== null) {
            return $this->posFail($reason, 422);
        }

        try {
            $credentials = $this->billing->credentialsForGym($gym);
        } catch (\Throwable) {
            return $this->posFail('Stripe is not connected for this gym, so a card cannot be taken here. Take cash, or connect Stripe in Gym Settings > Integrations.', 422);
        }

        $accountId = (string) $credentials['connected_account_id'];
        $client = new StripeClient((string) $credentials['secret']);
        $options = ['stripe_account' => $accountId];

        $payload = [
            'amount' => $this->minorUnits($amount, $currency),
            'currency' => strtolower($currency),
            'payment_method_types' => ['card'],
            'capture_method' => 'automatic',
            'description' => 'Shop sale - '.(string) $register->name,
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'source' => self::FLOW_POS_SALE,
                'pos_register_id' => (string) $register->id,
                'staff_id' => (string) $staff->id,
            ],
        ];

        if ($this->applicationFees->appliesToGym($gym)) {
            $fee = $this->applicationFees->feeMinorForAmount($amount, $currency);
            if ($fee !== null) {
                $payload['application_fee_amount'] = $fee;
            }
        }

        try {
            $paymentIntent = $client->paymentIntents->create($payload, $options);
        } catch (ApiErrorException $e) {
            report($e);

            return $this->posFail('Stripe would not start this card payment. Try again, or take another way of paying.', 422);
        }

        $intent = BillingIntent::create([
            'gym_id' => (int) $gym->id,
            'provider' => self::PROVIDER_WEB_CARD,
            'flow_type' => self::FLOW_POS_SALE,
            'status' => StripeTerminalPaymentService::STATUS_PENDING,
            'amount' => $amount,
            'currency' => $currency,
            'provider_billing_request_id' => (string) $paymentIntent->id,
            'metadata' => array_filter([
                'stripe_account_id' => $accountId,
                'pos_register_id' => (int) $register->id,
                'pos_register_session_id' => $this->nullableInt($validated['pos_register_session_id'] ?? null),
                'staff_id' => (int) $staff->id,
                'cart_fingerprint' => $this->nullableString($validated['cart_fingerprint'] ?? null),
                'checkout_attempt_id' => $this->nullableString($validated['checkout_attempt_id'] ?? null),
                'surface' => 'pos_web_card',
            ], static fn ($value): bool => $value !== null),
        ]);

        return $this->posOk([
            // The browser confirms this one itself, so it gets the real Stripe
            // id: that is what it has to hand the checkout endpoint.
            'payment_intent_id' => (string) $paymentIntent->id,
            'id' => (string) $paymentIntent->id,
            'client_secret' => (string) $paymentIntent->client_secret,
            'connected_account_id' => $accountId,
            'reference' => (string) $intent->uuid,
            'amount' => $payload['amount'],
            'amount_decimal' => $amount,
            'currency' => $currency,
            'status' => (string) ($paymentIntent->status ?? 'requires_payment_method'),
        ]);
    }

    /**
     * A connection token, so the till's Terminal SDK can reach the gym's
     * Stripe account.
     *
     * This is what the till asks for before it discovers or connects a
     * Bluetooth reader. The location goes with it: Stripe does not hold a
     * handheld reader anywhere until the SDK attaches it to one, and the SDK
     * has to be told which. Countertop readers never come down this path —
     * they are driven from the server.
     */
    public function connectionToken(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->staff($request);

        try {
            $credentials = $this->billing->credentialsForGym($gym);
            $client = new StripeClient((string) $credentials['secret']);
            $token = $client->terminal->connectionTokens->create([], [
                'stripe_account' => (string) $credentials['connected_account_id'],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return $this->posFail('Stripe would not give this till a reader token. Check the Stripe connection in Gym Settings > Integrations.', 422);
        }

        // A missing gym address stops a location being made, and the message
        // for that names the page to fix it on. It must not take the token
        // down with it — the SDK can still be started without a location, and
        // only connecting a reader needs one.
        $locationId = '';
        $locationError = '';

        try {
            $locationId = app(StripeTerminalService::class)->locationIdFor($gym);
        } catch (\RuntimeException $e) {
            $locationError = $e->getMessage();
        } catch (\Throwable $e) {
            report($e);
            $locationError = 'Stripe would not give this gym a reader location. Try again in a moment.';
        }

        return $this->posOk([
            'secret' => (string) ($token->secret ?? ''),
            'connected_account_id' => (string) $credentials['connected_account_id'],
            'location_id' => $locationId,
            'location_error' => $locationError,
        ]);
    }

    /**
     * Remember the Bluetooth reader this till has just connected to.
     *
     * A handheld reader has no pairing code to type into a settings page — it
     * is found over Bluetooth on the till itself. So the till tells us after
     * the fact, and from then on the reader is a normal entry in Gym Settings,
     * assignable to a terminal like any other.
     */
    /**
     * What this till's handheld is doing, as the tablet sees it.
     *
     * Stripe reports every Bluetooth reader as offline, so without this the
     * Terminals page can only say whether a reader was ever paired — not that
     * one is pairing right now, and not that it is eleven minutes into the
     * firmware update a first pairing forces. Shown, not trusted: nothing here
     * decides whether money moved.
     */
    public function reportReaderState(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->staff($request);

        $validated = $request->validate([
            'serial_number' => ['required', 'string', 'max:64'],
            'state' => ['nullable', 'string', 'max:16'],
            'update_progress' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        app(StripeTerminalService::class)->recordHandheldState($gym, [
            'serial_number' => (string) $validated['serial_number'],
            'state' => (string) ($validated['state'] ?? ''),
            'update_progress' => $validated['update_progress'] ?? null,
        ]);

        return $this->posOk([]);
    }

    public function registerMobileReader(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);
        $staff = $this->staff($request);

        $validated = $request->validate([
            'serial_number' => ['required', 'string', 'max:64'],
            'device_type' => ['nullable', 'string', 'max:64'],
            'label' => ['nullable', 'string', 'max:80'],
            'stripe_reader_id' => ['nullable', 'string', 'max:64'],
            'stripe_location_id' => ['nullable', 'string', 'max:64'],
            'pos_register_id' => ['nullable', 'integer', 'min:1'],
        ], [
            'serial_number.required' => 'The till did not say which reader it connected to.',
        ]);

        try {
            $reader = app(StripeTerminalService::class)->registerMobileReader($gym, [
                'serial_number' => (string) $validated['serial_number'],
                'device_type' => (string) ($validated['device_type'] ?? ''),
                'label' => (string) ($validated['label'] ?? ''),
                'stripe_reader_id' => (string) ($validated['stripe_reader_id'] ?? ''),
                'stripe_location_id' => (string) ($validated['stripe_location_id'] ?? ''),
                // Same rule as the kiosk: match what the gym entered, never add.
                'allow_create' => false,
            ]);
        } catch (\RuntimeException $e) {
            return $this->posFail($e->getMessage(), 422);
        } catch (\Throwable $e) {
            report($e);

            return $this->posFail('The reader could not be saved. Try connecting it again.', 422);
        }

        // Pair it to the till that found it. Nobody wants to pair a reader on
        // the tablet and then go to a settings page to say which till it is
        // on, and the till that connected it is the only one that can use it.
        $registerId = (int) ($validated['pos_register_id'] ?? 0);
        if ($registerId > 0) {
            $register = $this->tillFor($request, $gym, $staff, $registerId);
            $register->forceFill(['stripe_terminal_reader_id' => (int) $reader->id])->save();
        }

        return $this->posOk([
            'reader' => [
                'id' => (int) $reader->id,
                'label' => $reader->displayName(),
                'serial_number' => (string) ($reader->serial_number ?? ''),
                'device_type' => (string) ($reader->device_type ?? ''),
                'device_name' => $reader->modelName(),
                'is_mobile' => $reader->isMobile(),
            ],
        ]);
    }

    /**
     * Put the sale total on the reader beside this till.
     *
     * The till gets a reference back, not a Stripe id, and polls that until
     * the payment settles — the same two-step the kiosk already uses.
     */
    public function terminalIntent(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);
        $staff = $this->staff($request);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'pos_register_id' => ['required', 'integer', 'min:1'],
            'pos_register_session_id' => ['nullable', 'integer', 'min:1'],
            'stripe_terminal_reader_id' => ['nullable', 'integer', 'min:1'],
            'cart_fingerprint' => ['nullable', 'string', 'max:191'],
            'checkout_attempt_id' => ['nullable', 'string', 'max:64'],
            'supports_native_sdk' => ['nullable', 'boolean'],
        ], [
            'amount.required' => 'There is nothing to charge.',
            'amount.min' => 'There is nothing to charge.',
        ]);

        $register = $this->tillFor($request, $gym, $staff, (int) $validated['pos_register_id']);
        $amount = round((float) $validated['amount'], 2);
        $currency = $this->currencyFor($gym);

        $reason = $this->paymentAvailability->reasonUnavailable($gym, PaymentSurface::POS, 'stripe_reader');
        if ($reason !== null) {
            return $this->posFail($reason, 422);
        }

        $reader = $this->resolveReader($gym, $register, $this->nullableInt($validated['stripe_terminal_reader_id'] ?? null));
        if (! $reader instanceof StripeTerminalReader) {
            return $this->posFail('No card reader is set for this till. Pick one in POS settings, or take the payment another way.', 422);
        }

        // A Bluetooth reader is collected on by the Terminal SDK inside the
        // till app. A browser, or a till on a build without that SDK, has no
        // way to reach the device — so refuse before a PaymentIntent exists
        // rather than creating one nothing can ever collect.
        if ($reader->isMobile() && ! (bool) ($validated['supports_native_sdk'] ?? false)) {
            return $this->posFail(sprintf(
                '%s is a Bluetooth card reader. Take this payment on the till it is paired with, or pick another reader.',
                $reader->displayName()
            ), 422);
        }

        $busy = $this->openIntentOn($gym, $reader);
        if ($busy instanceof BillingIntent) {
            return $this->busyAnswer($gym, $busy);
        }

        try {
            $intent = $this->terminalPayments->startPayment([
                'gym' => $gym,
                'reader' => $reader,
                'link' => $register->kioskLink,
                'flow' => self::FLOW_POS_SALE,
                'amount' => $amount,
                'currency' => $currency,
                // A shop sale keeps nobody's card: there is no membership
                // behind it to charge again next month.
                'save_card' => false,
                'description' => 'Shop sale - '.(string) $register->name,
            ]);
        } catch (\RuntimeException $e) {
            if (Str::contains(Str::lower($e->getMessage()), 'already taking a payment')) {
                $open = $this->openIntentOn($gym, $reader, ignoreExpiry: true);

                return $open instanceof BillingIntent
                    ? $this->busyAnswer($gym, $open)
                    : $this->posFail($e->getMessage(), 409, ['busy' => true, 'busy_by' => 'another till']);
            }

            return $this->posFail($e->getMessage(), 422);
        } catch (\Throwable $e) {
            report($e);

            return $this->posFail('The card reader could not be started. Try again, or take the payment another way.', 422);
        }

        // Which till, which shift and which attempt this belongs to. The
        // service writes the payment's own facts; these are ours.
        $intent->forceFill([
            'metadata' => array_merge(is_array($intent->metadata) ? $intent->metadata : [], array_filter([
                'pos_register_id' => (int) $register->id,
                'pos_register_session_id' => $this->nullableInt($validated['pos_register_session_id'] ?? null),
                'staff_id' => (int) $staff->id,
                'cart_fingerprint' => $this->nullableString($validated['cart_fingerprint'] ?? null),
                'checkout_attempt_id' => $this->nullableString($validated['checkout_attempt_id'] ?? null),
                'surface' => 'pos_reader',
            ], static fn ($value): bool => $value !== null)),
        ])->save();

        return $this->posOk([
            // The reference, not a Stripe id: the status route takes this and
            // so does the checkout endpoint.
            'payment_intent_id' => (string) $intent->uuid,
            'id' => (string) $intent->uuid,
            'reference' => (string) $intent->uuid,
            'stripe_payment_intent_id' => (string) $intent->provider_billing_request_id,
            // A countertop reader is driven from the server and nothing is
            // collected here. A Bluetooth reader is the other way round: the
            // till's own Terminal SDK collects the card, and the secret below
            // is how it picks up this payment.
            'collection_mode' => $reader->collectionMode(),
            'client_secret' => $reader->isMobile() ? $this->terminalPayments->clientSecret($intent) : '',
            'connected_account_id' => $reader->isMobile() ? (string) $reader->stripe_account_id : '',
            'amount' => $this->minorUnits($amount, $currency),
            'amount_decimal' => $amount,
            'currency' => $currency,
            'status' => 'requires_payment_method',
            'reader' => [
                'id' => (int) $reader->id,
                'label' => $reader->displayName(),
                // The till checks this against the reader actually in its hand
                // before it collects, so a payment cannot go to the handheld
                // in the next room.
                'serial_number' => (string) ($reader->serial_number ?? ''),
                'device_type' => (string) ($reader->device_type ?? ''),
                'is_mobile' => $reader->isMobile(),
            ],
        ]);
    }

    /**
     * Where a reader payment has got to.
     *
     * Answers in the words the till's own state machine reads: a Stripe-style
     * status, plus what the reader is doing and why it stopped.
     */
    public function terminalStatus(Request $request, string $reference): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->staff($request);

        $intent = $this->terminalPayments->findByReference($gym, $reference);
        if (! $intent instanceof BillingIntent) {
            return $this->posFail('That card payment was not found.', 404);
        }

        // A gym whose Stripe connection has gone mid-payment still has a
        // customer standing at the reader. Answer with what we last knew
        // rather than throwing a 500 the till cannot read.
        if (! $this->terminalPayments->connectionUnavailableFor($gym)) {
            $intent = $this->terminalPayments->refresh($intent);
        }

        return $this->posOk($this->pollPayload($gym, $intent));
    }

    /**
     * Take the amount back off the reader.
     *
     * Somebody can tap in the same second the cashier presses Cancel. Stripe
     * is the only thing that knows which happened, so the answer says what the
     * payment actually did, and a payment that went through is reported as
     * such rather than as a cancellation.
     */
    public function cancelTerminalAction(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->staff($request);

        $validated = $request->validate([
            'payment_intent_id' => ['required', 'string', 'max:191'],
            'pos_register_id' => ['nullable', 'integer', 'min:1'],
            'stripe_terminal_reader_id' => ['nullable', 'integer', 'min:1'],
            'checkout_attempt_id' => ['nullable', 'string', 'max:64'],
        ], [
            'payment_intent_id.required' => 'There is no reader payment to cancel.',
        ]);

        $intent = $this->terminalPayments->findByReference($gym, (string) $validated['payment_intent_id']);
        if (! $intent instanceof BillingIntent) {
            return $this->posFail('That card payment was not found.', 404);
        }

        if (! $this->terminalPayments->connectionUnavailableFor($gym)) {
            $intent = $this->terminalPayments->cancel($intent);
        }

        $status = (string) $intent->status;
        $succeeded = $status === StripeTerminalPaymentService::STATUS_SUCCEEDED;

        return $this->posOk([
            'intent_status' => $succeeded ? 'succeeded' : ($status === StripeTerminalPaymentService::STATUS_CANCELED ? 'canceled' : $status),
            'message' => $succeeded
                ? 'The card went through before the cancel reached the reader. The customer has paid.'
                : 'Payment cancelled on the reader.',
        ] + $this->pollPayload($gym, $intent));
    }

    /**
     * The reader chip on the till: is there one, and is it reachable.
     *
     * Read from what the last Stripe sync wrote, not by calling Stripe — this
     * is polled by every open till every 45 seconds.
     */
    public function registerTerminalStatus(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);
        $staff = $this->staff($request);

        $registerId = (int) ($request->query('pos_register_id') ?? $request->query('register') ?? 0);
        $register = $registerId > 0 ? $this->tillFor($request, $gym, $staff, $registerId) : null;

        $readerId = (int) ($request->query('stripe_terminal_reader_id') ?? 0);
        $reader = $this->resolveReader($gym, $register, $readerId > 0 ? $readerId : null);

        if (! $reader instanceof StripeTerminalReader) {
            return $this->posOk([
                'terminal' => [
                    'assigned' => false,
                    'status' => 'unassigned',
                    'online' => false,
                    'label' => '',
                    'reader_id' => '',
                    'location_id' => '',
                    'device_type' => '',
                    'is_mobile' => false,
                    'action_type' => null,
                    'action_status' => null,
                    'action_failure_code' => null,
                    'action_failure_message' => null,
                ],
            ]);
        }

        $open = $this->openIntentOn($gym, $reader);

        return $this->posOk([
            'terminal' => [
                'assigned' => true,
                'status' => $this->readerStatusFor($reader, $open),
                'online' => $reader->isOnline(),
                'label' => $reader->displayName(),
                'reader_id' => (string) ($reader->stripe_reader_id ?? ''),
                'location_id' => (string) ($reader->stripe_location_id ?? ''),
                'device_type' => (string) ($reader->device_type ?? ''),
                'device_name' => $reader->modelName(),
                'serial_number' => (string) ($reader->serial_number ?? ''),
                'is_mobile' => $reader->isMobile(),
                'action_type' => $open instanceof BillingIntent ? 'process_payment_intent' : null,
                'action_status' => $open instanceof BillingIntent ? 'in_progress' : null,
                'action_failure_code' => null,
                'action_failure_message' => null,
                'busy_by' => $open instanceof BillingIntent ? $this->whoHasIt($gym, $open) : null,
            ],
        ]);
    }

    /**
     * Every reader this gym could send a sale to, so the cashier can pick one
     * when the till next to them is not the one with the reader on it.
     */
    public function availableTerminals(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);
        $staff = $this->staff($request);

        $registerId = (int) ($request->query('pos_register_id') ?? $request->query('register') ?? 0);
        $register = $registerId > 0 ? $this->tillFor($request, $gym, $staff, $registerId) : null;

        $readers = $this->gymReaders($gym);
        $open = $this->openIntentsFor($gym, $readers->pluck('stripe_reader_id')->all());

        return $this->posOk([
            'terminals' => $readers
                ->map(fn (StripeTerminalReader $reader): array => $this->readerRow(
                    $gym,
                    $reader,
                    $register,
                    $open[(string) $reader->stripe_reader_id] ?? null
                ))
                ->values()
                ->all(),
        ]);
    }

    /**
     * Claim a reader another till is holding.
     *
     * Everything this does is stop the payment that is on the reader now.
     * Stripe is asked first, so a card that was already approved is left
     * alone and reported as paid rather than thrown away.
     */
    public function takeOverTerminal(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);
        $staff = $this->staff($request);

        $validated = $request->validate([
            'pos_register_id' => ['required', 'integer', 'min:1'],
            'stripe_terminal_reader_id' => ['required', 'integer', 'min:1'],
        ]);

        $register = $this->tillFor($request, $gym, $staff, (int) $validated['pos_register_id']);
        $reader = $this->findReader($gym, (int) $validated['stripe_terminal_reader_id']);

        if (! $reader instanceof StripeTerminalReader) {
            return $this->posFail('That card reader is not one of this gym\'s.', 404);
        }

        $open = $this->openIntentOn($gym, $reader, ignoreExpiry: true);

        try {
            $this->terminalPayments->resetReader($reader);
        } catch (\Throwable $e) {
            report($e);

            return $this->posFail('The reader would not let go of the payment it is showing. Cancel it on the reader itself, then try again.', 422);
        }

        if ($open instanceof BillingIntent) {
            // resetReader already asked Stripe and wrote the outcome; this is
            // re-reading the row, not asking again.
            $settled = $open->refresh();
            if ((string) $settled->status === StripeTerminalPaymentService::STATUS_SUCCEEDED) {
                return $this->posFail(
                    'That payment went through on the other till before this one could take the reader. Do not charge the customer again.',
                    409,
                    ['intent_status' => 'succeeded', 'reference' => (string) $settled->uuid]
                );
            }
        }

        Log::info('A till took over a card reader.', [
            'gym_id' => (int) $gym->id,
            'pos_register_id' => (int) $register->id,
            'stripe_terminal_reader_id' => (int) $reader->id,
            'staff_id' => (int) $staff->id,
        ]);

        return $this->posOk([
            'terminal' => $this->readerRow($gym, $reader->refresh(), $register, null),
            'message' => 'The reader is free. Send the payment again.',
        ]);
    }

    /**
     * The person working the till.
     */
    private function staff(Request $request): User
    {
        $staff = $request->user();

        if (! $staff instanceof User) {
            abort($this->posFail('Sign in again to take a payment.', 403));
        }

        return $staff;
    }

    /**
     * The till a payment belongs to, checked against the gym and the person.
     */
    private function tillFor(Request $request, Gym $gym, User $staff, int $registerId): PosRegister
    {
        $register = $this->posRegister($request, $registerId, $gym);

        if (! $this->canUseRegister($staff, $register)) {
            abort($this->posFail('You have not been added to this till. Ask a manager to add you.', 403));
        }

        return $register;
    }

    /**
     * Which reader this payment goes to: the one the cashier picked, else the
     * one set on the till.
     */
    private function resolveReader(Gym $gym, ?PosRegister $register, ?int $readerId): ?StripeTerminalReader
    {
        if ($readerId !== null && $readerId > 0) {
            $picked = $this->findReader($gym, $readerId);
            if ($picked instanceof StripeTerminalReader) {
                return $picked;
            }
        }

        $ownId = (int) ($register?->stripe_terminal_reader_id ?? 0);

        return $ownId > 0 ? $this->findReader($gym, $ownId) : null;
    }

    private function findReader(Gym $gym, int $readerId): ?StripeTerminalReader
    {
        if ($readerId <= 0 || ! Schema::hasTable('stripe_terminal_readers')) {
            return null;
        }

        return StripeTerminalReader::query()
            ->withoutGlobalScope('gym')
            ->where('id', $readerId)
            ->where('gym_id', (int) $gym->id)
            ->whereNull('archived_at')
            ->first();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, StripeTerminalReader>
     */
    private function gymReaders(Gym $gym): \Illuminate\Database\Eloquent\Collection
    {
        // Nodes that have not run the reader migration have no table to read.
        if (! Schema::hasTable('stripe_terminal_readers')) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        $readers = StripeTerminalReader::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->whereNull('archived_at')
            ->orderBy('label')
            ->orderBy('id')
            ->get();

        // A reader registered against a Stripe account the gym has since
        // swapped resolves to nothing, so it is not worth offering.
        try {
            $accountId = (string) $this->billing->credentialsForGym($gym)['connected_account_id'];
        } catch (\Throwable) {
            return $readers;
        }

        return $readers->filter(
            static fn (StripeTerminalReader $reader): bool => $reader->belongsToStripeAccount($accountId)
        )->values();
    }

    /**
     * One reader in the shape the picker reads.
     *
     * @return array<string, mixed>
     */
    private function readerRow(Gym $gym, StripeTerminalReader $reader, ?PosRegister $register, ?BillingIntent $open): array
    {
        return [
            'id' => (int) $reader->id,
            'label' => $reader->displayName(),
            'status' => $this->readerStatusFor($reader, $open),
            'online' => $reader->isOnline(),
            'device_type' => (string) ($reader->device_type ?? ''),
            'device_name' => $reader->modelName(),
            'serial_number' => (string) ($reader->serial_number ?? ''),
            'location_id' => (string) ($reader->stripe_location_id ?? ''),
            'reader_id' => (string) ($reader->stripe_reader_id ?? ''),
            'is_home' => $register !== null && (int) $register->stripe_terminal_reader_id === (int) $reader->id,
            'is_shared' => $register === null || (int) $register->stripe_terminal_reader_id !== (int) $reader->id,
            // A handheld reader only works on the till it is paired with, so
            // the picker has to say which chips are that kind.
            'is_mobile' => $reader->isMobile(),
            'is_simulated' => $reader->isSimulated(),
            'busy' => $open instanceof BillingIntent,
            'busy_by' => $open instanceof BillingIntent ? $this->whoHasIt($gym, $open) : null,
        ];
    }

    /**
     * The word the till puts next to a reader's name.
     *
     * "offline" is the wrong word for a handheld. Stripe reports every
     * Bluetooth reader as offline, because it has no connection of its own to
     * be online on — saying so on the till would send a cashier looking for a
     * network fault on a reader that is working. Whether it is in range is
     * something only the till it is paired with knows, and it says so itself.
     */
    private function readerStatusFor(StripeTerminalReader $reader, ?BillingIntent $open): string
    {
        if ($open instanceof BillingIntent) {
            return 'busy';
        }

        if ($reader->isMobile()) {
            return 'paired';
        }

        return $reader->isOnline() ? 'online' : 'offline';
    }

    /**
     * The payment a reader is showing right now, if it is showing one.
     */
    private function openIntentOn(Gym $gym, StripeTerminalReader $reader, bool $ignoreExpiry = false): ?BillingIntent
    {
        $open = BillingIntent::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('provider', StripeTerminalPaymentService::PROVIDER)
            ->where('provider_flow_id', $reader->readerKey())
            ->whereIn('status', [
                StripeTerminalPaymentService::STATUS_PENDING,
                StripeTerminalPaymentService::STATUS_PROCESSING,
            ])
            ->orderByDesc('id')
            ->first();

        if (! $open instanceof BillingIntent) {
            return null;
        }

        // A payment nobody ever finished leaves a row behind. Past its own
        // expiry it is not what the reader is showing, so it must not lock
        // the device out of the next sale.
        if (! $ignoreExpiry && $open->expires_at !== null && $open->expires_at->isPast()) {
            return null;
        }

        return $open;
    }

    /**
     * The payment each of these readers is showing, in one query, so the
     * picker does not go back to the database once per reader every poll.
     *
     * @param  array<int, mixed>  $stripeReaderIds
     * @return array<string, BillingIntent>
     */
    private function openIntentsFor(Gym $gym, array $stripeReaderIds): array
    {
        $ids = array_values(array_filter(array_map(
            static fn ($id): string => trim((string) $id),
            $stripeReaderIds
        )));

        if ($ids === []) {
            return [];
        }

        return BillingIntent::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('provider', StripeTerminalPaymentService::PROVIDER)
            ->whereIn('provider_flow_id', $ids)
            ->whereIn('status', [
                StripeTerminalPaymentService::STATUS_PENDING,
                StripeTerminalPaymentService::STATUS_PROCESSING,
            ])
            ->where(function ($query): void {
                // A payment nobody finished leaves a row behind; past its own
                // expiry it is not what the reader is showing.
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderBy('id')
            ->get()
            ->keyBy(static fn (BillingIntent $intent): string => (string) $intent->provider_flow_id)
            ->all();
    }

    /**
     * Who is holding a reader, in words a cashier can act on.
     */
    private function whoHasIt(Gym $gym, BillingIntent $intent): string
    {
        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $registerId = (int) ($metadata['pos_register_id'] ?? 0);

        if ($registerId > 0) {
            $register = PosRegister::query()
                ->withoutGlobalScopes()
                ->where('id', $registerId)
                ->where('gym_id', (int) $gym->id)
                ->first();

            if ($register instanceof PosRegister) {
                return (string) $register->name;
            }
        }

        if ((int) ($metadata['kiosk_link_id'] ?? 0) > 0) {
            return 'a kiosk';
        }

        return 'another till';
    }

    /**
     * The 409 the till turns into a "Take over reader" button.
     */
    private function busyAnswer(Gym $gym, BillingIntent $open): JsonResponse
    {
        $who = $this->whoHasIt($gym, $open);

        return $this->posFail(
            sprintf('That card reader is already taking a payment on %s. Finish it there, or take the reader over.', $who),
            409,
            ['busy' => true, 'busy_by' => $who, 'reference' => (string) $open->uuid]
        );
    }

    /**
     * A reader payment in the words the till's own state machine reads.
     *
     * @return array<string, mixed>
     */
    private function pollPayload(Gym $gym, BillingIntent $intent): array
    {
        $state = $this->terminalPayments->publicState($intent);
        $reader = $this->readerLabelFor($gym, $intent);
        $currency = strtoupper((string) $intent->currency);

        $payload = [
            'reference' => (string) $intent->uuid,
            'settled' => (bool) $state['settled'],
            'succeeded' => (bool) $state['succeeded'],
            'amount_decimal' => (float) $intent->amount,
            'currency' => $currency,
            'expires_at' => $state['expires_at'],
            'reader' => ['label' => $reader],
            'reader_label' => $reader,
        ];

        // A Bluetooth reader has no Stripe-side action, so claiming one would
        // be inventing state. The till is written for that: with no
        // reader_action_* it reads the card's own refusal off
        // last_payment_error instead, which is the only place a decline
        // appears when the SDK did the collecting.
        $native = $this->terminalPayments->isNativeSdkCollection($intent);
        $payload['collection_mode'] = (string) $state['collection_mode'];

        $action = static fn (array $fields): array => $native ? [] : $fields;

        // Only while the payment is still open. Once it has settled, the
        // reason it settled is the one the till should show, and array + keeps
        // whichever side is on the left — so these must not sit in $payload.
        $declined = $native ? [
            'last_payment_error_code' => (string) $state['last_payment_error_code'],
            'last_payment_error_message' => (string) $state['last_payment_error_message'],
        ] : [];

        return match ((string) $intent->status) {
            StripeTerminalPaymentService::STATUS_SUCCEEDED => $payload + [
                'status' => 'succeeded',
                'amount_received' => $this->minorUnits((float) $intent->amount, $currency),
            ] + $action([
                'reader_action_type' => 'process_payment_intent',
                'reader_action_status' => 'succeeded',
            ]),
            StripeTerminalPaymentService::STATUS_CANCELED => $payload + [
                'status' => 'canceled',
            ] + $action([
                'reader_action_type' => 'process_payment_intent',
                'reader_action_status' => 'canceled',
            ]),
            StripeTerminalPaymentService::STATUS_FAILED => $payload + [
                // Stripe's own word for a payment waiting on a card it never
                // got. With the failure beside it the till reads this as
                // finished, not as still waiting.
                'status' => 'requires_payment_method',
                'last_payment_error_code' => (string) $state['failure_code'],
                'last_payment_error_message' => (string) $state['failure_message'],
                'failure_message' => (string) $state['failure_message'],
            ] + $action([
                'reader_action_type' => 'process_payment_intent',
                'reader_action_status' => 'failed',
                'reader_action_failure_code' => (string) $state['failure_code'],
                'reader_action_failure_message' => (string) $state['failure_message'],
            ]),
            default => $payload + [
                'status' => 'requires_payment_method',
            ] + $declined + $action([
                'reader_action_type' => 'process_payment_intent',
                'reader_action_status' => 'in_progress',
            ]),
        };
    }

    private function readerLabelFor(Gym $gym, BillingIntent $intent): string
    {
        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $rowId = (int) ($metadata['stripe_terminal_reader_row_id'] ?? 0);
        $reader = $rowId > 0 ? $this->findReader($gym, $rowId) : null;

        return $reader instanceof StripeTerminalReader ? $reader->displayName() : 'Card reader';
    }

    private function currencyFor(Gym $gym): string
    {
        $currency = strtoupper(trim((string) ($gym->currency ?? '')));

        return $currency !== '' ? $currency : 'GBP';
    }

    private function minorUnits(float $amount, string $currency): int
    {
        if (in_array(strtoupper($currency), self::ZERO_DECIMAL_CURRENCIES, true)) {
            return (int) round($amount);
        }

        return (int) round($amount * 100);
    }

    private function nullableInt(mixed $value): ?int
    {
        $number = (int) $value;

        return $number > 0 ? $number : null;
    }

    private function nullableString(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }
}
