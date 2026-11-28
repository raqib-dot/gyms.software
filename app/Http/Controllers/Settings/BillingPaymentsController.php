<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Services\GoCardlessPartnerService;
use App\Services\GymBillingSettingsPayload;
use App\Services\PaymentProviderInsightsService;
use App\Services\StripePartnerService;
use App\Support\Billing\GymReceiptSettings;
use App\Support\Payments\GymPaymentMethods;
use App\Support\Settings\GymBillingOptions;
use App\Support\Settings\GymGeneralOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * Settings → Billing & Payments.
 *
 * How the gym takes money from its members: which providers are on, what the
 * billing and tax defaults are, and how Direct Debit behaves when a payment
 * fails. The gym's own subscription to this platform is a different page —
 * Settings → Plan & Subscription.
 */
class BillingPaymentsController extends Controller
{
    /** Settings that must land in storage as true booleans, not "1" and "0". */
    private const BOOLEAN_KEYS = [
        'billing.auto_select_recurring',
        'billing.partial_payments',
        'billing.require_billing_address',
        'billing.automatic_receipts',
        'billing.store_cards',
        'tax.inclusive_pricing',
        'tax.pdf_receipts',
        'direct_debit.retry_failed',
    ];

    /** Settings that must land in storage as integers, not numeric strings. */
    private const INTEGER_KEYS = [
        'tax.next_invoice_number',
        'tax.next_receipt_number',
        'direct_debit.collection_schedule_days',
        'direct_debit.prenotification_days',
        'direct_debit.grace_period_days',
    ];


    public function __construct(
        private readonly GymBillingSettingsPayload $payload,
        private readonly GymPaymentMethods $paymentMethods,
        private readonly PaymentProviderInsightsService $insights,
    ) {}

    public function index(Request $request): View
    {
        $gym = $this->gym($request);

        return view('settings.payments', [
            'billingSettings' => $this->payload->build(
                $request->user(),
                $gym,
                (string) $request->query('period', GymBillingSettingsPayload::DEFAULT_PERIOD)
            ),
        ]);
    }

    /**
     * Re-read the summary card on its own, either because the period changed
     * or because someone asked for fresh provider figures.
     */
    public function summary(Request $request): JsonResponse
    {
        $gym = $this->gym($request);
        $refresh = $request->boolean('refresh');

        return response()->json([
            'summary' => $this->payload->summary(
                $gym,
                (string) $request->query('period', GymBillingSettingsPayload::DEFAULT_PERIOD),
                $this->insights->forGym($gym, 90, $refresh)
            ),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = $this->gym($request);
        $data = $this->validated($request, $gym);

        $before = $this->payload->form($gym);

        // Which providers are on is shared with Settings → Integrations, so it
        // is written through the same class both screens already use.
        $this->paymentMethods->apply($gym, $data['kiosk_methods']);
        $gym->refresh();

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.paypal.enabled', $data['paypal_enabled']);
        data_set($settings, 'integrations.paypal.enabled', $data['paypal_enabled']);
        data_set($settings, 'payments.billing', $data['billing']);

        // The VAT number is kept with the POS receipt settings, where the
        // till reads it, so this page and POS > Receipts edit one value.
        $tax = $data['tax'];
        if (array_key_exists('vat_number', $tax)) {
            data_set($settings, 'pos.receipt.vat_number', $tax['vat_number']);
        }
        unset($tax['vat_number']);

        // A page loaded before "Show tax on member receipts" existed does not
        // send it. The saved choice is kept rather than switched off.
        if (! array_key_exists('show_on_receipts', $tax)) {
            $saved = data_get($settings, 'payments.tax.show_on_receipts');
            if ($saved !== null) {
                $tax['show_on_receipts'] = (bool) $saved;
            }
        }

        // When tax started to show on receipts. A payment made before then
        // never gets a tax line, even if its receipt is first opened later:
        // a gym turns this on once it is registered for VAT, and a sale from
        // before registration had no VAT in it. Kept while the switch stays
        // on, and set again each time it is turned back on.
        $savedSince = GymReceiptSettings::showTaxOnReceiptsSince($gym);
        if (($tax['show_on_receipts'] ?? false) === true) {
            $tax['show_on_receipts_since'] = $savedSince !== null
                ? $savedSince->toIso8601String()
                : now()->toIso8601String();
        }

        data_set($settings, 'payments.tax', $tax);
        data_set($settings, 'payments.direct_debit', $data['direct_debit']);

        $gym->forceFill([
            'settings' => $settings,
            'currency' => $data['currency'],
        ])->save();

        $gym = $gym->fresh();
        $after = $this->payload->form($gym);
        $this->recordChange($request, $gym, $before, $after);

        return response()->json([
            'message' => 'Billing and payment settings saved.',
            'settings' => $this->payload->build(
                $request->user(),
                $gym,
                (string) $request->input('period', GymBillingSettingsPayload::DEFAULT_PERIOD)
            ),
        ]);
    }

    /**
     * Ask each connected provider whether it would take a payment right now.
     * Nothing is charged — this only checks the connection.
     */
    public function test(
        Request $request,
        StripePartnerService $stripePartner,
        GoCardlessPartnerService $goCardlessPartner,
    ): JsonResponse {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = $this->gym($request);

        $results = array_values(array_filter([
            $this->testStripe($gym, $stripePartner),
            $this->testGoCardless($gym, $goCardlessPartner),
            $this->testPayPal($gym),
        ]));

        if ($results === []) {
            return response()->json([
                'message' => 'No payment provider is connected yet. Connect one in Integrations first.',
                'results' => [],
            ]);
        }

        $failed = count(array_filter($results, static fn (array $row): bool => ! $row['ok']));

        return response()->json([
            'message' => $failed === 0
                ? 'Every connected provider answered.'
                : sprintf('%d of %d providers reported a problem.', $failed, count($results)),
            'results' => $results,
        ]);
    }

    // ── Validation ──────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, Gym $gym): array
    {
        $validated = $request->validate([
            'currency' => ['required', 'string', Rule::in(GymGeneralOptions::currencyCodes())],
            // The page posts FormData, which cannot carry an empty array, so
            // "every method off" arrives as an empty value that Laravel turns
            // into null. That still counts as a choice (the key is present) and
            // falls through to the cash fallback below.
            'accepted_methods' => ['present', 'nullable', 'array'],
            'accepted_methods.*' => ['string', Rule::in(array_keys(GymBillingOptions::METHOD_LABELS))],

            'billing.default_method' => ['nullable', 'string', Rule::in(array_keys(GymBillingOptions::METHOD_LABELS))],
            'billing.auto_select_recurring' => ['required', 'boolean'],
            'billing.retry_rule' => ['required', 'string', Rule::in(array_keys(GymBillingOptions::RETRY_RULES))],
            'billing.partial_payments' => ['required', 'boolean'],
            'billing.require_billing_address' => ['required', 'boolean'],
            'billing.automatic_receipts' => ['required', 'boolean'],
            'billing.store_cards' => ['required', 'boolean'],

            'tax.percentage' => ['required', 'numeric', 'min:0', 'max:100'],
            'tax.label' => ['required', 'string', 'max:20'],
            'tax.invoice_prefix' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9-]+$/'],
            'tax.receipt_prefix' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9-]+$/'],
            'tax.next_invoice_number' => ['required', 'integer', 'min:1', 'max:99999999'],
            'tax.next_receipt_number' => ['required', 'integer', 'min:1', 'max:99999999'],
            'tax.inclusive_pricing' => ['required', 'boolean'],
            'tax.pdf_receipts' => ['required', 'boolean'],
            // Optional, so a page loaded before these fields existed still
            // saves. A missing field leaves the saved value as it is.
            'tax.show_on_receipts' => ['sometimes', 'boolean'],
            'tax.vat_number' => ['sometimes', 'nullable', 'string', 'max:40'],

            'direct_debit.collection_schedule_days' => ['required', 'integer', Rule::in(array_keys(GymBillingOptions::COLLECTION_SCHEDULES))],
            'direct_debit.prenotification_days' => ['required', 'integer', Rule::in(array_keys(GymBillingOptions::PRENOTIFICATION_DAYS))],
            'direct_debit.retry_failed' => ['required', 'boolean'],
            'direct_debit.grace_period_days' => ['required', 'integer', Rule::in(array_keys(GymBillingOptions::GRACE_PERIODS))],
            'direct_debit.cancel_rule' => ['required', 'string', Rule::in(array_keys(GymBillingOptions::CANCEL_RULES))],
            'direct_debit.refund_policy' => ['nullable', 'string', 'max:1000'],
        ], [
            'tax.invoice_prefix.regex' => 'Use letters, numbers and dashes only.',
            'tax.receipt_prefix.regex' => 'Use letters, numbers and dashes only.',
        ]);

        $submitted = array_map('strval', $validated['accepted_methods'] ?? []);
        $payPal = in_array('paypal', $submitted, true);

        // PayPal is stored beside the others but is not one of the three
        // GymPaymentMethods covers, so it is split off before that check.
        $methods = $this->paymentMethods->normalize($submitted);

        $problems = $this->paymentMethods->validate($gym, $methods);
        if ($problems !== []) {
            throw ValidationException::withMessages(['accepted_methods' => $problems]);
        }

        // Cash stays on when nothing else is, so a gym is never left with no
        // way at all to take a payment.
        if ($methods === [] && ! $payPal) {
            $methods = [GymPaymentMethods::CASH];
        }

        $applied = $payPal ? [...$methods, 'paypal'] : $methods;

        $default = (string) ($validated['billing']['default_method'] ?? '');
        if ($default !== '' && ! in_array($default, $applied, true)) {
            throw ValidationException::withMessages([
                'billing.default_method' => ['Switch that method on before making it the default.'],
            ]);
        }

        $validated['accepted_methods'] = $applied;
        $validated['kiosk_methods'] = $methods;
        $validated['paypal_enabled'] = $payPal;
        $validated['billing']['default_method'] = $default;
        $validated['currency'] = strtoupper($validated['currency']);
        $validated['tax']['percentage'] = round((float) $validated['tax']['percentage'], 2);
        $validated['tax']['label'] = trim($validated['tax']['label']);
        $validated['tax']['invoice_prefix'] = strtoupper(trim($validated['tax']['invoice_prefix']));
        $validated['tax']['receipt_prefix'] = strtoupper(trim($validated['tax']['receipt_prefix']));
        $validated['direct_debit']['refund_policy'] = trim((string) ($validated['direct_debit']['refund_policy'] ?? ''));

        // The page posts a form, so "1", "0" and "7" arrive as strings and the
        // boolean and integer rules accept them as they are. They are cast here
        // rather than on the way out, so what lands in `gyms.settings` is
        // typed for anything else that reads it.
        foreach (self::BOOLEAN_KEYS as $path) {
            data_set($validated, $path, filter_var(data_get($validated, $path), FILTER_VALIDATE_BOOLEAN));
        }

        foreach (self::INTEGER_KEYS as $path) {
            data_set($validated, $path, (int) data_get($validated, $path));
        }

        if (array_key_exists('show_on_receipts', $validated['tax'])) {
            $validated['tax']['show_on_receipts'] = filter_var($validated['tax']['show_on_receipts'], FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('vat_number', $validated['tax'])) {
            $validated['tax']['vat_number'] = trim((string) ($validated['tax']['vat_number'] ?? ''));
        }

        // Tax on a receipt needs the number it is registered under. Without
        // one the switch would do nothing, so the owner is told why.
        $showsTax = $validated['tax']['show_on_receipts'] ?? GymReceiptSettings::showTaxOnReceipts($gym);
        $vatNumber = $validated['tax']['vat_number'] ?? GymReceiptSettings::taxNumber($gym);
        if ($showsTax && $vatNumber === '') {
            throw ValidationException::withMessages([
                'tax.vat_number' => ['Add your VAT or tax number to show tax on member receipts.'],
            ]);
        }

        return $validated;
    }

    // ── Provider checks ─────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>|null
     */
    private function testStripe(Gym $gym, StripePartnerService $partner): ?array
    {
        $connection = GymPaymentConnection::findForGym((int) $gym->id, 'stripe', 'connected');

        if (! $connection instanceof GymPaymentConnection) {
            return null;
        }

        $summary = $partner->connectionVerificationSummary(
            $partner->refreshConnectionVerificationStatus($connection)
        );

        $ready = (bool) ($summary['is_ready_for_payments'] ?? false);

        return $this->result('stripe', 'Stripe', $ready, $ready
            ? 'Ready to take card payments.'
            : (trim((string) ($summary['message'] ?? '')) ?: 'Stripe account setup is not finished.'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function testGoCardless(Gym $gym, GoCardlessPartnerService $partner): ?array
    {
        $connection = GymPaymentConnection::findForGym((int) $gym->id, 'gocardless', 'connected');

        if (! $connection instanceof GymPaymentConnection) {
            return null;
        }

        $summary = $partner->connectionVerificationSummary(
            $partner->refreshConnectionVerificationStatus($connection)
        );

        $ready = (bool) ($summary['is_ready_for_payments'] ?? false);

        return $this->result('gocardless', 'GoCardless', $ready, $ready
            ? 'Ready to collect Direct Debits.'
            : (trim((string) ($summary['message'] ?? '')) ?: 'GoCardless setup is not finished.'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function testPayPal(Gym $gym): ?array
    {
        $clientId = trim((string) $gym->getSetting('integrations.paypal.client_id', ''));
        $secret = trim((string) $gym->getSetting('integrations.paypal.secret', ''));

        if ($clientId === '' || $secret === '') {
            return null;
        }

        $live = strtolower(trim((string) $gym->getSetting('integrations.paypal.environment', 'sandbox'))) === 'live';
        $base = trim((string) ($live
            ? config('services.paypal.base_url_live', 'https://api-m.paypal.com')
            : config('services.paypal.base_url_sandbox', 'https://api-m.sandbox.paypal.com')));

        if ($base === '') {
            return $this->result('paypal', 'PayPal', false, 'No PayPal API address is configured for this mode.');
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(12)
                ->withBasicAuth($clientId, $secret)
                ->post(rtrim($base, '/').'/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        } catch (Throwable) {
            return $this->result('paypal', 'PayPal', false, 'Could not reach PayPal.');
        }

        return $response->successful()
            ? $this->result('paypal', 'PayPal', true, sprintf('Credentials accepted in %s mode.', $live ? 'live' : 'sandbox'))
            : $this->result('paypal', 'PayPal', false, 'PayPal turned down the saved credentials.');
    }

    /**
     * @return array<string, mixed>
     */
    private function result(string $key, string $label, bool $ok, string $message): array
    {
        return ['key' => $key, 'label' => $label, 'ok' => $ok, 'message' => $message];
    }

    // ── Shared ──────────────────────────────────────────────────────────────

    /**
     * Leave a trail of what changed, so the events table on the page can show
     * who last touched these settings.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function recordChange(Request $request, Gym $gym, array $before, array $after): void
    {
        $flatBefore = $this->flatten($before);
        $flatAfter = $this->flatten($after);

        $changed = array_keys(array_diff_assoc(
            array_map(static fn ($value): string => json_encode($value) ?: '', $flatAfter),
            array_map(static fn ($value): string => json_encode($value) ?: '', $flatBefore),
        ));

        if ($changed === []) {
            return;
        }

        AuditLog::create([
            'gym_id' => $gym->id,
            'user_id' => $request->user()->id,
            'auditable_type' => Gym::class,
            'auditable_id' => $gym->id,
            'event' => 'billing_settings_updated',
            'old_values' => array_intersect_key($flatBefore, array_flip($changed)),
            'new_values' => array_intersect_key($flatAfter, array_flip($changed)),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'url' => $request->fullUrl(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $flat += $this->flatten($value, $path);

                continue;
            }

            $flat[$path] = $value;
        }

        return $flat;
    }

    private function gym(Request $request): Gym
    {
        return Gym::findOrFail($request->user()->gym_id);
    }
}
