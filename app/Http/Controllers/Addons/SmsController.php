<?php

namespace App\Http\Controllers\Addons;

use App\Exceptions\Sms\SmsOperationException;
use App\Exceptions\Sms\SmsSentButNotRecordedException;
use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Models\GymSmsAlphaSenderRegistration;
use App\Models\SmsDestinationRate;
use App\Models\SmsNumberChargeConfig;
use App\Models\SmsTopupProduct;
use App\Models\User;
use App\Services\SmsAlphaSenderCatalog;
use App\Services\SmsAddonService;
use App\Services\SmsBillingService;
use App\Services\SmsCatalogueService;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use App\Support\TwilioWebhookUrls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SmsController extends Controller
{
    private const OFFERED_NUMBERS_SESSION_KEY = 'sms_number_search_offers';

    private const OFFERED_NUMBERS_KEPT = 100;

    public function __construct(
        protected SmsAddonService $smsAddonService,
        protected SmsBillingService $smsBillingService,
        protected SmsCatalogueService $smsCatalogue,
        protected SmsAlphaSenderCatalog $alphaSenderCatalog,
        protected TwilioConfigService $twilioConfig,
        protected TwilioService $twilioService,
    ) {
    }

    public function index(Request $request): View
    {
        $gym = $request->user()?->gym;
        $addon = $gym?->smsAddon?->loadMissing('messages.member');
        $members = $gym instanceof Gym
            ? User::query()
                ->where('gym_id', $gym->id)
                ->where('role', User::ROLE_MEMBER)
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->limit(50)
                ->get()
            : collect();
        // Member conversations only. Staff alerts (a failed payment, a
        // membership ending) are recorded against the owner or manager they
        // went to, and a staff member has no thread page to open.
        $recentThreads = $addon instanceof GymSmsAddon
            ? $addon->messages()
                ->whereHas('member', fn ($query) => $query
                    ->where('role', User::ROLE_MEMBER)
                    ->where('gym_id', $addon->gym_id))
                ->with('member')
                ->latest()
                ->get()
                ->unique('member_user_id')
                ->values()
            : collect();
        // Number prices and top-up products are edited on the admin node; a
        // client node shows its copy.
        $this->smsCatalogue->refreshFromAdminNode();
        $visibleNumberConfigs = SmsNumberChargeConfig::query()
            ->where('is_visible', true)
            ->orderBy('country_iso')
            ->orderBy('number_type')
            ->get();
        $alphaOnboardingCountry = $this->alphaOnboardingCountry($gym);
        // An add-on with nothing set up on it gets the same setup panel as a
        // gym with no add-on: credit bought before any sender exists, or a
        // number order that was undone. The pending panel has no way forward.
        $needsSender = !($addon instanceof GymSmsAddon)
            || ($addon->provisioning_status === 'none'
                && (!$addon->isActive() || (!$addon->hasNumber() && !$addon->hasMessagingService())));
        $showAlphaOnboarding = $needsSender && is_array($alphaOnboardingCountry);
        $alphaSenderCountries = collect();
        $alphaSenderSummary = [
            'dynamic_supported' => 0,
            'registration_required' => 0,
            'unsupported' => 0,
        ];

        if ($addon instanceof GymSmsAddon) {
            $registrations = $addon->alphaSenderRegistrations()->get()->keyBy('country_iso');
            $alphaSenderCountries = $this->alphaSenderCatalog->registrationCountries()
                ->map(function (array $country) use ($registrations): array {
                    $country['registration'] = $registrations->get($country['iso_code']);

                    return $country;
                })
                ->sortBy('country_name')
                ->values();

            $allCountries = $this->alphaSenderCatalog->all();
            $alphaSenderSummary = [
                'dynamic_supported' => $allCountries->where('support_status', 'supported')->where('registration_requirement', 'none')->count(),
                'registration_required' => $allCountries->where('registration_requestable', true)->count(),
                'unsupported' => $allCountries->where('support_status', 'unsupported')->count(),
            ];
        }

        return view('addons.sms.index', [
            'gym' => $gym,
            'addon' => $addon,
            'members' => $members,
            'recentThreads' => $recentThreads,
            'visibleNumberConfigs' => $visibleNumberConfigs,
            'needsSender' => $needsSender,
            'resumeChargeConfig' => $addon instanceof GymSmsAddon && $addon->isNumberSwitchedOff()
                ? $this->numberChargeConfigFor($addon)
                : null,
            'showAlphaOnboarding' => $showAlphaOnboarding,
            'alphaOnboardingCountry' => $alphaOnboardingCountry,
            'topupProducts' => SmsTopupProduct::query()
                ->where('is_active', true)
                ->orderBy('display_order')
                ->get(),
            'alphaSenderCountries' => $alphaSenderCountries,
            'alphaSenderSummary' => $alphaSenderSummary,
        ]);
    }

    public function showTopUp(Request $request): View
    {
        $this->smsCatalogue->refreshFromAdminNode();

        return view('addons.sms.top-up', [
            'addon' => $request->user()?->gym?->smsAddon,
            'topupProducts' => SmsTopupProduct::query()
                ->where('is_active', true)
                ->orderBy('display_order')
                ->get(),
        ]);
    }

    public function pricing(Request $request): View
    {
        $this->smsCatalogue->refreshFromAdminNode();

        return view('addons.sms.pricing', [
            'addon' => $request->user()?->gym?->smsAddon,
            'rates' => SmsDestinationRate::query()
                ->where('is_active', true)
                ->orderBy('country_name')
                ->get(),
        ]);
    }

    public function thread(Request $request, User $user): View
    {
        $member = $this->resolveManagedMember($request, $user);
        $addon = $request->user()?->gym?->smsAddon;

        return view('addons.sms.thread', [
            'addon' => $addon,
            'member' => $member,
            'eligibility' => $this->smsAddonService->getMemberEligibilityStatus($member),
            'messages' => $addon instanceof GymSmsAddon
                ? $addon->messages()
                    ->where('member_user_id', $member->id)
                    ->oldest('created_at')
                    ->oldest('id')
                    ->get()
                : collect(),
        ]);
    }

    public function searchNumbers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'country_iso' => ['required', 'string', 'size:2'],
            'number_type' => ['required', Rule::in(['local', 'mobile', 'toll_free'])],
            'search_term' => ['nullable', 'string', 'max:32'],
            'match_mode' => ['nullable', Rule::in(['contains', 'starts_with', 'ends_with'])],
            'voice_enabled' => ['nullable', 'boolean'],
            'sms_enabled' => ['nullable', 'boolean'],
            'mms_enabled' => ['nullable', 'boolean'],
            'fax_enabled' => ['nullable', 'boolean'],
            'exclude_beta' => ['nullable', 'boolean'],
            'exclude_all_address_required' => ['nullable', 'boolean'],
            'exclude_local_address_required' => ['nullable', 'boolean'],
            'exclude_foreign_address_required' => ['nullable', 'boolean'],
            'emergency_enabled' => ['nullable', 'boolean'],
            'region' => ['nullable', 'string', 'max:100'],
            'locality' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'area_code' => ['nullable', 'string', 'max:10'],
        ]);

        $countryIso = strtoupper((string) $validated['country_iso']);
        $numberType = (string) $validated['number_type'];

        $this->smsCatalogue->refreshFromAdminNode();
        $isVisible = SmsNumberChargeConfig::query()
            ->where('country_iso', $countryIso)
            ->where('number_type', $numberType)
            ->where('is_visible', true)
            ->exists();

        if (!$isVisible) {
            return response()->json([
                'message' => 'That country and number type is not currently available for purchase.',
            ], 422);
        }

        $contains = $this->buildContainsPattern(
            (string) ($validated['search_term'] ?? ''),
            (string) ($validated['match_mode'] ?? 'contains'),
        );

        $results = $this->twilioService->searchNumbers([
            'country' => $countryIso,
            'type' => $numberType,
            'contains' => $contains,
            'areaCode' => $validated['area_code'] ?? null,
            'smsEnabled' => $request->boolean('sms_enabled', true),
            'voiceEnabled' => $request->boolean('voice_enabled'),
            'mmsEnabled' => $request->boolean('mms_enabled'),
            'faxEnabled' => $request->boolean('fax_enabled'),
            'beta' => $request->boolean('exclude_beta') ? false : null,
            'excludeAllAddressRequired' => $request->boolean('exclude_all_address_required'),
            'excludeLocalAddressRequired' => $request->boolean('exclude_local_address_required'),
            'excludeForeignAddressRequired' => $request->boolean('exclude_foreign_address_required'),
            'inEmergencyEnabled' => $request->boolean('emergency_enabled'),
            'inRegion' => $validated['region'] ?? null,
            'inLocality' => $validated['locality'] ?? null,
            'inPostalCode' => $validated['postal_code'] ?? null,
        ]);

        $this->rememberOfferedNumbers($request, $countryIso, $numberType, $results);

        return response()->json([
            'data' => $results,
        ]);
    }

    public function provisionAlphaOnboarding(Request $request): RedirectResponse
    {
        $gym = $request->user()?->gym;
        abort_unless($gym instanceof Gym, 404);

        $country = $this->alphaOnboardingCountry($gym);
        if (!is_array($country)) {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'Alpha sender onboarding is not available for this gym region.');
        }

        $addon = GymSmsAddon::query()->firstOrNew([
            'gym_id' => $gym->id,
        ]);

        // Setting up a sender name clears the number from this record, and
        // the gym would go on renting a number it can no longer see.
        if ($addon->exists && $addon->isNumberSwitchedOff()) {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'This gym already has an SMS number. Turn it back on from this page.');
        }

        if ($addon->exists && trim((string) $addon->twilio_messaging_service_sid) !== '' && $addon->isActive()) {
            return redirect()
                ->route('addons.sms.index')
                ->with('success', 'SMS alpha sender onboarding is already active for this gym.');
        }

        try {
            $messagingService = $this->twilioService->createMessagingService(
                $this->twilioCallbackConfig($gym),
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'Twilio could not provision the SMS Messaging Service for alpha sender onboarding.');
        }

        $addon->forceFill([
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => null,
            'twilio_phone_number_sid' => null,
            'twilio_messaging_service_sid' => (string) ($messagingService->messagingServiceSid ?? ''),
            'number_country_iso' => null,
            'number_type' => null,
            'stripe_subscription_item_id' => null,
            'monthly_charge_amount_pence' => null,
        ])->save();

        return redirect()
            ->route('addons.sms.index')
            ->with('success', 'Alpha sender SMS onboarding is ready.');
    }

    public function purchaseNumber(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'country_iso' => ['required', 'string', 'size:2'],
            'number_type' => ['required', Rule::in(['local', 'mobile', 'toll_free'])],
            'phone_number' => ['required', 'string', 'max:30'],
        ]);

        $gym = $request->user()?->gym;
        abort_unless($gym instanceof Gym, 404);

        $existingAddon = $gym->smsAddon;
        if ($existingAddon instanceof GymSmsAddon && $existingAddon->hasNumber() && $existingAddon->isActive()) {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'This gym already has an active SMS number.');
        }

        // Buying another number would leave the first one rented and unused.
        if ($existingAddon instanceof GymSmsAddon && $existingAddon->isNumberSwitchedOff()) {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'This gym already has an SMS number. Turn it back on from this page.');
        }

        // An earlier order that never finished still has its monthly charge
        // on the subscription. A second order would add a second charge and
        // overwrite the stored id of the first, leaving nothing to remove it.
        if ($existingAddon instanceof GymSmsAddon
            && !$existingAddon->isActive()
            && trim((string) $existingAddon->stripe_subscription_item_id) !== '') {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'Your earlier number order has not finished yet. Contact support before choosing another number.');
        }

        $this->smsCatalogue->refreshFromAdminNode();
        $chargeConfig = SmsNumberChargeConfig::query()
            ->where('country_iso', strtoupper((string) $validated['country_iso']))
            ->where('number_type', (string) $validated['number_type'])
            ->where('is_visible', true)
            ->first();

        if (!$chargeConfig instanceof SmsNumberChargeConfig) {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'That number option is not currently available.');
        }

        if (!is_string($chargeConfig->stripe_price_id) || trim($chargeConfig->stripe_price_id) === '') {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'This number option is not yet connected to Stripe billing.');
        }

        // The price comes from the country and type in the request, so the
        // number has to be one a search for that country and type returned.
        // Without this, any number Twilio sells could be bought at the
        // cheapest visible price.
        if (!$this->wasOfferedNumber($request, (string) $chargeConfig->country_iso, (string) $chargeConfig->number_type, (string) $validated['phone_number'])) {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'That number is not in your search results. Search again and choose a number from the list.');
        }

        $addon = GymSmsAddon::query()->firstOrNew([
            'gym_id' => $gym->id,
        ]);

        // What the add-on goes back to if Twilio cannot supply the number.
        $beforeOrder = [
            'status' => $addon->status ?? 'inactive',
            'provisioning_status' => $addon->provisioning_status ?? 'none',
            'twilio_phone_number' => $addon->twilio_phone_number,
            'number_country_iso' => $addon->number_country_iso,
            'number_type' => $addon->number_type,
            'stripe_subscription_item_id' => $addon->stripe_subscription_item_id,
            'monthly_charge_amount_pence' => $addon->monthly_charge_amount_pence,
        ];

        try {
            $subscriptionItemId = $this->smsBillingService->addNumberSubscriptionItem(
                $gym,
                (string) $chargeConfig->stripe_price_id,
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('addons.sms.index')
                ->with('error', $e->getMessage());
        }

        $addon->fill([
            'status' => 'inactive',
            'provisioning_status' => 'stripe_paid_twilio_pending',
            'twilio_phone_number' => (string) $validated['phone_number'],
            'number_country_iso' => strtoupper((string) $validated['country_iso']),
            'number_type' => (string) $validated['number_type'],
            'stripe_subscription_item_id' => $subscriptionItemId,
            'monthly_charge_amount_pence' => (int) $chargeConfig->monthly_charge_pence,
        ])->save();

        try {
            $purchase = $this->twilioService->purchaseNumber(
                (string) $validated['phone_number'],
                $this->twilioCallbackConfig($gym),
            );
        } catch (\Throwable $e) {
            report($e);

            // The gym has no number, so the monthly charge comes straight
            // back off and the owner can choose another. Only when Stripe
            // will not remove it does the order stay pending, for an admin
            // to retry or cancel.
            try {
                $this->smsBillingService->removeNumberSubscriptionItem($addon);
            } catch (\Throwable $removalError) {
                report($removalError);

                $addon->forceFill([
                    'status' => 'inactive',
                    'provisioning_status' => 'stripe_paid_twilio_pending',
                ])->save();

                return redirect()
                    ->route('addons.sms.index')
                    ->with('error', 'Stripe billing was added, but Twilio could not finish the number purchase. Support has been notified to complete activation.');
            }

            $addon->forceFill($beforeOrder)->save();

            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'Twilio could not supply that number, so its monthly charge has been taken off your subscription. Search again and choose another number.');
        }

        $addon->forceFill([
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => (string) ($purchase->phoneNumber ?? $validated['phone_number']),
            'twilio_phone_number_sid' => (string) ($purchase->sid ?? ''),
            'twilio_messaging_service_sid' => (string) ($purchase->messagingServiceSid ?? ''),
        ])->save();

        return redirect()
            ->route('addons.sms.index')
            ->with('success', 'SMS number purchased and activated successfully.');
    }

    /**
     * Turn a number back on after the subscription that billed it has gone.
     * The monthly charge is added to the subscription the gym is on now. The
     * gym still rents the number, so nothing is bought from Twilio.
     */
    public function resumeNumber(Request $request): RedirectResponse
    {
        $gym = $request->user()?->gym;
        abort_unless($gym instanceof Gym, 404);

        $addon = $gym->smsAddon;
        if (!$addon instanceof GymSmsAddon || !$addon->isNumberSwitchedOff()) {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'This gym has no switched-off SMS number to turn back on.');
        }

        if (trim((string) $gym->stripe_subscription_id) === '') {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'Choose a plan before turning the SMS number back on.');
        }

        $chargeConfig = $this->numberChargeConfigFor($addon);
        if (!$chargeConfig instanceof SmsNumberChargeConfig) {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'This number cannot be turned back on from this page. Contact support to turn it back on.');
        }

        try {
            // The row is held while Stripe is called, so a double click adds
            // the charge once.
            $resumed = DB::connection($addon->getConnectionName())->transaction(function () use ($addon, $gym, $chargeConfig): bool {
                $locked = GymSmsAddon::query()->whereKey($addon->id)->lockForUpdate()->first();
                if (!$locked instanceof GymSmsAddon || !$locked->isNumberSwitchedOff()) {
                    return false;
                }

                $subscriptionItemId = $this->smsBillingService->addNumberSubscriptionItem(
                    $gym,
                    (string) $chargeConfig->stripe_price_id,
                );

                $locked->forceFill([
                    'status' => 'active',
                    'stripe_subscription_item_id' => $subscriptionItemId,
                    'monthly_charge_amount_pence' => (int) $chargeConfig->monthly_charge_pence,
                ])->save();

                return true;
            });
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'The monthly charge could not be added to your plan, so the number is still off. Try again, or contact support.');
        }

        if (!$resumed) {
            return redirect()->route('addons.sms.index');
        }

        return redirect()
            ->route('addons.sms.index')
            ->with('success', 'SMS number turned back on. GBP ' . number_format($chargeConfig->monthly_charge_pence / 100, 2) . ' a month has been added to your plan.');
    }

    /**
     * The monthly price for the kind of number this gym has, when it can be
     * billed through Stripe.
     */
    private function numberChargeConfigFor(GymSmsAddon $addon): ?SmsNumberChargeConfig
    {
        return SmsNumberChargeConfig::query()
            ->where('country_iso', strtoupper((string) $addon->number_country_iso))
            ->where('number_type', (string) $addon->number_type)
            ->whereNotNull('stripe_price_id')
            ->where('stripe_price_id', '!=', '')
            ->first();
    }

    public function checkout(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'sms_topup_product_id' => ['required', 'integer'],
        ]);

        $gym = $request->user()?->gym;
        abort_unless($gym instanceof Gym, 404);

        $this->smsCatalogue->refreshFromAdminNode();
        $product = SmsTopupProduct::query()
            ->where('is_active', true)
            ->findOrFail((int) $validated['sms_topup_product_id']);

        try {
            $checkoutUrl = $this->smsBillingService->createTopUpCheckoutSession($gym, $product);
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('addons.sms.topup.show')
                ->with('error', $e->getMessage());
        }

        return redirect()->away($checkoutUrl);
    }

    public function topUpSuccess(Request $request): RedirectResponse
    {
        $sessionId = trim((string) $request->query('session_id', ''));
        if ($sessionId === '') {
            return redirect()
                ->route('addons.sms.topup.show')
                ->with('error', 'Missing Stripe top-up session reference.');
        }

        try {
            $addon = $this->smsBillingService->handleTopUpSuccess($sessionId);
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('addons.sms.topup.show')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('addons.sms.index')
            ->with('success', 'SMS credits added successfully. New balance: ' . $addon->creditBalance());
    }

    public function send(Request $request, User $user): JsonResponse|RedirectResponse
    {
        $member = $this->resolveManagedMember($request, $user);
        // Twilio refuses anything over 1,600 characters.
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:1600'],
        ], [
            'body.max' => 'A text can be up to 1,600 characters.',
        ]);

        $addon = $request->user()?->gym?->smsAddon;
        if (!$addon instanceof GymSmsAddon) {
            return $this->respondSmsError($request, new SmsOperationException('No active SMS number configured.', 'no_number'));
        }

        try {
            $message = $this->smsAddonService->sendToMember($addon, $member, trim((string) $validated['body']));
        } catch (SmsOperationException $e) {
            return $this->respondSmsError($request, $e);
        } catch (SmsSentButNotRecordedException $e) {
            // The member has the text and the gym paid for it. An error page
            // here made owners send it again and pay twice.
            $notice = 'The text was sent, but it could not be added to this conversation. Do not send it again.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => null,
                    'sent' => true,
                    'twilio_message_sid' => $e->twilioSid,
                    'warning' => $notice,
                ]);
            }

            return redirect()
                ->route('addons.sms.thread', $member)
                ->with('warning', $notice);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message->fresh()?->toArray() ?? $message->toArray(),
            ]);
        }

        return redirect()
            ->route('addons.sms.thread', $member)
            ->with('success', 'SMS sent successfully.');
    }

    public function updateAlphaSender(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'alpha_sender_id' => ['required', 'string', 'max:11', 'regex:/^(?=.*[A-Za-z])[A-Za-z0-9 _+&-]+$/'],
        ]);

        $gym = $request->user()?->gym;
        abort_unless($gym instanceof Gym, 404);

        $addon = $gym->smsAddon;
        if (!$addon instanceof GymSmsAddon || trim((string) $addon->twilio_messaging_service_sid) === '') {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'An active SMS Messaging Service is required before an alpha sender ID can be configured.');
        }

        $alphaSenderId = trim((string) $validated['alpha_sender_id']);

        try {
            $alphaSenderSid = $this->twilioService->replaceAlphaSender((string) $addon->twilio_messaging_service_sid, $alphaSenderId);
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'Twilio could not save the alpha sender ID. Please check the account configuration and try again.');
        }

        $addon->forceFill([
            'alpha_sender_id' => $alphaSenderId,
            'alpha_sender_status' => 'ready',
            'twilio_alpha_sender_sid' => $alphaSenderSid,
            'alpha_sender_last_synced_at' => now(),
            'alpha_sender_last_error' => null,
        ])->save();

        GymSmsAlphaSenderRegistration::query()
            ->where('gym_sms_addon_id', $addon->id)
            ->where('sender_id', '!=', $alphaSenderId)
            ->update([
                'sender_id' => $alphaSenderId,
                'status' => 'requested',
                'reviewed_at' => null,
                'approved_at' => null,
                'twilio_destination_alpha_sender_sid' => null,
            ]);

        return redirect()
            ->route('addons.sms.index')
            ->with('success', 'Alpha sender ID saved successfully.');
    }

    public function storeAlphaSenderRegistration(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'country_iso' => ['required', 'string', 'size:2'],
        ]);

        $gym = $request->user()?->gym;
        abort_unless($gym instanceof Gym, 404);

        $addon = $gym->smsAddon;
        if (!$addon instanceof GymSmsAddon || trim((string) $addon->alpha_sender_id) === '') {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'Save an alpha sender ID before requesting country registration.');
        }

        $country = $this->alphaSenderCatalog->forIso((string) $validated['country_iso']);
        if (!is_array($country) || ($country['registration_requestable'] ?? false) !== true) {
            return redirect()
                ->route('addons.sms.index')
                ->with('error', 'That country is not currently eligible for an alpha sender registration request.');
        }

        GymSmsAlphaSenderRegistration::query()->updateOrCreate(
            [
                'gym_sms_addon_id' => $addon->id,
                'country_iso' => strtoupper((string) $validated['country_iso']),
            ],
            [
                'sender_id' => (string) $addon->alpha_sender_id,
                'status' => 'requested',
                'submitted_at' => now(),
                'reviewed_at' => null,
                'approved_at' => null,
                'twilio_destination_alpha_sender_sid' => null,
            ],
        );

        $addon->forceFill([
            'alpha_sender_status' => 'pending_review',
        ])->save();

        return redirect()
            ->route('addons.sms.index')
            ->with('success', 'Alpha sender registration request submitted for review.');
    }

    private function resolveManagedMember(Request $request, User $user): User
    {
        abort_unless(
            $user->role === User::ROLE_MEMBER && (int) $user->gym_id === (int) ($request->user()?->gym_id ?? 0),
            404
        );

        return $user;
    }

    private function respondSmsError(Request $request, SmsOperationException $e): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $e->getMessage(),
                'reason' => $e->reason,
            ], $e->status);
        }

        return redirect()
            ->back()
            ->with('error', $e->getMessage());
    }

    /**
     * Keep the numbers a search returned in the session, under the country
     * and type that were searched, so a purchase can be checked against them.
     *
     * @param array<int, array<string, mixed>> $results
     */
    private function rememberOfferedNumbers(Request $request, string $countryIso, string $numberType, array $results): void
    {
        $numbers = array_values(array_filter(array_map(
            static fn (array $result): string => trim((string) ($result['phone_number'] ?? '')),
            $results,
        )));
        if ($numbers === []) {
            return;
        }

        $offered = (array) $request->session()->get(self::OFFERED_NUMBERS_SESSION_KEY, []);
        $key = strtoupper($countryIso) . ':' . $numberType;

        // Earlier searches stay valid (a second tab, a changed search term),
        // newest first, up to a fixed number per country and type.
        $offered[$key] = array_slice(
            array_values(array_unique(array_merge($numbers, (array) ($offered[$key] ?? [])))),
            0,
            self::OFFERED_NUMBERS_KEPT,
        );

        $request->session()->put(self::OFFERED_NUMBERS_SESSION_KEY, $offered);
    }

    private function wasOfferedNumber(Request $request, string $countryIso, string $numberType, string $phoneNumber): bool
    {
        $offered = (array) $request->session()->get(self::OFFERED_NUMBERS_SESSION_KEY, []);
        $key = strtoupper($countryIso) . ':' . $numberType;

        return in_array(trim($phoneNumber), (array) ($offered[$key] ?? []), true);
    }

    private function buildContainsPattern(string $searchTerm, string $matchMode): ?string
    {
        $searchTerm = trim($searchTerm);
        if ($searchTerm === '') {
            return null;
        }

        return match ($matchMode) {
            'starts_with' => $searchTerm . '*',
            'ends_with' => '*' . $searchTerm,
            default => '*' . $searchTerm . '*',
        };
    }

    /**
     * @return array<string, string>
     */
    private function twilioCallbackConfig(Gym $gym): array
    {
        // This node hosts the gym, so replies and delivery reports must come
        // here. On a client node that is not the shared platform URL.
        return [
            'friendly_name' => $gym->name . ' SMS',
            'messaging_service_name' => $gym->name . ' SMS',
            ...TwilioWebhookUrls::forThisNode($this->twilioConfig),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function alphaOnboardingCountry(?Gym $gym): ?array
    {
        if (!$gym instanceof Gym || !$gym->hasFeature('reach')) {
            return null;
        }

        $gymCountryIso = strtoupper(trim((string) $gym->country));
        if (preg_match('/^[A-Z]{2}$/', $gymCountryIso) !== 1) {
            return null;
        }

        $country = $this->alphaSenderCatalog->forIso($gymCountryIso);

        return is_array($country) && ($country['support_status'] ?? null) === 'supported'
            ? $country
            : null;
    }
}
