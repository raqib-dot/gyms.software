<?php

namespace App\Http\Requests\TenantWebsite;

use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use App\Support\TenantHostContext;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class StartWebsiteMembershipCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->resolveGym() instanceof Gym;
    }

    public function rules(): array
    {
        $gym = $this->resolveGym();
        $minAgeYears = (int) config('kiosk.min_member_age_years', 16);
        $maxDob = now()->subYears($minAgeYears)->toDateString();

        return [
            'plan_id' => [
                'required',
                'integer',
                Rule::exists('membership_plans', 'id')
                    ->where(fn ($query) => $query
                        ->where('gym_id', $gym?->id ?? 0)
                        ->where('is_active', true)
                        ->where('is_visible', true)
                    ->whereNull('deleted_at')),
            ],
            'handoff_token' => ['nullable', 'string', 'max:100'],
            'payment_method' => ['required', Rule::in(['direct_debit', 'stripe', 'paypal', 'cash'])],
            'name' => ['required_without_all:first_name,last_name', 'nullable', 'string', 'max:255'],
            'first_name' => ['required_without:name', 'nullable', 'string', 'max:100'],
            'last_name' => ['required_without:name', 'nullable', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'phone' => ['required', 'string', 'max:30'],
            'date_of_birth' => ['required', 'date', 'before_or_equal:' . $maxDob],
            'address_line_1' => ['nullable', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'county' => ['nullable', 'string', 'max:100'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'emergency_contact_name' => ['required', 'string', 'max:255'],
            'emergency_contact_phone' => ['required', 'string', 'max:20'],
            'transactional_consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
            'waiver_accepted' => ['accepted'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // This runs even when the field rules have already refused the
            // value, so a list posted as payment_method[] can reach here.
            $rawPaymentMethod = $this->input('payment_method');
            if (!is_scalar($rawPaymentMethod)) {
                return;
            }

            $paymentMethod = strtolower(trim((string) $rawPaymentMethod));
            if ($paymentMethod === '') {
                return;
            }

            $planRequiresRecurringCollection = $this->selectedPlanRequiresRecurringCollection();

            if ($paymentMethod === 'paypal' && $planRequiresRecurringCollection) {
                $validator->errors()->add(
                    'payment_method',
                    'PayPal is available for one-off checkout only. Choose Direct Debit or Stripe for recurring memberships.'
                );
                return;
            }

            $available = match ($paymentMethod) {
                'direct_debit' => $this->gocardlessIsAvailableForPublicCheckout(),
                'stripe' => $this->stripeIsAvailableForPublicCheckout(),
                'paypal' => $this->paypalIsAvailableForPublicCheckout(),
                'cash' => $this->cashIsAvailableForPublicCheckout(),
                default => false,
            };

            if ($available) {
                return;
            }

            $validator->errors()->add(
                'payment_method',
                match ($paymentMethod) {
                    'direct_debit' => 'Direct Debit is not currently available for online checkout at this gym.',
                    'stripe' => 'Stripe is not currently available for online checkout at this gym.',
                    'paypal' => 'PayPal is not currently available for online checkout at this gym.',
                    'cash' => 'Pay at gym counter is not currently available for this gym.',
                    default => 'The selected payment method is invalid.',
                }
            );
        });
    }

    /**
     * No field on the join form is a list, and the form page reads every old
     * value as text. Laravel would flash the post as it arrived, so a value
     * posted as a list (for example payment_method[]=stripe) crashed the form
     * page the visitor was sent back to. Send them back with the lists left
     * out instead.
     */
    protected function failedValidation(ValidatorContract $validator): void
    {
        if ($this->expectsJson()) {
            parent::failedValidation($validator);
        }

        $textOnly = array_filter(
            $this->input(),
            static fn (mixed $value): bool => !is_array($value)
        );

        throw new ValidationException(
            $validator,
            $this->redirector
                ->to($this->getRedirectUrl())
                ->withInput($textOnly)
                ->withErrors($validator->errors(), $this->errorBag)
        );
    }

    private function resolveGym(): ?Gym
    {
        $hostContext = app(TenantHostContext::class);

        return $hostContext->gym instanceof Gym ? $hostContext->gym : null;
    }

    private function gocardlessIsAvailableForPublicCheckout(): bool
    {
        $gym = $this->resolveGym();

        if (!$gym) {
            return false;
        }

        // A kiosk handoff is a kiosk sale finished on the member's phone, so
        // it goes by the kiosk's Direct Debit switch, not the website's.
        $surface = $this->carriesKioskHandoff($gym)
            ? PaymentSurface::KIOSK_REGISTRATION_HANDOFF
            : PaymentSurface::PUBLIC_WEBSITE;

        return app(PaymentMethodAvailabilityService::class)
            ->methodIsAvailable($gym, $surface, 'gocardless');
    }

    /**
     * Whether the request carries a handoff this gym's kiosk issued, read the
     * same way the checkout controller reads it.
     */
    private function carriesKioskHandoff(Gym $gym): bool
    {
        $handoffToken = $this->input('handoff_token');
        if (!is_string($handoffToken) || trim($handoffToken) === '') {
            return false;
        }

        $payload = Cache::get('kiosk:gocardless_handoff:' . trim($handoffToken));

        return is_array($payload) && (int) ($payload['gym_id'] ?? 0) === (int) $gym->id;
    }

    private function stripeIsAvailableForPublicCheckout(): bool
    {
        $gym = $this->resolveGym();

        if (!$gym) {
            return false;
        }

        return app(PaymentMethodAvailabilityService::class)
            ->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'stripe');
    }

    private function paypalIsAvailableForPublicCheckout(): bool
    {
        $gym = $this->resolveGym();

        if (!$gym) {
            return false;
        }

        return app(PaymentMethodAvailabilityService::class)
            ->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'paypal');
    }

    private function cashIsAvailableForPublicCheckout(): bool
    {
        $gym = $this->resolveGym();

        return $gym !== null
            && (bool) data_get($gym->settings, 'payments.providers.cash.enabled', false);
    }

    private function selectedPlanRequiresRecurringCollection(): bool
    {
        $gym = $this->resolveGym();
        if (!$gym) {
            return false;
        }

        $planId = (int) $this->input('plan_id', 0);
        if ($planId <= 0) {
            return false;
        }

        $plan = MembershipPlan::query()
            ->where('id', $planId)
            ->where('gym_id', (int) $gym->id)
            ->where('is_active', true)
            ->where('is_visible', true)
            ->whereNull('deleted_at')
            ->first();

        if (!$plan instanceof MembershipPlan) {
            return false;
        }

        if (!(bool) $plan->auto_renew) {
            return false;
        }

        $billingPeriod = MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period);

        return in_array($billingPeriod, ['daily', 'weekly', 'monthly', 'bi_annual', 'yearly'], true);
    }
}
