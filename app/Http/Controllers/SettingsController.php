<?php

namespace App\Http\Controllers;

use App\Exceptions\BiometricException;
use App\Http\Controllers\Admin\ReadsScalarQueryInput;
use App\Http\Controllers\Settings\GoCardlessConnectionController;
use App\Http\Controllers\Settings\StripeConnectionController;
use App\Http\Requests\Settings\UpdateWebsiteSettingsRequest;
use App\Mail\StaffInvitation as StaffInvitationMail;
use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\StaffInvitation;
use App\Models\StripeTerminalReader;
use App\Models\Terminal;
use App\Models\User;
use App\Rules\AllowedTurnstileRelayUrl;
use App\Services\BillingCurrencyResolver;
use App\Services\BillingInvoicePdfService;
use App\Services\BiometricService;
use App\Services\DatabaseCleanupService;
use App\Services\DnsRecordInspector;
use App\Services\GoCardlessPartnerService;
use App\Services\GymEmailLimitService;
use App\Services\GymGeneralSettingsPayload;
use App\Services\GymPackageCatalogService;
use App\Services\GymStaffNotificationSettings;
use App\Services\MailcowInboundSettingsService;
use App\Services\MailcowProvisioningService;
use App\Services\NotificationSettingsPayload;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\KioskPairingClaimClient;
use App\Services\QrCodeService;
use App\Services\ReachEmailPersonalization;
use App\Services\ReachEmailTemplateLibrary;
use App\Services\RemoteGymOwnerPasswordSyncService;
use App\Services\SettingsOverviewPayload;
use App\Services\SignupPackageAddonSelection;
use App\Services\SignupSubscriptionProvisioningService;
use App\Services\StaffDirectoryPayload;
use App\Services\StripeBillingConfigService;
use App\Services\StripeConnectedAccountService;
use App\Services\StripeSubscriptionLinkResetService;
use App\Services\StripeTerminalPaymentService;
use App\Services\StripeTerminalService;
use App\Services\StripeTerminalSplashScreenService;
use App\Services\StripeSubscriptionPackageSyncService;
use App\Services\StripePartnerService;
use App\Services\TenantContext;
use App\Support\Billing\PlatformCurrency;
use App\Support\EmailConsent;
use App\Support\GoogleAnalyticsTag;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentProviderCountryEligibility;
use App\Support\Payments\PaymentSurface;
use App\Support\Settings\GymGeneralOptions;
use App\Support\Kiosk\PairingWords;
use App\Support\Settings\SiteVisitors;
use App\Support\Settings\TurnstileRelayConfig;
use App\Support\Website\WebsiteFullPageHtmlSanitizer;
use App\Support\Website\WebsiteFullPageOverrideRenderer;
use App\Support\Website\WebsiteImageCatalog;
use App\Support\Website\WebsiteImageSlotRegistry;
use App\Support\Website\WebsiteLegacyCopyNormalizer;
use App\Support\Website\WebsiteMediaLibrary;
use App\Support\Website\WebsiteSafeHtmlSanitizer;
use App\Support\Website\WebsiteTemplateRegistry;
use App\Support\Website\WebsiteViewModelBuilder;
use Illuminate\Cache\TaggableStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use RuntimeException;
use Stripe\Customer as StripeCustomer;
use Stripe\Exception\ApiConnectionException as StripeApiConnectionException;
use Stripe\Exception\ApiErrorException as StripeApiErrorException;
use Stripe\Invoice as StripeInvoice;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

class SettingsController extends Controller
{
    use ReadsScalarQueryInput;

    /**
     * Display user profile page.
     */
    public function profile(Request $request): View
    {
        $user = $request->user();
        $localeOptions = $this->localeOptions();

        return view('profile.index', compact('user', 'localeOptions'));
    }

    /**
     * Update user profile.
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        // One email can belong to several accounts: a coach who is also a
        // member at another gym, or a removed account whose person was invited
        // back. Only another live account in the same gym may not share it,
        // the rule staff invites follow. An unchanged email is not checked at
        // all, so saving a name or phone never fails on it.
        $emailRules = ['required', 'email', 'max:255'];
        $submittedEmail = $request->input('email');
        if (is_string($submittedEmail) && mb_strtolower(trim($submittedEmail)) !== mb_strtolower(trim((string) $user->email))) {
            $emailRules[] = Rule::unique('users', 'email')
                ->where(fn ($query) => $user->gym_id === null
                    ? $query->whereNull('deleted_at')
                    : $query->where('gym_id', $user->gym_id)->whereNull('deleted_at'))
                ->ignore($user->id);
        }

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => $emailRules,
            'phone' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date'],
            'address_line_1' => ['nullable', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'preferred_language' => ['nullable', 'string', Rule::in($this->supportedLocales())],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'transactional_consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
        ]);

        $validated['notification_preferences'] = EmailConsent::mergePreferences(
            existing: is_array($user->notification_preferences) ? $user->notification_preferences : [],
            transactional: true,
            marketing: $request->boolean('marketing_consent'),
            source: 'profile_update'
        );

        unset($validated['transactional_consent'], $validated['marketing_consent']);

        $user->update($validated);

        return back()->with('success', 'Profile updated successfully.');
    }

    /**
     * Update user password.
     */
    public function updatePassword(Request $request, RemoteGymOwnerPasswordSyncService $passwordSync): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['bail', 'required', 'string', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $request->user();
        $previousPasswordHash = (string) ($user->getAttributes()['password'] ?? '');
        $previousMustChange = (bool) ($user->must_change_password ?? false);

        $user->update([
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
        ]);

        $syncResult = $passwordSync->syncFromAdminNode($user->fresh(), (string) $validated['password']);
        if (! ($syncResult['success'] ?? false)) {
            if ($previousPasswordHash !== '') {
                $user->forceFill([
                    'password' => $previousPasswordHash,
                    'must_change_password' => $previousMustChange,
                ])->save();
            }

            return back()->with('error', 'Password could not be synced to the hosting node. Please retry.');
        }

        // Whoever knew the old password is signed out, remembered devices too.
        app(\App\Services\ClusterSessionLogoutService::class)->signOutOtherDevices($request, $user);

        return back()->with('success', 'Password updated successfully.');
    }

    /**
     * Display settings overview.
     */
    public function index(Request $request, SettingsOverviewPayload $overviewPayload): View|RedirectResponse
    {
        // Software admins should use admin settings
        if ($request->user()->isSoftwareAdmin()) {
            return redirect()->route('admin.settings.index');
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        return view('settings.index', [
            'gym' => $gym,
            'settingsOverview' => $overviewPayload->build($request->user(), $gym),
        ]);
    }

    /**
     * Re-run the overview health checks.
     */
    public function overviewHealthCheck(Request $request, SettingsOverviewPayload $overviewPayload): JsonResponse
    {
        $gym = Gym::findOrFail($request->user()->gym_id);

        return response()->json([
            'health' => $overviewPayload->health($gym),
        ]);
    }

    /**
     * Drop this gym's cached dashboard and report figures.
     */
    public function overviewRefreshCache(Request $request, SettingsOverviewPayload $overviewPayload): JsonResponse
    {
        $gym = Gym::findOrFail($request->user()->gym_id);

        $overviewPayload->refreshCachedFigures($gym);

        return response()->json([
            'message' => 'Figures cleared. The dashboard and reports recalculate on the next load.',
        ]);
    }

    /**
     * The activity rows behind the overview's recent activity card.
     */
    public function overviewActivity(Request $request, SettingsOverviewPayload $overviewPayload): JsonResponse
    {
        $gym = Gym::findOrFail($request->user()->gym_id);

        return response()->json([
            'activity' => $overviewPayload->activity($gym),
        ]);
    }

    /**
     * Display gym settings.
     */
    public function gym(Request $request, GymGeneralSettingsPayload $generalPayload): View
    {
        $gym = Gym::findOrFail($request->user()->gym_id);

        return view('settings.gym', [
            'gym' => $gym,
            'generalSettings' => $generalPayload->build($request->user(), $gym),
        ]);
    }

    /**
     * Put the general settings a gym can safely start over on back to their
     * defaults. Name, contact details and address are left alone — those are
     * the gym's own, not a preference.
     */
    public function resetGymDefaults(Request $request, GymGeneralSettingsPayload $generalPayload): JsonResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'general', GymGeneralSettingsPayload::defaults());

        $gym->settings = $settings;
        $gym->opening_hours = GymGeneralSettingsPayload::defaultOpeningHours();
        $gym->save();

        return response()->json([
            'message' => 'Operating hours, preferences, social links and member ID numbering are back to their defaults.',
            'settings' => $generalPayload->build($request->user(), $gym->fresh()),
        ]);
    }

    /**
     * Display website settings.
     */
    public function website(
        Request $request,
        WebsiteTemplateRegistry $templateRegistry,
        WebsiteImageSlotRegistry $slotRegistry,
        WebsiteImageCatalog $imageCatalog,
        WebsiteMediaLibrary $mediaLibrary,
        WebsiteViewModelBuilder $viewModelBuilder,
    ): View|RedirectResponse {
        $gym = Gym::findOrFail($request->user()->gym_id);

        if (! $gym->hasFeature('website')) {
            return redirect()
                ->route('settings.index')
                ->with('error', 'Website module is not enabled on your current package.');
        }

        $websiteSettings = $this->normalizedWebsiteSettings($gym, $templateRegistry);
        $templates = $templateRegistry->all();

        return view('settings.website', [
            'gym' => $gym,
            'templates' => $templates,
            'websiteSettings' => $websiteSettings,
            'pageEditorSources' => $this->pageEditorSources($gym, $websiteSettings, $templateRegistry, $viewModelBuilder),
            'mediaStudio' => $this->mediaStudioPayload(
                $gym,
                $websiteSettings,
                $templates,
                $slotRegistry,
                $imageCatalog,
                $mediaLibrary,
            ),
        ]);
    }

    public function websiteClassic(
        Request $request,
        WebsiteTemplateRegistry $templateRegistry,
    ): View|RedirectResponse {
        $gym = Gym::findOrFail($request->user()->gym_id);

        if (! $gym->hasFeature('website')) {
            return redirect()
                ->route('settings.index')
                ->with('error', 'Website module is not enabled on your current package.');
        }

        return view('settings.website-classic', [
            'gym' => $gym,
            'templates' => $templateRegistry->all(),
            'websiteSettings' => $this->normalizedWebsiteSettings($gym, $templateRegistry),
        ]);
    }

    public function websitePreview(
        Request $request,
        WebsiteTemplateRegistry $templateRegistry,
        WebsiteViewModelBuilder $viewModelBuilder,
        WebsiteFullPageOverrideRenderer $fullPageRenderer,
        ?string $page = 'home',
    ): Response {
        $page = $page ?: 'home';

        abort_unless(in_array($page, ['home', 'facilities', 'classes', 'memberships', 'contact'], true), 404);

        $gym = Gym::findOrFail($request->user()->gym_id);

        abort_unless($gym->hasFeature('website'), 403);

        // This preview is only for looking at. It sits in a sandboxed frame
        // the settings page cannot read, and nothing shown here is ever saved.
        // It still leaves out anything flashed into the owner's own session
        // (a notice, errors or form input), so the owner sees the page as a
        // visitor would. Flashed values are dropped at the end of this
        // request anyway, so nothing the owner needs later is lost. What the
        // editor can save is scrubbed in renderTemplatePage().
        if ($request->hasSession()) {
            $request->session()->forget(['_old_input', 'errors', 'success', 'error']);
        }
        view()->share('errors', new ViewErrorBag);

        $overrideResponse = $fullPageRenderer->responseFor($gym, $page, true);

        if ($overrideResponse instanceof Response) {
            return $request->boolean('frame') ? $this->framedWebsitePreview($overrideResponse) : $overrideResponse;
        }

        $websiteSettings = $this->normalizedWebsiteSettings($gym, $templateRegistry);
        $template = $templateRegistry->resolve((string) data_get($websiteSettings, 'template_key'));
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'website', $websiteSettings);
        $gym->settings = $settings;
        $website = $viewModelBuilder->build($gym, $template);

        $response = response()
            ->view((string) data_get($template, "views.{$page}", 'tenant.templates.home'), [
                'gym' => $gym,
                'template' => $template,
                'website' => $website,
                'currentPage' => $page,
            ])
            ->header('X-Robots-Tag', 'noindex, nofollow');

        return $request->boolean('frame') ? $this->framedWebsitePreview($response) : $response;
    }

    /**
     * The settings page shows the preview in an iframe sandboxed without
     * allow-scripts (the framed page is same-origin, so letting it run scripts
     * would let it reach into the settings page). The browser refuses every
     * script in there, and fetches the Vite module chunks from an opaque origin
     * that CORS rejects, so each load logged a stack of errors for nothing.
     * Drop the scripts and module preloads, and show the content that a script
     * would normally fade in.
     */
    private function framedWebsitePreview(Response $response): Response
    {
        $html = (string) $response->getContent();
        $stripped = preg_replace(
            ['#<script\b[^>]*>.*?</script\s*>#is', '#<link\b[^>]*\brel=(["\']?)modulepreload\1[^>]*>#i'],
            '',
            $html,
        );

        if (! is_string($stripped)) {
            return $response;
        }

        $revealStyle = '<style>[data-reveal], [data-strength-reveal] { opacity: 1 !important; transform: none !important; }</style>';
        $headEnd = stripos($stripped, '</head>');
        $stripped = $headEnd === false
            ? $revealStyle.$stripped
            : substr_replace($stripped, $revealStyle, $headEnd, 0);

        return $response->setContent($stripped);
    }

    /**
     * The selected template's own HTML for one page, ignoring any saved
     * full-page edit, so the editor can load the defaults back in.
     */
    public function websiteDefaultSource(
        Request $request,
        WebsiteTemplateRegistry $templateRegistry,
        WebsiteViewModelBuilder $viewModelBuilder,
        string $page,
    ): JsonResponse {
        abort_unless(in_array($page, ['home', 'facilities', 'classes', 'memberships', 'contact'], true), 404);

        $gym = Gym::findOrFail($request->user()->gym_id);

        abort_unless($gym->hasFeature('website'), 403);

        $websiteSettings = $this->normalizedWebsiteSettings($gym, $templateRegistry);
        $requestedTemplate = $templateRegistry->find($this->scalarInput($request, 'template_key'));

        if ($requestedTemplate !== null) {
            $websiteSettings['template_key'] = $requestedTemplate['key'];
        }

        $template = $templateRegistry->resolve((string) data_get($websiteSettings, 'template_key'));
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'website', $websiteSettings);
        $gym->settings = $settings;

        return response()->json([
            'template_key' => $template['key'],
            'page' => $page,
            'html' => $this->renderTemplatePage($gym, $template, $viewModelBuilder->build($gym, $template), $page),
        ]);
    }

    /**
     * Update website settings.
     */
    public function updateWebsite(
        UpdateWebsiteSettingsRequest $request,
        WebsiteTemplateRegistry $templateRegistry,
        WebsiteMediaLibrary $mediaLibrary,
        WebsiteImageCatalog $imageCatalog,
    ): RedirectResponse {
        $gym = Gym::findOrFail($request->user()->gym_id);

        if (! $gym->hasFeature('website')) {
            return redirect()
                ->route('settings.index')
                ->with('error', 'Website module is not enabled on your current package.');
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];
        $currentWebsiteSettings = is_array(data_get($settings, 'website')) ? data_get($settings, 'website') : [];
        $validated = $request->validated();
        $normalizedInput = $this->normalizeWebsiteInput($validated, $request, $gym, $mediaLibrary, $imageCatalog);

        $nextWebsiteSettings = array_replace_recursive(
            $this->defaultWebsiteSettings($templateRegistry),
            $currentWebsiteSettings,
            $normalizedInput,
        );

        if (array_key_exists('content', $normalizedInput)) {
            $nextWebsiteSettings['content'] = $normalizedInput['content'];
        }

        if (array_key_exists('custom_sections', $normalizedInput)) {
            $nextWebsiteSettings['custom_sections'] = $normalizedInput['custom_sections'];
        }

        if (array_key_exists('page_overrides', $normalizedInput)) {
            $nextWebsiteSettings['page_overrides'] = $normalizedInput['page_overrides'];
        }

        // "Use default" on an image slot arrives as source 'default'. The merge
        // above keeps whatever a slot had before, so without this the old photo
        // stayed on the public site and an owner could not take one down.
        foreach ((array) data_get($validated, 'media.assignments', []) as $slotId => $assignment) {
            $source = is_array($assignment) ? trim((string) ($assignment['source'] ?? '')) : '';

            if (($source === '' || $source === 'default') && is_array($nextWebsiteSettings['media']['assignments'] ?? null)) {
                unset($nextWebsiteSettings['media']['assignments'][(string) $slotId]);
            }
        }

        data_set($settings, 'website', $nextWebsiteSettings);

        $gym->settings = $settings;
        $gym->save();

        if ($request->input('ui.return') === 'classic') {
            return redirect()
                ->route('settings.website.classic')
                ->with('success', 'Website settings updated successfully.');
        }

        $redirectParameters = [];
        $requestedSection = $request->input('ui.section');
        if (is_string($requestedSection) && in_array($requestedSection, ['content', 'editor', 'media', 'pages', 'publish', 'overview'], true)) {
            $redirectParameters['section'] = $requestedSection;
        }

        $requestedContentPage = $request->input('ui.content_page');
        if (is_string($requestedContentPage) && in_array($requestedContentPage, ['home', 'facilities', 'classes', 'memberships', 'contact'], true)) {
            $redirectParameters['content_page'] = $requestedContentPage;
        }

        $requestedMediaPage = $request->input('ui.media_page');
        if (is_string($requestedMediaPage) && in_array($requestedMediaPage, ['home', 'facilities', 'classes', 'memberships', 'contact'], true)) {
            $redirectParameters['media_page'] = $requestedMediaPage;
        }

        return redirect()
            ->route('settings.website', $redirectParameters)
            ->with('success', 'Website settings updated successfully.');
    }

    /**
     * Update gym settings.
     */
    public function updateGym(Request $request): RedirectResponse|JsonResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
            'website' => ['nullable', 'url', 'max:255'],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'postcode' => ['required', 'string', 'max:20'],
            // `gyms.country` holds the two-letter code.
            'country' => ['required', 'string', 'size:2', 'alpha'],
            // Real time zones and currency codes only. 'size:3' let a made-up
            // code such as "ZZZ" reach price formatting. The value the gym
            // already has still passes, so an older odd value never forces
            // the owner to change currency just to save an address.
            'timezone' => array_values(array_filter([
                'required',
                'string',
                $request->input('timezone') === $gym->timezone ? null : 'timezone',
            ])),
            'currency' => [
                'required',
                'string',
                'size:3',
                Rule::in(array_values(array_unique(array_filter([
                    ...GymGeneralOptions::currencyCodes(),
                    (string) $gym->currency,
                ])))),
            ],
            'locale' => ['required', 'string', Rule::in($this->supportedLocales())],
            'opening_hours' => ['nullable', 'array'],
            'opening_hours.*.open' => ['nullable', 'date_format:H:i'],
            'opening_hours.*.close' => ['nullable', 'date_format:H:i'],
            'opening_hours.*.closed' => ['nullable', 'boolean'],
            'open_24_hours' => ['nullable', 'boolean'],
            'social' => ['nullable', 'array'],
            'social.*' => ['nullable', 'string', 'max:255'],
            'preferences' => ['nullable', 'array'],
            'preferences.date_format' => ['nullable', 'string', Rule::in(array_keys(GymGeneralOptions::DATE_FORMATS))],
            'preferences.time_format' => ['nullable', 'string', Rule::in(GymGeneralOptions::TIME_FORMATS)],
            'preferences.week_starts_on' => ['nullable', 'string', Rule::in(GymGeneralOptions::WEEK_STARTS)],
            'member_ids' => ['nullable', 'array'],
            'member_ids.auto_generate' => ['nullable', 'boolean'],
            'member_ids.prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9_-]*$/'],
            'member_ids.next_number' => ['nullable', 'integer', 'min:1', 'max:99999999'],
            'logo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_logo' => ['nullable', 'boolean'],
            'logo_light' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_logo_light' => ['nullable', 'boolean'],
        ], [
            'member_ids.prefix.regex' => 'The member ID prefix can only use letters, numbers, dashes and underscores.',
        ]);

        // The main logo is the dark one, shown on light backgrounds; the light
        // one is for dark backgrounds such as the Strength website header.
        $logoStored = $this->replaceGymLogo($gym, 'logo_path', $request->file('logo'), (bool) ($validated['remove_logo'] ?? false), 'dark');
        $logoStored = $this->replaceGymLogo($gym, 'logo_light_path', $request->file('logo_light'), (bool) ($validated['remove_logo_light'] ?? false), 'light') || $logoStored;

        unset($validated['logo'], $validated['remove_logo'], $validated['logo_light'], $validated['remove_logo_light']);

        $validated['country'] = strtoupper($validated['country']);

        $gym->settings = $this->mergeGeneralSettings($gym, $request, $validated);

        unset(
            $validated['open_24_hours'],
            $validated['social'],
            $validated['preferences'],
            $validated['member_ids'],
        );

        $gym->fill($validated);

        // A new logo whose name matches the old one is written over the same
        // path, so logo_path does not change and nothing else would notice.
        // Bump updated_at so public logo links get a new ?v= past the cache,
        // and put the new logo on the card readers' idle screens.
        $logoFileReplacedInPlace = $logoStored && ! $gym->isDirty(['logo_path', 'logo_light_path']);
        if ($logoFileReplacedInPlace) {
            $gym->updated_at = $gym->freshTimestamp();
        }

        $gym->save();

        if ($logoFileReplacedInPlace) {
            StripeTerminalSplashScreenService::applyLogoLater($gym);
        }

        $timezoneChanged = $gym->wasChanged('timezone');

        if ($timezoneChanged) {
            // Apply the new timezone immediately for this request lifecycle.
            TenantContext::applyGymTimezone($gym->timezone);
        }

        // Timezone changes affect many "today/this week" dashboard/reporting aggregates.
        // Clear related caches immediately so UI + API responses reflect the new timezone.
        if ($timezoneChanged) {
            // Only this gym's reporting keys: a whole-store flush on a file or
            // database cache also wiped every rate-limit counter (PIN lockouts,
            // login throttles) and pending signup codes, for every gym.
            \App\Support\GymReportingCache::forgetForGym((int) $gym->id, ['reporting', 'dashboard']);
        }

        $message = 'Gym settings updated successfully.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'settings' => app(GymGeneralSettingsPayload::class)->build($request->user(), $gym->fresh()),
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Remove and/or store one of the gym's logos. An upload keeps its own name
     * with the variant added ("Flex Logo.png" becomes "flex-logo-dark.png"),
     * and the file it replaces is deleted so an old logo is never left behind.
     * Returns true when a new file was stored.
     */
    private function replaceGymLogo(Gym $gym, string $column, ?UploadedFile $file, bool $remove, string $variant): bool
    {
        $disk = Storage::disk('local');
        $current = is_string($gym->{$column}) ? $gym->{$column} : '';

        if ($remove && $current !== '') {
            $disk->delete($current);
            $gym->{$column} = null;
            $current = '';
        }

        if (! $file) {
            return false;
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $extension = (string) $file->extension();
        }

        // Drop a variant suffix the owner already typed, so "logo-dark.png"
        // is stored once as "logo-dark.png", not "logo-dark-dark.png".
        $name = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        $name = (string) preg_replace('/-(dark|light)$/', '', $name);
        $fileName = ($name !== '' ? $name : 'logo')."-{$variant}.{$extension}";
        $newPath = "gyms/{$gym->id}/{$fileName}";

        if ($current !== '' && $current !== $newPath) {
            $disk->delete($current);
        }

        $disk->putFileAs("gyms/{$gym->id}", $file, $fileName);
        $gym->{$column} = $newPath;

        return true;
    }

    /**
     * Fold the General Settings preferences into the gym's settings blob.
     *
     * Only the groups the request actually carries are touched, so a partial
     * update (the logo form, an API caller) cannot wipe the rest.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function mergeGeneralSettings(Gym $gym, Request $request, array $validated): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $general = GymGeneralSettingsPayload::general($gym);

        if ($request->has('open_24_hours')) {
            $general['open_24_hours'] = $request->boolean('open_24_hours');
        }

        if ($request->has('social')) {
            foreach (GymGeneralOptions::SOCIAL_NETWORKS as $network) {
                $general['social'][$network] = trim((string) data_get($validated, "social.{$network}", ''));
            }
        }

        if ($request->has('preferences')) {
            foreach (['date_format', 'time_format', 'week_starts_on'] as $key) {
                $value = trim((string) data_get($validated, "preferences.{$key}", ''));

                if ($value !== '') {
                    $general['preferences'][$key] = $value;
                }
            }
        }

        if ($request->has('member_ids')) {
            $general['member_ids'] = [
                'auto_generate' => $request->boolean('member_ids.auto_generate'),
                'prefix' => strtoupper(trim((string) data_get($validated, 'member_ids.prefix', ''))),
                'next_number' => max(1, (int) data_get($validated, 'member_ids.next_number', $general['member_ids']['next_number'])),
            ];
        }

        data_set($settings, 'general', $general);

        return $settings;
    }

    /**
     * @return array<int, string>
     */
    private function supportedLocales(): array
    {
        $supported = config('localization.supported_locales', ['en']);

        if (! is_array($supported)) {
            return ['en'];
        }

        return array_values(array_filter($supported, fn (mixed $locale): bool => is_string($locale) && trim($locale) !== ''));
    }

    /**
     * @return array<string, string>
     */
    private function localeOptions(): array
    {
        $labels = config('localization.locale_labels', []);
        if (! is_array($labels)) {
            $labels = [];
        }

        $options = [];

        foreach ($this->supportedLocales() as $locale) {
            $options[$locale] = is_string($labels[$locale] ?? null) && trim((string) $labels[$locale]) !== ''
                ? (string) $labels[$locale]
                : $locale;
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizedWebsiteSettings(Gym $gym, WebsiteTemplateRegistry $templateRegistry): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $websiteSettings = is_array(data_get($settings, 'website')) ? data_get($settings, 'website') : [];
        $normalized = array_replace_recursive(
            $this->defaultWebsiteSettings($templateRegistry),
            $websiteSettings,
        );

        $content = data_get($normalized, 'content');

        if (is_array($content)) {
            data_set(
                $normalized,
                'content',
                app(WebsiteLegacyCopyNormalizer::class)->normalize($content)
            );
        }

        data_set(
            $normalized,
            'custom_sections',
            $this->normalizeCustomSections((array) data_get($normalized, 'custom_sections', []))
        );

        data_set(
            $normalized,
            'page_overrides',
            $this->normalizePageOverrides((array) data_get($normalized, 'page_overrides', []))
        );

        return $normalized;
    }

    private function integerBetween(mixed $value, int $fallback, int $minimum, int $maximum): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        if ($integer === false) {
            $integer = $fallback;
        }

        return min(max((int) $integer, $minimum), $maximum);
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultWebsiteSettings(WebsiteTemplateRegistry $templateRegistry): array
    {
        return [
            'status' => 'draft',
            'template_key' => $templateRegistry->default()['key'],
            'pages' => [
                'home' => ['enabled' => true],
                'facilities' => ['enabled' => true],
                'classes' => ['enabled' => true],
                'memberships' => ['enabled' => true],
                'contact' => ['enabled' => true],
            ],
            'overrides' => [
                'hero' => [
                    'heading' => '',
                    'subheading' => '',
                    'cta_label' => '',
                ],
            ],
            'brand' => [
                'primary' => '',
                'secondary' => '',
                'accent' => '',
            ],
            'logo' => [
                'strength' => [
                    'width' => 44,
                    'height' => 44,
                ],
            ],
            'content' => [
                'home' => [
                    'hero' => [
                        'heading' => '',
                        'subheading' => '',
                        'cta_label' => '',
                    ],
                ],
                'classes' => [
                    'hero' => [
                        'heading' => '',
                        'subheading' => '',
                    ],
                ],
                'facilities' => [
                    'hero' => [
                        'heading' => '',
                        'subheading' => '',
                    ],
                ],
                'memberships' => [
                    'hero' => [
                        'heading' => '',
                        'subheading' => '',
                    ],
                ],
                'contact' => [
                    'hero' => [
                        'heading' => '',
                        'subheading' => '',
                    ],
                ],
            ],
            'custom_sections' => $this->defaultCustomSections(),
            'page_overrides' => $this->defaultPageOverrides(),
            'images' => [
                'home' => ['hero' => ['path' => '', 'url' => '']],
                'facilities' => ['hero' => ['path' => '', 'url' => '']],
                'classes' => ['hero' => ['path' => '', 'url' => '']],
                'memberships' => ['hero' => ['path' => '', 'url' => '']],
                'contact' => ['hero' => ['path' => '', 'url' => '']],
            ],
            'media' => [
                'library' => [],
                'assignments' => [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function normalizeWebsiteInput(
        array $validated,
        UpdateWebsiteSettingsRequest $request,
        Gym $gym,
        WebsiteMediaLibrary $mediaLibrary,
        WebsiteImageCatalog $imageCatalog,
    ): array {
        $pages = [];

        foreach (['home', 'facilities', 'classes', 'memberships', 'contact'] as $page) {
            $pages[$page] = [
                'enabled' => (bool) data_get($validated, "pages.{$page}.enabled", false),
            ];
        }

        $content = $this->mergeWebsiteContent(
            (array) data_get($gym->settings, 'website.content', []),
            $this->normalizeWebsiteContent((array) data_get($validated, 'content', [])),
        );
        $content = app(WebsiteLegacyCopyNormalizer::class)->normalize($content);
        $customSections = null;

        if (array_key_exists('custom_sections', $validated)) {
            $customSections = $this->normalizeCustomSections((array) data_get($validated, 'custom_sections', []));
        }

        $pageOverrides = null;

        if (array_key_exists('page_overrides', $validated)) {
            $pageOverrides = $this->normalizePageOverrides((array) data_get($validated, 'page_overrides', []));
        }

        $images = [];

        foreach ((array) data_get($validated, 'media.clear_legacy_slots', []) as $slotId) {
            $slotId = (string) $slotId;

            if (! str_ends_with($slotId, '.hero.primary')) {
                continue;
            }

            $page = strstr($slotId, '.hero.primary', true);

            if (! is_string($page) || $page === '') {
                continue;
            }

            $images[$page] = [
                'hero' => [
                    'path' => '',
                    'url' => '',
                ],
            ];
        }

        foreach (['home', 'facilities', 'classes', 'memberships', 'contact'] as $page) {
            $upload = $request->file("images.{$page}.hero");

            if ($upload === null) {
                continue;
            }

            // The extension decides the Content-Type the public disk serves.
            // Take it from the image's contents (already checked against
            // jpg/png/webp) and never from the uploaded name, or a real image
            // named x.html would be served as a page that runs script.
            $extension = strtolower((string) $upload->guessExtension());
            if (! in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                continue;
            }

            $filename = "{$page}-hero.{$extension}";
            $path = $upload->storeAs("website/{$gym->id}", $filename, 'public');

            $images[$page] = [
                'hero' => [
                    'path' => $path,
                    'url' => Storage::disk('public')->url($path),
                ],
            ];
        }

        $promotionResult = $mediaLibrary->promoteStagedUploadsResult(
            $gym,
            array_values(array_filter(
                array_map('strval', (array) data_get($validated, 'media.promote_tokens', [])),
                static fn (string $token): bool => $token !== ''
            ))
        );

        $normalized = [
            'status' => (string) data_get($validated, 'status', 'draft'),
            'template_key' => (string) data_get($validated, 'template_key', 'strength'),
            'pages' => $pages,
            'brand' => [
                'primary' => trim((string) data_get($validated, 'brand.primary', '')),
                'secondary' => trim((string) data_get($validated, 'brand.secondary', '')),
                'accent' => trim((string) data_get($validated, 'brand.accent', '')),
            ],
            'logo' => [
                'strength' => [
                    'width' => $this->integerBetween(
                        data_get($validated, 'logo.strength.width', data_get($gym->settings, 'website.logo.strength.width', 44)),
                        44,
                        24,
                        180,
                    ),
                    'height' => $this->integerBetween(
                        data_get($validated, 'logo.strength.height', data_get($gym->settings, 'website.logo.strength.height', 44)),
                        44,
                        24,
                        150,
                    ),
                ],
            ],
            'content' => $content,
            'images' => $images,
            'media' => [
                'library' => $promotionResult['library'],
                'assignments' => $this->normalizeMediaAssignments(
                    (array) data_get($validated, 'media.assignments', []),
                    $promotionResult['library'],
                    $promotionResult['promoted'],
                    $imageCatalog,
                ),
            ],
        ];

        // Only the Classic page has the hero heading, subheading and button
        // fields. Write the ones this form sent, so a save from the main editor
        // keeps them instead of blanking them to the template's own copy.
        foreach (['heading', 'subheading', 'cta_label'] as $field) {
            if (Arr::has($validated, "overrides.hero.{$field}")) {
                $normalized['overrides']['hero'][$field] = trim((string) data_get($validated, "overrides.hero.{$field}", ''));
            }
        }

        if ($customSections !== null) {
            $normalized['custom_sections'] = $customSections;
        }

        if ($pageOverrides !== null) {
            $normalized['page_overrides'] = $pageOverrides;
        }

        return $normalized;
    }

    /**
     * @return array<string, array{enabled: bool, html: string}>
     */
    private function defaultPageOverrides(): array
    {
        $overrides = [];

        foreach (['home', 'facilities', 'classes', 'memberships', 'contact'] as $page) {
            $overrides[$page] = [
                'enabled' => false,
                'html' => '',
            ];
        }

        return $overrides;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, array{enabled: bool, html: string}>
     */
    private function normalizePageOverrides(array $overrides): array
    {
        $sanitizer = app(WebsiteFullPageHtmlSanitizer::class);
        $normalized = $this->defaultPageOverrides();

        foreach (array_keys($normalized) as $page) {
            $submitted = $overrides[$page] ?? [];

            if (! is_array($submitted)) {
                continue;
            }

            if ((bool) ($submitted['restore'] ?? false) || ! (bool) ($submitted['enabled'] ?? false)) {
                continue;
            }

            $html = $sanitizer->sanitize((string) ($submitted['html'] ?? ''));

            $normalized[$page] = [
                'enabled' => $html !== '',
                'html' => $html,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $websiteSettings
     * @return array<string, string>
     */
    private function pageEditorSources(
        Gym $gym,
        array $websiteSettings,
        WebsiteTemplateRegistry $templateRegistry,
        WebsiteViewModelBuilder $viewModelBuilder,
    ): array {
        $template = $templateRegistry->resolve((string) data_get($websiteSettings, 'template_key'));
        $website = $viewModelBuilder->build($gym, $template);
        $sources = [];

        foreach (['home', 'facilities', 'classes', 'memberships', 'contact'] as $page) {
            $storedHtml = trim((string) data_get($websiteSettings, "page_overrides.{$page}.html", ''));

            if ($storedHtml !== '') {
                $sources[$page] = app(WebsiteFullPageOverrideRenderer::class)->refreshTemplateStylesheet($storedHtml);

                continue;
            }

            $sources[$page] = $this->renderTemplatePage($gym, $template, $website, $page);
        }

        return $sources;
    }

    /**
     * The template's HTML for one page, as the editor starts from it. The owner
     * can save this as the page every visitor gets, so it is rendered as a
     * visitor would see it: without the owner's flashed notice, errors or form
     * input (for example "Website settings updated successfully." after a
     * save). The settings page around the editor still needs those for its
     * own banner and fields, so they are put back afterwards.
     *
     * @param  array<string, mixed>  $template
     */
    private function renderTemplatePage(Gym $gym, array $template, mixed $website, string $page): string
    {
        $session = request()->hasSession() ? request()->session() : null;
        $stashed = [];

        if ($session !== null) {
            foreach (['_old_input', 'errors', 'success', 'error'] as $key) {
                if ($session->exists($key)) {
                    $stashed[$key] = $session->get($key);
                }
            }

            $session->forget(array_keys($stashed));
        }

        $sharedErrors = view()->shared('errors');
        view()->share('errors', new ViewErrorBag);

        try {
            return view((string) data_get($template, "views.{$page}", 'tenant.templates.home'), [
                'gym' => $gym,
                'template' => $template,
                'website' => $website,
                'currentPage' => $page,
            ])->render();
        } finally {
            if ($session !== null) {
                foreach ($stashed as $key => $value) {
                    $session->put($key, $value);
                }
            }

            view()->share('errors', $sharedErrors instanceof ViewErrorBag ? $sharedErrors : new ViewErrorBag);
        }
    }

    /**
     * @return array<string, array{enabled: bool, html: string}>
     */
    private function defaultCustomSections(): array
    {
        $sections = [];

        foreach (['home', 'facilities', 'classes', 'memberships', 'contact'] as $page) {
            $sections[$page] = [
                'enabled' => false,
                'html' => '',
            ];
        }

        return $sections;
    }

    /**
     * @param  array<string, mixed>  $sections
     * @return array<string, array{enabled: bool, html: string}>
     */
    private function normalizeCustomSections(array $sections): array
    {
        $sanitizer = app(WebsiteSafeHtmlSanitizer::class);
        $normalized = $this->defaultCustomSections();

        foreach (array_keys($normalized) as $page) {
            $submitted = $sections[$page] ?? [];

            if (! is_array($submitted)) {
                continue;
            }

            $html = $sanitizer->sanitize((string) ($submitted['html'] ?? ''));

            $normalized[$page] = [
                'enabled' => (bool) ($submitted['enabled'] ?? false),
                'html' => $html,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function normalizeWebsiteContent(array $content): array
    {
        $normalized = [];

        foreach ($content as $key => $value) {
            if (! is_string($key) && ! is_int($key)) {
                continue;
            }

            if (is_array($value)) {
                $normalized[$key] = $this->normalizeWebsiteContent($value);

                continue;
            }

            if (is_scalar($value) || $value === null) {
                $normalized[$key] = $value === null ? '' : (string) $value;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string|int, mixed>  $current
     * @param  array<string|int, mixed>  $submitted
     * @return array<string|int, mixed>
     */
    private function mergeWebsiteContent(array $current, array $submitted): array
    {
        foreach ($submitted as $key => $value) {
            if (! is_string($key) && ! is_int($key)) {
                continue;
            }

            if (is_array($value)) {
                $existing = isset($current[$key]) && is_array($current[$key]) ? $current[$key] : [];
                $merged = $this->mergeWebsiteContent($existing, $value);

                if ($merged === []) {
                    unset($current[$key]);
                } else {
                    $current[$key] = $merged;
                }

                continue;
            }

            if (! is_scalar($value) && $value !== null) {
                continue;
            }

            $stringValue = $value === null ? '' : (string) $value;

            if ($stringValue === '') {
                unset($current[$key]);

                continue;
            }

            $current[$key] = $stringValue;
        }

        return $current;
    }

    /**
     * @param  array<string, mixed>  $websiteSettings
     * @param  array<int, array<string, mixed>>  $templates
     * @return array<string, mixed>
     */
    private function mediaStudioPayload(
        Gym $gym,
        array $websiteSettings,
        array $templates,
        WebsiteImageSlotRegistry $slotRegistry,
        WebsiteImageCatalog $imageCatalog,
        WebsiteMediaLibrary $mediaLibrary,
    ): array {
        $slots = $slotRegistry->all();
        $library = $mediaLibrary->library($gym);
        $stagedAssets = $mediaLibrary->stagedAssets($gym);
        $libraryById = [];
        $stagedByToken = [];

        foreach ($library as $asset) {
            $assetId = trim((string) ($asset['id'] ?? ''));

            if ($assetId === '') {
                continue;
            }

            $libraryById[$assetId] = $asset;
        }

        foreach ($stagedAssets as $asset) {
            $token = trim((string) ($asset['token'] ?? ''));

            if ($token === '') {
                continue;
            }

            $stagedByToken[$token] = $asset;
        }

        return [
            'slots' => $slots,
            'templates' => array_map(
                static fn (array $template): array => [
                    'key' => (string) ($template['key'] ?? ''),
                    'name' => (string) ($template['name'] ?? ''),
                    'preview_image_path' => (string) ($template['preview_image_path'] ?? ''),
                    'headline' => (string) ($template['headline'] ?? ''),
                    'supporting' => (string) ($template['supporting'] ?? ''),
                    'highlights' => array_values((array) ($template['highlights'] ?? [])),
                ],
                $templates,
            ),
            'defaults' => $this->mediaStudioDefaults($templates, $slots, $imageCatalog),
            'assignments' => $this->mediaStudioAssignments(
                $websiteSettings,
                $slots,
                $imageCatalog,
                $libraryById,
            ),
            'library' => array_values($libraryById),
            'staged' => array_values($stagedByToken),
            'endpoints' => [
                'catalog' => route('settings.website.media.catalog'),
                'library' => route('settings.website.media.library'),
                'stage' => route('settings.website.media.stage'),
                'destroy' => route('settings.website.media.stage.destroy', ['token' => '__TOKEN__']),
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $templates
     * @param  array<int, array<string, mixed>>  $slots
     * @return array<string, array<string, array<string, string|null>>>
     */
    private function mediaStudioDefaults(
        array $templates,
        array $slots,
        WebsiteImageCatalog $imageCatalog,
    ): array {
        $defaults = [];

        foreach ($templates as $template) {
            $templateKey = (string) ($template['key'] ?? '');

            if ($templateKey === '') {
                continue;
            }

            foreach ($slots as $slot) {
                $slotId = (string) ($slot['id'] ?? '');

                if ($slotId === '') {
                    continue;
                }

                $defaults[$templateKey][$slotId] = $this->mediaStudioDefaultPreview($slotId, $template, $imageCatalog);
            }
        }

        return $defaults;
    }

    /**
     * @param  array<string, mixed>  $template
     * @return array<string, string|null>
     */
    private function mediaStudioDefaultPreview(
        string $slotId,
        array $template,
        WebsiteImageCatalog $imageCatalog,
    ): array {
        $asset = $imageCatalog->defaultForSlot($slotId, (string) ($template['key'] ?? ''));
        $previewUrl = is_array($asset) ? (string) ($asset['local_path'] ?? '') : '';

        if ($previewUrl === '' && str_ends_with($slotId, '.hero.primary')) {
            $previewUrl = (string) ($template['hero_image_path'] ?? $template['preview_image_path'] ?? '');
        }

        return [
            'source' => 'default',
            'asset_id' => is_array($asset) ? (string) ($asset['id'] ?? '') : null,
            'preview_url' => $previewUrl,
            'label' => is_array($asset) ? (string) ($asset['alt'] ?? 'Template default') : 'Template default',
        ];
    }

    /**
     * @param  array<string, mixed>  $websiteSettings
     * @param  array<int, array<string, mixed>>  $slots
     * @param  array<string, array<string, mixed>>  $libraryById
     * @return array<string, array<string, string>>
     */
    private function mediaStudioAssignments(
        array $websiteSettings,
        array $slots,
        WebsiteImageCatalog $imageCatalog,
        array $libraryById,
    ): array {
        $assignments = [];
        $persistedAssignments = data_get($websiteSettings, 'media.assignments', []);

        if (! is_array($persistedAssignments)) {
            $persistedAssignments = [];
        }

        foreach ($slots as $slot) {
            $slotId = (string) ($slot['id'] ?? '');

            if ($slotId === '') {
                continue;
            }

            $persisted = $persistedAssignments[$slotId] ?? null;

            if (is_array($persisted)) {
                $source = trim((string) ($persisted['source'] ?? ''));
                $assetId = trim((string) ($persisted['asset_id'] ?? ''));

                if ($source === 'catalog' && $assetId !== '') {
                    $asset = $imageCatalog->find($assetId);

                    if (is_array($asset)) {
                        $assignments[$slotId] = [
                            'source' => 'catalog',
                            'asset_id' => $assetId,
                            'preview_url' => (string) ($asset['local_path'] ?? ''),
                            'label' => (string) ($asset['alt'] ?? $asset['original_name'] ?? $assetId),
                        ];

                        continue;
                    }
                }

                if ($source === 'library' && $assetId !== '') {
                    $asset = $libraryById[$assetId] ?? null;

                    if (is_array($asset)) {
                        $assignments[$slotId] = [
                            'source' => 'library',
                            'asset_id' => $assetId,
                            'preview_url' => trim((string) ($asset['preview_url'] ?? '')) !== ''
                                ? trim((string) ($asset['preview_url'] ?? ''))
                                : Storage::disk('public')->url((string) ($asset['path'] ?? '')),
                            'label' => (string) ($asset['original_name'] ?? $assetId),
                        ];

                        continue;
                    }
                }
            }

            if (! str_ends_with($slotId, '.hero.primary')) {
                continue;
            }

            $page = strstr($slotId, '.hero.primary', true);

            if (! is_string($page) || $page === '') {
                continue;
            }

            $legacyUrl = trim((string) data_get($websiteSettings, "images.{$page}.hero.url", ''));

            if ($legacyUrl !== '') {
                $assignments[$slotId] = [
                    'source' => 'legacy',
                    'asset_id' => '',
                    'preview_url' => $legacyUrl,
                    'label' => 'Current upload',
                ];
            }
        }

        return $assignments;
    }

    /**
     * @param  array<string, mixed>  $assignments
     * @param  array<int, array<string, mixed>>  $library
     * @param  array<string, array<string, mixed>>  $promotedAssets
     * @return array<string, array<string, string>>
     */
    private function normalizeMediaAssignments(
        array $assignments,
        array $library,
        array $promotedAssets,
        WebsiteImageCatalog $imageCatalog,
    ): array {
        $libraryById = [];

        foreach ($library as $asset) {
            $assetId = trim((string) ($asset['id'] ?? ''));

            if ($assetId === '') {
                continue;
            }

            $libraryById[$assetId] = $asset;
        }

        $normalized = [];

        foreach ($assignments as $slotId => $assignment) {
            if (! is_array($assignment)) {
                continue;
            }

            $source = trim((string) ($assignment['source'] ?? 'default'));

            if ($source === '' || $source === 'default') {
                continue;
            }

            if ($source === 'catalog') {
                $assetId = trim((string) ($assignment['asset_id'] ?? ''));

                if ($assetId !== '' && $imageCatalog->find($assetId) !== null) {
                    $normalized[(string) $slotId] = [
                        'source' => 'catalog',
                        'asset_id' => $assetId,
                    ];
                }

                continue;
            }

            if ($source === 'library') {
                $assetId = trim((string) ($assignment['asset_id'] ?? ''));

                if ($assetId !== '' && array_key_exists($assetId, $libraryById)) {
                    $normalized[(string) $slotId] = [
                        'source' => 'library',
                        'asset_id' => $assetId,
                    ];
                }

                continue;
            }

            if ($source === 'staged') {
                $token = trim((string) ($assignment['token'] ?? ''));
                $assetId = trim((string) data_get($promotedAssets, "{$token}.id", ''));

                if ($assetId !== '') {
                    $normalized[(string) $slotId] = [
                        'source' => 'library',
                        'asset_id' => $assetId,
                    ];
                }
            }
        }

        return $normalized;
    }

    /**
     * Display billing settings.
     */
    public function billing(
        Request $request,
        GymPackageCatalogService $packageCatalog,
        StripeBillingConfigService $stripeBillingConfig,
        PackageAddonConfigService $packageAddonConfig,
        PackageAddonBillingService $packageAddonBilling,
        SignupSubscriptionProvisioningService $signupSubscriptionProvisioning,
        StripeSubscriptionPackageSyncService $subscriptionPackageSync,
        GymEmailLimitService $emailLimitService,
        StripeSubscriptionLinkResetService $stripeLinkReset,
    ): View {
        $gym = Gym::findOrFail($request->user()->gym_id);
        $stripeConfig = $stripeBillingConfig->resolveConfig();
        $platformBillingEnabled = (bool) ($stripeConfig['billing_enabled'] && $stripeConfig['secret'] !== '');

        // Drop the stored Stripe link when Stripe says it can no longer be billed, so the
        // gym can pick a plan again instead of being stuck on a subscription that is gone.
        if ($platformBillingEnabled) {
            $linkReset = $stripeLinkReset->resetIfUnusable($gym, $stripeConfig);

            if ($linkReset['reset']) {
                $gym = $linkReset['gym'];

                session()->flash(
                    'error',
                    'Your previous subscription is no longer active in Stripe, so your billing link has been reset. Choose a plan below to subscribe again.'
                );
            }
        }

        // Get billing-related data
        $subscriptionStatus = $gym->subscription_status ?? 'none';

        // Self-heal stale local cancelling state by checking Stripe directly.
        // This prevents the UI from showing deferred/cancelling messaging when the
        // subscription was actually resumed/overwritten during an upgrade.
        if (
            $subscriptionStatus === 'cancelling'
            && $platformBillingEnabled
            && ! empty($gym->stripe_subscription_id)
            && ! empty($stripeConfig['secret'])
        ) {
            try {
                Stripe::setApiKey((string) $stripeConfig['secret']);
                $stripeSubscription = StripeSubscription::retrieve((string) $gym->stripe_subscription_id);
                $cancelAtPeriodEnd = (bool) ($stripeSubscription->cancel_at_period_end ?? false);

                if (! $cancelAtPeriodEnd) {
                    $resolvedStatus = match ((string) ($stripeSubscription->status ?? 'active')) {
                        'active' => 'active',
                        'trialing' => 'trial',
                        'past_due' => 'past_due',
                        default => 'active',
                    };

                    $updates = [
                        'subscription_status' => $resolvedStatus,
                    ];

                    $periodEndsAt = \App\Support\Payments\StripeSubscriptionPeriod::currentPeriodEndsAt($stripeSubscription);
                    if ($periodEndsAt !== null) {
                        $updates['subscription_ends_at'] = $periodEndsAt;
                    }

                    if ($resolvedStatus !== 'trial') {
                        $updates['trial_ends_at'] = null;
                    }

                    $gym->update($updates);
                    $gym = $gym->fresh();
                    $subscriptionStatus = $gym->subscription_status ?? $resolvedStatus;
                }
            } catch (\Throwable $e) {
                \Log::warning('Unable to reconcile stale cancelling status on billing page', [
                    'gym_id' => $gym->id,
                    'subscription_id' => $gym->stripe_subscription_id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $trialExpired = in_array($subscriptionStatus, ['trial', 'active_trial'], true)
            && $gym->trial_ends_at
            && $gym->trial_ends_at->isPast();
        $billingHistory = [];
        $paymentMethodSummary = null;
        $availablePackages = collect();

        $currentPackage = $gym->effectiveGymPackage();
        $effectivePackageId = $gym->gymNetwork?->gym_package_id ?? $gym->gym_package_id;

        try {
            $availablePackages = $packageCatalog->publicPackages()
                ->sortBy(fn ($package) => (float) ($package->price ?? 0))
                ->values();

            if (
                $platformBillingEnabled
                && ! empty($gym->stripe_subscription_id)
                && ! empty($stripeConfig['secret'])
            ) {
                try {
                    Stripe::setApiKey((string) $stripeConfig['secret']);
                    $stripeSubscription = StripeSubscription::retrieve((string) $gym->stripe_subscription_id, [
                        'expand' => ['items'],
                    ]);
                    $syncedPackage = $subscriptionPackageSync->syncGymPackageFromSubscription(
                        $gym,
                        $stripeSubscription,
                        $availablePackages
                    );

                    if ($syncedPackage instanceof GymPackage) {
                        $gym = $gym->fresh() ?? $gym;
                        $currentPackage = $gym->effectiveGymPackage() ?? $syncedPackage;
                        $effectivePackageId = $gym->gymNetwork?->gym_package_id ?? $gym->gym_package_id;
                    }
                } catch (\Throwable $e) {
                    \Log::warning('Unable to reconcile package assignment from Stripe subscription on billing page', [
                        'gym_id' => $gym->id,
                        'subscription_id' => $gym->stripe_subscription_id,
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            if ($trialExpired && strtolower((string) ($currentPackage->code ?? '')) === 'trial') {
                $currentPackage = null;
            }

            if (! $currentPackage && in_array($subscriptionStatus, ['trial', 'active_trial'], true) && ! $trialExpired) {
                $currentPackage = $availablePackages->first(
                    fn ($package) => strtolower((string) ($package->code ?? '')) === 'trial'
                );
            }

            if (! $currentPackage && $effectivePackageId) {
                $resolvedPackage = $packageCatalog->findPackageById((int) $effectivePackageId);
                $resolvedIsTrial = strtolower((string) ($resolvedPackage->code ?? '')) === 'trial';

                if (! ($trialExpired && in_array($subscriptionStatus, ['trial', 'active_trial'], true) && $resolvedIsTrial)) {
                    $currentPackage = $resolvedPackage;
                }
            }

            if (
                empty($gym->stripe_subscription_id)
                && $platformBillingEnabled
                && ! $gym->isBillingSkipped()
                && $gym->paidSignupTrialEndsAt()?->isFuture()
            ) {
                $provisioning = $signupSubscriptionProvisioning->ensureForPaidSignup(
                    gym: $gym,
                    owner: $request->user(),
                    package: $currentPackage,
                );

                if ($provisioning['success'] ?? false) {
                    $gym = $gym->fresh();
                    $subscriptionStatus = $gym->subscription_status ?? $subscriptionStatus;
                    $trialExpired = in_array($subscriptionStatus, ['trial', 'active_trial'], true)
                        && $gym->trial_ends_at
                        && $gym->trial_ends_at->isPast();
                } else {
                    \Log::warning('Unable to self-heal missing signup subscription on billing page', [
                        'gym_id' => $gym->id,
                        'message' => (string) ($provisioning['message'] ?? 'unknown error'),
                        'error' => (string) ($provisioning['error'] ?? ''),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            \Log::error('Package catalog lookup failed on billing settings page', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);

            session()->flash('error', 'Unable to load packages from Gyms Software right now. Please try again shortly.');
        }

        if ($platformBillingEnabled && ! empty($stripeConfig['secret']) && ! empty($gym->stripe_customer_id)) {
            try {
                Stripe::setApiKey((string) $stripeConfig['secret']);

                $customer = StripeCustomer::retrieve((string) $gym->stripe_customer_id);
                $defaultPaymentMethodId = (string) data_get($customer, 'invoice_settings.default_payment_method', '');
                if ($defaultPaymentMethodId === '') {
                    $defaultPaymentMethodId = trim((string) (
                        $request->user()?->stripe_payment_method_id
                        ?: data_get($gym->settings, 'onboarding.initial_payment.payment_method_id', '')
                    ));
                }

                if ($defaultPaymentMethodId !== '') {
                    $paymentMethod = StripePaymentMethod::retrieve($defaultPaymentMethodId);
                    if ((string) ($paymentMethod->type ?? '') === 'card') {
                        $paymentMethodSummary = [
                            'brand' => strtoupper((string) data_get($paymentMethod, 'card.brand', 'CARD')),
                            'last4' => (string) data_get($paymentMethod, 'card.last4', '••••'),
                            'exp_month' => (string) data_get($paymentMethod, 'card.exp_month', ''),
                            'exp_year' => (string) data_get($paymentMethod, 'card.exp_year', ''),
                        ];
                    }
                }

                $invoices = StripeInvoice::all([
                    'customer' => (string) $gym->stripe_customer_id,
                    'limit' => 10,
                ]);

                $billingHistory = collect($invoices->data ?? [])
                    ->map(function ($invoice) {
                        $amountRaw = is_numeric($invoice->amount_paid ?? null)
                            ? (float) $invoice->amount_paid
                            : (float) ($invoice->amount_due ?? 0);

                        return [
                            'date' => \Carbon\Carbon::createFromTimestamp((int) ($invoice->created ?? time()), date_default_timezone_get()),
                            'description' => (string) ($invoice->description ?: ('Invoice #'.((string) ($invoice->number ?? '')))),
                            'amount' => round($amountRaw / 100, 2),
                            'currency' => strtoupper((string) ($invoice->currency ?? 'GBP')),
                            'status' => (string) ($invoice->status ?? 'open'),
                            'stripe_invoice_id' => (string) ($invoice->id ?? ''),
                            'pdf_url' => (string) ($invoice->invoice_pdf ?? ($invoice->hosted_invoice_url ?? '')),
                        ];
                    })
                    ->values()
                    ->all();
            } catch (\Throwable $e) {
                \Log::warning('Unable to load Stripe payment method/invoices for billing page', [
                    'gym_id' => $gym->id,
                    'customer_id' => $gym->stripe_customer_id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $billingHistory = $this->withSignupInitialPaymentInvoice($gym, $billingHistory);
        $this->reconcileActiveSignupPackageAddons($gym, $packageAddonBilling);
        $gym = $gym->fresh() ?? $gym;
        $effectivePackage = $gym->effectiveGymPackage();
        // A plan that has ended is not the gym's current plan, though its
        // settings can still name the package. Shown as "Current Plan" it has
        // no button, so the gym could not buy back the plan it had.
        $planEnded = $effectivePackage
            && empty($gym->stripe_subscription_id)
            && ! $gym->hasCurrentPlan();
        $currentPackage = $planEnded ? null : ($effectivePackage ?? $currentPackage);
        // Packages and add-ons are priced in the currency this gym is billed in.
        // Catalogue-aware, like the signup picker and the public pricing pages:
        // a gym that has not paid yet must not be quoted in a currency the
        // catalogue is not priced in, or the page reads "£149/month" on the
        // plan cards and "$0.99" on the trial button.
        $billingCurrency = app(BillingCurrencyResolver::class)->resolveForCatalogue($request, $gym, $availablePackages);
        $billingCurrencySymbol = PlatformCurrency::symbol($billingCurrency);
        $availablePackages = $availablePackages
            ->sortBy(fn ($package) => $package instanceof GymPackage ? $package->priceAmountFor($billingCurrency) : 0)
            ->values();
        // The gym's own plan is quoted on the period the gym is billed on, so
        // a yearly gym sees its yearly price next to its yearly add-on amounts.
        $gymBillingPeriod = $packageAddonBilling->gymBillingPeriod($gym);
        $currentPlanDetails = $this->buildCurrentPlanDetails($currentPackage, $billingCurrency, $gymBillingPeriod);
        $availablePlanDetailsById = $availablePackages
            ->filter(fn ($package) => $package instanceof GymPackage)
            ->mapWithKeys(fn (GymPackage $package) => [(string) $package->id => $this->buildCurrentPlanDetails(
                $package,
                $billingCurrency,
                $currentPackage && (int) $package->id === (int) $currentPackage->id ? $gymBillingPeriod : null,
            )])
            ->all();
        $usageMetrics = $this->buildBillingUsageMetrics($gym, $currentPackage, $emailLimitService);
        $activePackageAddons = GymPackageAddon::storageReady()
            ? GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->where('status', 'active')
                ->where('quantity', '>', 0)
                ->get()
                ->keyBy('key')
            : collect();
        // The period the gym itself pays on. The package's own billing_period
        // cannot say: a monthly-based package can be bought on its annual price.
        $gymBillingPeriod = $packageAddonBilling->gymBillingPeriod($gym);
        $packageAddonRows = $this->buildPackageAddonRows(
            $currentPackage,
            $activePackageAddons,
            $packageAddonConfig,
            $billingCurrency,
            $gymBillingPeriod,
        );
        $trialPrice = 0.99;

        return view('settings.billing', compact('gym', 'subscriptionStatus', 'trialExpired', 'trialPrice', 'billingHistory', 'availablePackages', 'currentPackage', 'currentPlanDetails', 'availablePlanDetailsById', 'platformBillingEnabled', 'paymentMethodSummary', 'usageMetrics', 'packageAddonRows', 'activePackageAddons', 'billingCurrency', 'billingCurrencySymbol', 'gymBillingPeriod'));
    }

    private function reconcileActiveSignupPackageAddons(Gym $gym, PackageAddonBillingService $packageAddonBilling): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $selectedAddons = data_get(
            $settings,
            'onboarding.selected_addons',
            data_get($settings, 'onboarding.initial_payment.selected_addons', [])
        );

        if (! is_array($selectedAddons) || $selectedAddons === []) {
            return;
        }

        $addonStatus = (string) data_get($settings, 'onboarding.package_addons.status', '');
        $initialPaymentIsPaid = (string) data_get($settings, 'onboarding.initial_payment.status') === 'paid';
        $hasStripeSubscription = trim((string) $gym->stripe_subscription_id) !== '';
        $shouldActivateLocalSelections = $initialPaymentIsPaid || $addonStatus === 'active';
        $shouldSyncSubscriptionItems = $hasStripeSubscription
            && $shouldActivateLocalSelections;

        try {
            // Drops picks a later decision overrode: turned off, now in the
            // plan, or already billed (the owner may have lowered it since).
            $normalisedAddons = app(SignupPackageAddonSelection::class)->stillWanted(
                $gym,
                $this->normalizeSignupPackageAddons($selectedAddons)
            );
            if ($normalisedAddons === []) {
                return;
            }

            if ($shouldActivateLocalSelections) {
                $packageAddonBilling->activateLocalSignupSelections($gym, $normalisedAddons);
                $gym = $gym->fresh() ?? $gym;

                if (! $shouldSyncSubscriptionItems) {
                    return;
                }
            }

            if (! $shouldSyncSubscriptionItems) {
                return;
            }

            foreach ($normalisedAddons as $addon) {
                if ($this->signupPackageAddonHasSubscriptionItem(
                    $gym,
                    (string) $addon['key'],
                    (int) $addon['quantity']
                )) {
                    continue;
                }

                $packageAddonBilling->enable(
                    $gym,
                    (string) $addon['key'],
                    (int) $addon['quantity'],
                );
            }

            $this->persistBillingSignupPackageAddonStatus($gym, 'active');
        } catch (\Throwable $e) {
            \Log::warning('Unable to reconcile active signup package add-ons on billing page', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);

            if ($addonStatus !== 'active') {
                $this->persistBillingSignupPackageAddonStatus(
                    $gym,
                    'failed',
                    'Selected add-ons could not be activated. Please check the add-on Stripe price configuration and retry.'
                );
            }
        }
    }

    private function signupPackageAddonHasSubscriptionItem(Gym $gym, string $key, int $quantity): bool
    {
        if (! GymPackageAddon::storageReady()) {
            return false;
        }

        $addon = GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', $key)
            ->where('status', 'active')
            ->where('quantity', '>=', max(1, $quantity))
            ->first();

        return $addon instanceof GymPackageAddon
            && trim((string) $addon->stripe_subscription_item_id) !== '';
    }

    /**
     * @param  array<int, mixed>  $selectedAddons
     * @return array<int, array{key: string, quantity: int}>
     */
    private function normalizeSignupPackageAddons(array $selectedAddons): array
    {
        $configService = app(PackageAddonConfigService::class);
        $allowedKeys = $configService->keys();

        $normalized = [];
        foreach ($selectedAddons as $selectedAddon) {
            $addonKey = is_array($selectedAddon)
                ? trim((string) ($selectedAddon['key'] ?? ''))
                : trim((string) $selectedAddon);

            if (! in_array($addonKey, $allowedKeys, true)) {
                continue;
            }

            $quantity = is_array($selectedAddon)
                ? (int) ($selectedAddon['quantity'] ?? 1)
                : 1;

            $normalized[$addonKey] = [
                'key' => $addonKey,
                'quantity' => $configService->usesVariableQuantity($addonKey)
                    ? max(1, min(999, $quantity))
                    : 1,
            ];
        }

        return array_values($normalized);
    }

    private function persistBillingSignupPackageAddonStatus(Gym $gym, string $status, ?string $message = null): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.package_addons.status', $status);
        data_set($settings, 'onboarding.package_addons.updated_at', now()->toIso8601String());

        if ($message === null) {
            data_forget($settings, 'onboarding.package_addons.message');
            data_set($settings, 'onboarding.package_addons.activated_at', now()->toIso8601String());
        } else {
            data_set($settings, 'onboarding.package_addons.message', $message);
        }

        $gym->forceFill(['settings' => $settings])->save();
    }

    public function billingInvoicePdf(
        Request $request,
        string $invoiceKey,
        BillingInvoicePdfService $invoicePdf,
    ): Response {
        $user = $request->user();
        if (! $user || ! $user->canManageGym() || ! $user->gym_id) {
            abort(403);
        }

        $gym = Gym::query()->findOrFail($user->gym_id);
        if ($invoiceKey !== BillingInvoicePdfService::SIGNUP_INITIAL_PAYMENT_KEY) {
            abort(404);
        }

        $invoice = $invoicePdf->signupInitialPaymentInvoice($gym);
        if ($invoice === null) {
            abort(404);
        }

        $filename = (string) data_get($invoice, 'invoice.filename', 'gym-software-invoice.pdf');

        return response($invoicePdf->render($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $billingHistory
     * @return array<int, array<string, mixed>>
     */
    private function withSignupInitialPaymentInvoice(Gym $gym, array $billingHistory): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        if ((string) data_get($settings, 'onboarding.initial_payment.status') !== 'paid') {
            return $billingHistory;
        }

        $amount = (float) data_get($settings, 'onboarding.initial_payment.amount', 0);
        if ($amount <= 0) {
            return $billingHistory;
        }

        $stripeInvoiceId = trim((string) data_get($settings, 'onboarding.initial_payment.stripe_invoice_id', ''));
        if ($stripeInvoiceId !== '' && collect($billingHistory)->contains(
            fn (array $invoice): bool => trim((string) data_get($invoice, 'stripe_invoice_id', '')) === $stripeInvoiceId
        )) {
            return collect($billingHistory)
                ->sortByDesc(fn (array $invoice) => data_get($invoice, 'date') instanceof \DateTimeInterface
                    ? data_get($invoice, 'date')->getTimestamp()
                    : 0)
                ->values()
                ->all();
        }

        $paidAt = data_get($settings, 'onboarding.initial_payment.paid_at')
            ?: data_get($settings, 'onboarding.initial_payment.created_at');

        try {
            $paymentDate = is_string($paidAt) && trim($paidAt) !== ''
                ? \Carbon\Carbon::parse($paidAt)
                : now();
        } catch (\Throwable) {
            $paymentDate = now();
        }

        $billingHistory[] = [
            'date' => $paymentDate,
            'description' => sprintf('Launch trial commitment payment (%s %s)', strtoupper((string) data_get($settings, 'onboarding.initial_payment.currency', 'GBP')), number_format($amount, 2)),
            'amount' => $amount,
            'currency' => strtoupper((string) data_get($settings, 'onboarding.initial_payment.currency', 'GBP')),
            'status' => 'paid',
            'stripe_invoice_id' => $stripeInvoiceId,
            'pdf_url' => route('settings.billing.invoice', [
                'invoiceKey' => BillingInvoicePdfService::SIGNUP_INITIAL_PAYMENT_KEY,
            ]),
        ];

        return collect($billingHistory)
            ->sortByDesc(fn (array $invoice) => data_get($invoice, 'date') instanceof \DateTimeInterface
                ? data_get($invoice, 'date')->getTimestamp()
                : 0)
            ->values()
            ->all();
    }

    /**
     * @param  \Illuminate\Support\Collection<string, GymPackageAddon>  $activePackageAddons
     * @return array<int, array<string, mixed>>
     */
    protected function buildPackageAddonRows(
        ?GymPackage $package,
        \Illuminate\Support\Collection $activePackageAddons,
        PackageAddonConfigService $configService,
        ?string $billingCurrency = null,
        string $billingPeriod = 'monthly',
    ): array {
        // Shared with the Shop's add-on page so both list the same cards.
        return (new \App\Support\Billing\PackageAddonRows($configService))
            ->build($package, $activePackageAddons, $billingCurrency, $billingPeriod);
    }

    /**
     * @return array{
     *     id: int,
     *     code: string,
     *     name: string,
     *     description: string,
     *     currency: string,
     *     price: float,
     *     billing_period: string,
     *     stripe_price_id: string,
     *     features: array<int, array{key: string, label: string, enabled: bool}>,
     *     limits: array<int, array{key: string, label: string, value: int|null}>
     * }|null
     */
    protected function buildCurrentPlanDetails(?GymPackage $package, ?string $billingCurrency = null, ?string $billingPeriod = null): ?array
    {
        if (! $package) {
            return null;
        }

        // A gym billed yearly on a monthly-based package pays the annual price.
        // Without one configured the base price and period stand.
        $pricing = $billingPeriod === 'yearly' ? $package->priceForPeriod($billingCurrency, 'yearly') : null;
        $period = $pricing !== null ? 'yearly' : (string) ($package->billing_period ?? '');
        $pricing ??= $package->priceFor($billingCurrency);

        $features = [];
        foreach ($this->billingFeatureLabels() as $key => $label) {
            $features[] = [
                'key' => $key,
                'label' => $label,
                'enabled' => $this->billingFeatureEnabled($package, $key),
            ];
        }

        $limits = [];
        foreach ($this->billingLimitLabels() as $key => $label) {
            $limits[] = [
                'key' => $key,
                'label' => $label,
                'value' => $this->billingLimitValue($package, $key),
            ];
        }

        return [
            'id' => (int) $package->id,
            'code' => (string) ($package->code ?? ''),
            'name' => (string) ($package->name ?? ''),
            'description' => (string) ($package->description ?? ''),
            'currency' => $pricing['currency'],
            'price' => $pricing['price'],
            'billing_period' => $period,
            'stripe_price_id' => $pricing['stripe_price_id'],
            'features' => $features,
            'limits' => $limits,
        ];
    }

    protected function buildBillingUsageMetrics(Gym $gym, ?GymPackage $currentPackage, GymEmailLimitService $emailLimitService): array
    {
        if (! $currentPackage) {
            return [];
        }

        // Counted the way the cap is: across the network when it shares its
        // members, so the bar cannot show room that the cap has already used.
        $memberCount = $gym->memberCountForLimit();

        $trainerCount = User::query()
            ->where('gym_id', $gym->id)
            ->where('role', 'gym_trainer')
            ->count();

        $classCount = GymClass::query()
            ->where('gym_id', $gym->id)
            ->count();

        $networkGymCount = $gym->gym_network_id
            ? Gym::query()->where('gym_network_id', $gym->gym_network_id)->count()
            : 1;

        $emailUsage = $emailLimitService->usageSummary($gym, $currentPackage);
        $nonPosKioskLimit = $gym->effectiveNonPosKioskLicenseLimit();

        $rows = [
            ['key' => 'max_members', 'label' => 'Members', 'used' => $memberCount, 'limit' => $currentPackage->limit('max_members')],
            ['key' => 'monthly_email_limit', 'label' => 'Email sends this month', 'used' => (int) data_get($emailUsage, 'total.used', 0), 'limit' => data_get($emailUsage, 'total.limit')],
            ['key' => 'max_classes', 'label' => 'Classes', 'used' => $classCount, 'limit' => $gym->packageLimit('max_classes')],
            ['key' => 'max_trainers', 'label' => 'Trainers', 'used' => $trainerCount, 'limit' => $gym->packageLimit('max_trainers')],
            ['key' => 'max_gyms', 'label' => 'Gym network locations', 'used' => $networkGymCount, 'limit' => $currentPackage->limit('max_gyms')],
            ['key' => 'kiosk_licenses', 'label' => 'Kiosk terminals', 'used' => $gym->activeNonPosKioskLinksCount(), 'limit' => $nonPosKioskLimit, 'enabled' => $nonPosKioskLimit !== 0],
            ['key' => 'kiosk_pos_licenses', 'label' => 'POS terminals', 'used' => $gym->activePosTerminalUsageCount(), 'limit' => $gym->kioskLicenseLimit(KioskLink::TYPE_POS), 'enabled' => $gym->allowsKioskLinkType(KioskLink::TYPE_POS)],
        ];

        return collect($rows)
            ->reject(fn ($row) => str_starts_with((string) data_get($row, 'key', ''), 'kiosk_') && ! (bool) data_get($row, 'enabled', true))
            ->reject(fn ($row) => str_starts_with((string) data_get($row, 'key', ''), 'kiosk_') && is_int($row['limit']) && $row['limit'] === 0)
            ->map(function ($row) {
                $limit = $row['limit'];
                $used = (int) ($row['used'] ?? 0);

                if ($limit === null) {
                    $row['percentage'] = null;
                    $row['status'] = 'unlimited';

                    return $row;
                }

                $safeLimit = max((int) $limit, 1);
                $percentage = (int) min(100, round(($used / $safeLimit) * 100));

                $row['percentage'] = $percentage;
                $row['status'] = $percentage < 80
                    ? 'green'
                    : ($percentage <= 95 ? 'amber' : 'red');

                return $row;
            })
            ->values()
            ->all();
    }

    protected function billingFeatureEnabled(GymPackage $package, string $featureKey): bool
    {
        $features = is_array($package->features ?? null) ? $package->features : [];
        $isExplicitlyEnabled = (bool) data_get($features, $featureKey, false);
        $packageAddonConfig = app(PackageAddonConfigService::class);

        return match ($featureKey) {
            'kiosks_enabled' => $package->hasFeature('kiosk') && (($this->sharedKioskLicenseLimit($package) ?? 0) > 0),
            'advanced_access_enabled' => $packageAddonConfig->packageIncludesAccessMethod($package, 'qr')
                || $packageAddonConfig->packageIncludesAccessMethod($package, 'fingerprint')
                || $packageAddonConfig->packageIncludesAccessMethod($package, 'rfid'),
            'pos_enabled' => $packageAddonConfig->packageIncludesPos($package),
            default => $isExplicitlyEnabled,
        };
    }

    protected function billingLimitValue(GymPackage $package, string $limitKey): ?int
    {
        return match ($limitKey) {
            'kiosk_licenses' => $this->sharedKioskLicenseLimit($package),
            default => $package->limit($limitKey),
        };
    }

    protected function sharedKioskLicenseLimit(GymPackage $package): ?int
    {
        return app(PackageAddonConfigService::class)->packageIncludedNonPosKioskLimit($package);
    }

    /**
     * @return array<string, string>
     */
    protected function billingFeatureLabels(): array
    {
        return [
            'classes_enabled' => 'Classes & scheduling',
            'kiosks_enabled' => 'Kiosks',
            'advanced_access_enabled' => 'QR, fingerprint & RFID access',
            'pos_enabled' => 'POS',
            'reports_enabled' => 'Reports',
            'reach_enabled' => 'Reach campaigns & automations',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function billingLimitLabels(): array
    {
        return [
            'max_members' => 'Max Members',
            'monthly_email_limit' => 'Email Sends / Month',
            'max_classes' => 'Classes',
            'max_trainers' => 'Trainers',
            'max_gyms' => 'Max Gyms (network)',
            'kiosk_licenses' => 'Kiosk terminal licences',
            'kiosk_pos_licenses' => 'POS terminal licences',
        ];
    }

    /**
     * Display integrations settings.
     */
    public function integrations(
        Request $request,
        GoCardlessPartnerService $goCardlessPartnerService,
        StripePartnerService $stripePartnerService,
        PaymentMethodAvailabilityService $paymentAvailability,
    ): View|RedirectResponse {
        $callbackResultRedirect = $this->consumeGoCardlessCallbackResult($request);
        if ($callbackResultRedirect instanceof RedirectResponse) {
            return $callbackResultRedirect;
        }

        $stripeCallbackResultRedirect = $this->consumeStripeCallbackResult($request);
        if ($stripeCallbackResultRedirect instanceof RedirectResponse) {
            return $stripeCallbackResultRedirect;
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        $gocardlessStorageReady = GymPaymentConnection::storageReady();
        $gocardlessConnection = GymPaymentConnection::findForGym($gym->id, 'gocardless');
        if ($gocardlessConnection?->status === 'connected') {
            // Read the account status back from GoCardless so the page never
            // shows a verification state that has since moved on.
            $gocardlessConnection = $goCardlessPartnerService->refreshConnectionVerificationStatusIfStale($gocardlessConnection);
        }
        $gocardlessVerification = $goCardlessPartnerService->connectionVerificationSummary($gocardlessConnection);

        $gocardlessLegacySettings = data_get($gym->settings, 'integrations.gocardless');
        $gocardlessLegacyConfigPresent = is_array($gocardlessLegacySettings)
            && collect([
                data_get($gocardlessLegacySettings, 'access_token'),
                data_get($gocardlessLegacySettings, 'webhook_secret'),
                array_key_exists('sandbox', $gocardlessLegacySettings) ? 'sandbox-flag' : null,
            ])->contains(fn (mixed $value): bool => is_string($value) ? trim($value) !== '' : $value !== null);
        $gocardlessPartnerConfig = $goCardlessPartnerService->configurationStatus();
        $stripeStorageReady = GymPaymentConnection::storageReady();
        $stripeConnection = GymPaymentConnection::findForGym($gym->id, 'stripe');
        if ($stripeConnection?->status === 'connected') {
            // Each kind of connection is read back its own way: OAuth through
            // the partner service, platform-created accounts through the
            // Accounts v2 API.
            $stripeConnection = StripeConnectedAccountService::isPlatformManaged($stripeConnection)
                ? app(StripeConnectedAccountService::class)->refreshAccountStatus($stripeConnection)
                : $stripePartnerService->refreshConnectionVerificationStatus($stripeConnection);
        }
        $stripeVerification = $stripePartnerService->connectionVerificationSummary($stripeConnection);
        $stripePartnerConfig = $stripePartnerService->configurationStatus();
        $paypalEnabled = (bool) $gym->getSetting('integrations.paypal.enabled', true);
        $paypalClientId = (string) $gym->getSetting('integrations.paypal.client_id', '');
        $paypalSecret = (string) $gym->getSetting('integrations.paypal.secret', '');
        $paypalEnvironment = $this->normalizeIntegrationEnvironment((string) $gym->getSetting('integrations.paypal.environment', 'sandbox'));
        $providerAvailability = $paymentAvailability->forGym($gym);
        $paymentCards = [
            [
                'key' => 'gocardless',
                'name' => __('settings.integration.providers.gocardless.name'),
                'description' => __('settings.integration.providers.gocardless.description'),
                'experience' => __('settings.integration.providers.gocardless.experience'),
                'mode' => __('settings.integration.providers.gocardless.mode'),
                'enabled' => (bool) data_get($providerAvailability, 'providers.gocardless.enabled', false),
                'healthy' => (bool) data_get($providerAvailability, 'providers.gocardless.healthy', false),
                'status_label' => (string) ($gocardlessVerification['badge_label'] ?? __('settings.integration.statuses.not_connected')),
                'surfaces' => [
                    $this->buildPaymentSurfaceBadge($paymentAvailability, $gym, PaymentSurface::PUBLIC_WEBSITE, 'gocardless', __('settings.integration.surface_labels.public_website')),
                    $this->buildPaymentSurfaceBadge($paymentAvailability, $gym, PaymentSurface::MEMBER_PORTAL, 'gocardless', __('settings.integration.surface_labels.member_portal')),
                    $this->buildPaymentSurfaceBadge($paymentAvailability, $gym, PaymentSurface::KIOSK_REGISTRATION_HANDOFF, 'gocardless', __('settings.integration.surface_labels.kiosk_handoff')),
                ],
                'issues' => array_values(array_filter([
                    ! $gocardlessStorageReady ? __('settings.integration.issues.billing_storage_unavailable') : null,
                    ! $gocardlessPartnerConfig['oauth_ready'] ? __('settings.integration.issues.platform_gocardless_oauth_incomplete') : null,
                    $gocardlessConnection?->status !== 'connected' ? __('settings.integration.issues.gym_gocardless_not_connected') : null,
                    $gocardlessConnection?->status === 'connected' && trim((string) ($gocardlessConnection?->access_token ?? '')) === '' ? __('settings.integration.issues.gocardless_missing_access_token') : null,
                    $gocardlessConnection?->status === 'connected' && ! $gocardlessConnection?->provider_creditor_id ? __('settings.integration.issues.gocardless_missing_creditor_id') : null,
                    (string) ($gocardlessVerification['message'] ?? '') !== '' ? (string) $gocardlessVerification['message'] : null,
                ])),
            ],
            [
                'key' => 'stripe',
                'name' => __('settings.integration.providers.stripe.name'),
                'description' => __('settings.integration.providers.stripe.description'),
                'experience' => __('settings.integration.providers.stripe.experience'),
                'mode' => __('settings.integration.providers.stripe.mode'),
                'enabled' => (bool) data_get($providerAvailability, 'providers.stripe.enabled', false),
                'healthy' => (bool) data_get($providerAvailability, 'providers.stripe.healthy', false),
                'status_label' => (string) ($stripeVerification['badge_label'] ?? __('settings.integration.statuses.not_connected')),
                'surfaces' => [
                    $this->buildPaymentSurfaceBadge($paymentAvailability, $gym, PaymentSurface::KIOSK_REGISTRATION, 'card_present', __('settings.integration.surface_labels.customer_present')),
                    [
                        'label' => __('settings.integration.surface_labels.remote_only'),
                        'state' => 'supported',
                        'reason' => __('settings.integration.surface_reasons.stripe_remote_or_terminal'),
                    ],
                ],
                'issues' => array_values(array_filter([
                    ! $stripeStorageReady ? __('settings.integration.issues.billing_storage_unavailable') : null,
                    ! (bool) ($stripePartnerConfig['oauth_ready'] ?? false) ? __('settings.integration.issues.platform_stripe_oauth_incomplete') : null,
                    $stripeConnection?->status !== 'connected' ? __('settings.integration.issues.gym_stripe_not_connected') : null,
                    $stripeConnection?->status === 'connected' && trim((string) ($stripeConnection?->provider_account_id ?? '')) === '' ? __('settings.integration.issues.stripe_missing_account_id') : null,
                    // An account the platform created has no access token by
                    // design — the platform key charges it.
                    $stripeConnection?->status === 'connected'
                        && ! StripeConnectedAccountService::isPlatformManaged($stripeConnection)
                        && trim((string) ($stripeConnection?->access_token ?? '')) === ''
                            ? __('settings.integration.issues.stripe_missing_access_token')
                            : null,
                    (string) ($stripeVerification['message'] ?? '') !== '' ? (string) $stripeVerification['message'] : null,
                ])),
            ],
            [
                'key' => 'paypal',
                'name' => __('settings.integration.providers.paypal.name'),
                'description' => __('settings.integration.providers.paypal.description'),
                'experience' => __('settings.integration.providers.paypal.experience'),
                'mode' => __('settings.integration.providers.paypal.mode'),
                'enabled' => (bool) data_get($providerAvailability, 'providers.paypal.enabled', false),
                'healthy' => (bool) data_get($providerAvailability, 'providers.paypal.healthy', false),
                'status_label' => trim($paypalClientId) !== '' && trim($paypalSecret) !== ''
                    ? __('settings.integration.statuses.credentials_set', ['environment' => strtoupper($paypalEnvironment)])
                    : __('settings.integration.statuses.needs_credentials'),
                'surfaces' => [
                    $this->buildPaymentSurfaceBadge($paymentAvailability, $gym, PaymentSurface::PUBLIC_WEBSITE, 'paypal', __('settings.integration.surface_labels.public_website')),
                    $this->buildPaymentSurfaceBadge($paymentAvailability, $gym, PaymentSurface::MEMBER_PORTAL, 'paypal', __('settings.integration.surface_labels.member_portal')),
                    [
                        'label' => __('settings.integration.surface_labels.remote_only'),
                        'state' => 'supported',
                        'reason' => __('settings.integration.surface_reasons.paypal_remote_only'),
                    ],
                ],
                'issues' => array_values(array_filter([
                    ! $paypalEnabled ? __('settings.integration.issues.paypal_disabled') : null,
                    $paypalEnabled && (trim($paypalClientId) === '' || trim($paypalSecret) === '') ? __('settings.integration.issues.paypal_missing_credentials') : null,
                ])),
            ],
        ];

        // The Biometric Service Engine and the turnstile relay are edited on
        // Settings → Access now; this page only keeps a pointer to them.
        $mailcowEmailSettings = $this->mailcowEmailSettingsForGym($gym);

        $integrationsPayload = $this->integrationsPagePayload(
            $request,
            $paymentCards,
            [
                'connection' => $gocardlessConnection,
                'verification' => $gocardlessVerification,
                'partnerConfig' => $gocardlessPartnerConfig,
                'storageReady' => $gocardlessStorageReady,
            ],
            [
                'connection' => $stripeConnection,
                'verification' => $stripeVerification,
                'partnerConfig' => $stripePartnerConfig,
                'storageReady' => $stripeStorageReady,
            ],
            [
                'enabled' => $paypalEnabled,
                'client_id' => $paypalClientId,
                'secret' => $paypalSecret,
                'environment' => $paypalEnvironment,
            ],
            $mailcowEmailSettings,
            [
                'measurement_id' => GoogleAnalyticsTag::gymSavedMeasurementId($gym),
                'website_enabled' => $gym->hasFeature('website'),
                'website_published' => strtolower((string) data_get($gym->settings, 'website.status', 'draft')) === 'published',
            ],
        );

        return view('settings.integrations', [
            'integrationsPayload' => $integrationsPayload,
        ]);
    }

    /**
     * Build the JSON payload consumed by the React Platform Integrations page.
     *
     * @param array<int,array<string,mixed>> $paymentCards
     * @param array<string,mixed> $gocardless
     * @param array<string,mixed> $stripe
     * @param array<string,mixed> $paypal
     * @param array<string,mixed> $mailcowEmailSettings
     * @param array{measurement_id: string, website_enabled: bool, website_published: bool} $googleAnalytics
     * @return array<string,mixed>
     */
    private function integrationsPagePayload(
        Request $request,
        array $paymentCards,
        array $gocardless,
        array $stripe,
        array $paypal,
        array $mailcowEmailSettings,
        array $googleAnalytics,
    ): array {
        $errorBag = $request->session()->get('errors');
        $fieldErrors = [];
        if ($errorBag instanceof \Illuminate\Support\ViewErrorBag) {
            foreach ($errorBag->getBag('default')->toArray() as $field => $messages) {
                $fieldErrors[$field] = (string) ($messages[0] ?? '');
            }
        }

        $healthyCount = count(array_filter($paymentCards, fn (array $card): bool => (bool) ($card['healthy'] ?? false)));
        $enabledCount = count(array_filter($paymentCards, fn (array $card): bool => (bool) ($card['enabled'] ?? false)));
        $issueCount = array_sum(array_map(fn (array $card): int => count($card['issues'] ?? []), $paymentCards));
        $mailDomain = (string) data_get($mailcowEmailSettings, 'domain', '');

        $cards = [];
        foreach ($paymentCards as $card) {
            $entry = [
                'key' => $card['key'],
                'name' => $card['name'],
                'description' => $card['description'],
                'experience' => $card['experience'],
                'mode' => $card['mode'],
                'enabled' => (bool) $card['enabled'],
                'healthy' => (bool) $card['healthy'],
                'statusLabel' => $card['status_label'],
                'surfaces' => $card['surfaces'],
                'issues' => $card['issues'],
            ];

            if ($card['key'] === 'gocardless') {
                $entry['connect'] = $this->partnerConnectPayload('gocardless', $card, $gocardless);
            } elseif ($card['key'] === 'stripe') {
                $entry['connect'] = $this->partnerConnectPayload('stripe', $card, $stripe);
            } elseif ($card['key'] === 'paypal') {
                $entry['form'] = [
                    'action' => route('settings.integrations.paypal.update'),
                    'testAction' => route('settings.integrations.paypal.test'),
                    'values' => [
                        'enabled' => (bool) old('enabled', $paypal['enabled']),
                        'client_id' => (string) old('client_id', $paypal['client_id']),
                        'secret' => (string) old('secret', $paypal['secret']),
                        'environment' => (string) old('environment', $paypal['environment']),
                    ],
                    'labels' => [
                        'enableTitle' => __('pages/settings_integrations.paypal.enable_title'),
                        'enableHelp' => __('pages/settings_integrations.paypal.enable_help'),
                        'clientId' => __('pages/settings_integrations.paypal.client_id'),
                        'secret' => __('pages/settings_integrations.paypal.secret'),
                        'environment' => __('pages/settings_integrations.paypal.environment'),
                        'sandbox' => __('pages/settings_integrations.paypal.sandbox'),
                        'live' => __('pages/settings_integrations.paypal.live'),
                        'save' => __('pages/settings_integrations.paypal.save'),
                        'test' => __('actions.test_integration'),
                    ],
                ];
            }

            $cards[] = $entry;
        }

        $inboxConfigured = (bool) data_get($mailcowEmailSettings, 'inbox.configured', false);
        $hasMailDomain = (bool) data_get($mailcowEmailSettings, 'has_domain', false);
        $provisioningConfigured = (bool) data_get($mailcowEmailSettings, 'provisioning_config.configured', false);
        $provisioningMessage = (string) data_get($mailcowEmailSettings, 'provisioning_config.message', '');
        $nameserverCheckedAt = (string) data_get($mailcowEmailSettings, 'nameserver_verification.checked_at', '');
        $nameserverCheckedAtHuman = '';
        if ($nameserverCheckedAt !== '') {
            try {
                $nameserverCheckedAtHuman = \Illuminate\Support\Carbon::parse($nameserverCheckedAt)->diffForHumans();
            } catch (\Throwable) {
                $nameserverCheckedAtHuman = '';
            }
        }

        $provisioningDescription = 'Create or refresh the reply mailbox and catch-all alias for '.$mailDomain.'.';
        if (! $hasMailDomain) {
            $provisioningDescription = 'Add a custom domain in Gym Settings before creating an inbound Mailcow inbox.';
        } elseif (! $provisioningConfigured) {
            $provisioningDescription = $provisioningMessage !== '' ? $provisioningMessage : 'Mailcow API provisioning is not configured.';
        }

        // The gym's tag only loads on its published website, so a saved ID
        // alone does not mean visits are being recorded.
        $analyticsMeasurementId = $googleAnalytics['measurement_id'];
        [$analyticsStatus, $analyticsTone, $analyticsNotice] = match (true) {
            $analyticsMeasurementId === '' => ['status_not_set', 'neutral', ''],
            ! $googleAnalytics['website_enabled'] => ['status_not_loading', 'amber', 'notice_no_website'],
            ! $googleAnalytics['website_published'] => ['status_not_loading', 'amber', 'notice_unpublished'],
            default => ['status_live', 'green', ''],
        };

        return [
            'csrf' => csrf_token(),
            'errors' => $fieldErrors,
            'header' => [
                'kicker' => __('pages/settings_integrations.gym_settings'),
                'title' => __('pages/settings_integrations.title'),
                'subtitle' => __('pages/settings_integrations.subtitle'),
                'backUrl' => route('settings.index', [], false),
                'backLabel' => __('common.back_to_settings'),
                'paymentSetupUrl' => route('settings.payments'),
                'paymentSetupLabel' => 'Member Payments',
            ],
            'stats' => [
                [
                    'key' => 'ready',
                    'label' => 'Payments ready',
                    'value' => (string) $healthyCount,
                    'hint' => 'Providers connected and healthy',
                    'tone' => $healthyCount > 0 ? 'green' : 'amber',
                    'icon' => 'check',
                ],
                [
                    'key' => 'enabled',
                    'label' => 'Active integrations',
                    'value' => $enabledCount.' of '.count($paymentCards),
                    'hint' => __('pages/settings_integrations.hero.enabled_providers'),
                    'tone' => 'blue',
                    'icon' => 'plug',
                ],
                [
                    'key' => 'attention',
                    'label' => __('pages/settings_integrations.needs_attention'),
                    'value' => (string) $issueCount,
                    'hint' => $issueCount > 0 ? 'Review the highlighted cards below' : 'No open issues',
                    'tone' => $issueCount > 0 ? 'amber' : 'green',
                    'icon' => 'alert',
                ],
                [
                    'key' => 'email',
                    'label' => 'Email delivery',
                    'value' => (string) data_get($mailcowEmailSettings, 'outbox.status', ''),
                    'hint' => $mailDomain !== '' ? $mailDomain : __('pages/settings_integrations.byod.empty_state'),
                    'tone' => 'violet',
                    'icon' => 'mail',
                ],
            ],
            'i18n' => [
                'enabled' => __('common.enabled'),
                'disabled' => __('common.disabled'),
                'memberExperience' => __('pages/settings_integrations.member_experience'),
                'needsAttention' => __('pages/settings_integrations.needs_attention'),
            ],
            'payments' => [
                'title' => __('pages/settings_integrations.payment_methods_title'),
                'subtitle' => __('pages/settings_integrations.payment_methods_subtitle'),
                'cards' => $cards,
            ],
            'email' => [
                'title' => 'Email delivery',
                'kicker' => 'Provisioned Mailcow',
                'subtitle' => 'Review the inbox and outbox settings provisioned for this gym.',
                'labels' => [
                    'webmail' => 'Open webmail',
                    'provisionKicker' => 'Tenant inbox',
                    'provisionTitle' => 'Mailcow inbox provisioning',
                    'nameserverKicker' => 'Nameserver verification',
                    'nameserverTitle' => 'Current nameservers',
                    'verifyButton' => 'Verify nameservers',
                    'inboxTitle' => 'Inbox settings',
                    'inboxSubtitle' => 'Mailcow receiving mailbox for replies and inbound member conversations.',
                    'outboxTitle' => 'Outbox settings',
                    'outboxSubtitle' => 'Mailcow sender mailbox used for outgoing platform and gym messages.',
                    'imap' => 'IMAP',
                    'smtp' => 'SMTP',
                ],
                'webmailUrl' => data_get($mailcowEmailSettings, 'webmail_url'),
                'passwordNote' => (string) data_get($mailcowEmailSettings, 'password_note', ''),
                'domain' => $mailDomain,
                'hasDomain' => $hasMailDomain,
                'canProvision' => (bool) data_get($mailcowEmailSettings, 'can_provision', false),
                'provisioning' => [
                    'configured' => $provisioningConfigured,
                    'missing' => array_values((array) data_get($mailcowEmailSettings, 'provisioning_config.missing', [])),
                    'message' => $provisioningMessage,
                    'description' => $provisioningDescription,
                    'buttonLabel' => $inboxConfigured ? 'Re-provision Mailcow Inbox' : 'Provision Mailcow Inbox',
                    'disabledLabel' => $hasMailDomain ? 'Provisioning not configured' : 'Custom domain required',
                    'action' => (bool) data_get($mailcowEmailSettings, 'can_provision', false)
                        ? route('settings.integrations.mailcow.provision')
                        : '',
                    'replyAddress' => (string) old('mailcow_reply_address', data_get($mailcowEmailSettings, 'suggested_reply_address', '')),
                ],
                'nameservers' => [
                    'status' => (string) data_get($mailcowEmailSettings, 'nameserver_verification.status', 'not_checked'),
                    'list' => array_values((array) data_get($mailcowEmailSettings, 'nameserver_verification.nameservers', [])),
                    'message' => (string) data_get($mailcowEmailSettings, 'nameserver_verification.message', ''),
                    'checkedAtHuman' => $nameserverCheckedAtHuman,
                    'action' => route('settings.integrations.mailcow.verify-nameservers'),
                ],
                'dns' => [
                    'title' => 'Nameserver / DNS setup',
                    'records' => array_values((array) data_get($mailcowEmailSettings, 'dns.records', [])),
                    'statuses' => array_values((array) data_get($mailcowEmailSettings, 'dns.statuses', [])),
                    'description' => (string) data_get($mailcowEmailSettings, 'dns.description', ''),
                ],
                'inbox' => data_get($mailcowEmailSettings, 'inbox', []),
                'outbox' => data_get($mailcowEmailSettings, 'outbox', []),
            ],
            'googleAnalytics' => [
                'title' => __('pages/settings_integrations.google_analytics.title'),
                'subtitle' => __('pages/settings_integrations.google_analytics.subtitle'),
                'statusLabel' => __('pages/settings_integrations.google_analytics.'.$analyticsStatus),
                'statusTone' => $analyticsTone,
                'notice' => $analyticsNotice !== '' ? __('pages/settings_integrations.google_analytics.'.$analyticsNotice) : '',
                'websiteUrl' => $analyticsNotice === 'notice_unpublished' ? route('settings.website') : '',
                'websiteLabel' => __('pages/settings_integrations.google_analytics.open_website_settings'),
                'coverage' => __('pages/settings_integrations.google_analytics.coverage'),
                'form' => [
                    'action' => route('settings.integrations.google-analytics.update'),
                    'measurementId' => (string) old('google_analytics_measurement_id', $analyticsMeasurementId),
                    'labels' => [
                        'measurementId' => __('pages/settings_integrations.google_analytics.measurement_id'),
                        'help' => __('pages/settings_integrations.google_analytics.measurement_id_help'),
                        'save' => __('pages/settings_integrations.google_analytics.save'),
                    ],
                ],
            ],
            'accessControl' => [
                // The Biometric Service Engine and the turnstile relay moved
                // to Settings → Access, next to the terminals they drive.
                'movedNotice' => 'Looking for the fingerprint engine or the turnstile relay? They now live on the Access page.',
                'movedUrl' => route('settings.access'),
                'movedLabel' => 'Open Access settings',
                // Gym API keys do not exist yet: nothing generates or stores
                // one. Until that is built the page shows no API Access card
                // and no heading for one, rather than a made-up key.
                'apiAccess' => null,
            ],
        ];
    }

    /**
     * Payload for the GoCardless / Stripe partner-connect block on the integrations page.
     *
     * @param array<string,mixed> $card
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function partnerConnectPayload(string $provider, array $card, array $data): array
    {
        /** @var GymPaymentConnection|null $connection */
        $connection = $data['connection'] ?? null;
        $verification = is_array($data['verification'] ?? null) ? $data['verification'] : [];
        $partnerConfig = is_array($data['partnerConfig'] ?? null) ? $data['partnerConfig'] : [];
        $storageReady = (bool) ($data['storageReady'] ?? false);

        $connectionStatus = (string) ($connection?->status ?? '');
        $connected = $connectionStatus === 'connected';
        $environment = (string) ($connection?->environment ?? 'sandbox');
        $selectedEnvironment = $environment === 'live' ? 'live' : 'sandbox';
        $verificationStatus = (string) ($verification['status'] ?? 'not_connected');
        $verificationBadgeLabel = (string) ($verification['badge_label'] ?? ($connected ? __('common.connected') : __('common.not_connected')));
        $verificationMessage = trim((string) ($verification['message'] ?? ''));
        $verificationOnboardingUrl = trim((string) ($verification['onboarding_url'] ?? ''));
        $partnerReady = (bool) ($partnerConfig['oauth_ready'] ?? false);
        $connectReady = $partnerReady && $storageReady;
        $connectStartPath = route('settings.integrations.'.$provider.'.connect.start', [], false);

        if ($provider === 'gocardless') {
            $connectButtonLabel = match ($verificationStatus) {
                'action_required', 'unknown' => __('pages/settings_integrations.gocardless.resume_setup'),
                default => $connected ? __('pages/settings_integrations.gocardless.reconnect') : __('pages/settings_integrations.gocardless.connect'),
            };
            $badgeTone = match ($verificationStatus) {
                'action_required', 'unknown' => 'amber',
                'in_review' => 'neutral',
                default => 'green',
            };
        } else {
            $connectButtonLabel = match ($verificationStatus) {
                'action_required' => __('pages/settings_integrations.stripe.resume_setup'),
                default => $connected ? __('pages/settings_integrations.stripe.reconnect') : __('pages/settings_integrations.stripe.connect'),
            };
            $badgeTone = $verificationStatus === 'action_required' ? 'amber' : 'green';
        }

        $chips = [];
        if ($connected) {
            $chips[] = ['label' => $verificationBadgeLabel, 'tone' => $badgeTone];
            $chips[] = ['label' => strtoupper($selectedEnvironment), 'tone' => 'neutral'];
            if ($provider === 'gocardless' && $connection?->provider_organisation_id) {
                $chips[] = ['label' => __('pages/settings_integrations.shared.organisation_id', ['id' => $connection->provider_organisation_id]), 'tone' => 'neutral'];
            }
            if ($provider === 'gocardless' && $connection?->provider_creditor_id) {
                $chips[] = ['label' => __('pages/settings_integrations.shared.creditor_id', ['id' => $connection->provider_creditor_id]), 'tone' => 'neutral'];
            }
            if ($connection?->provider_account_id) {
                $chips[] = ['label' => __('pages/settings_integrations.shared.account_id', ['id' => $connection->provider_account_id]), 'tone' => 'neutral'];
            }
        }

        $meta = [];
        if ($provider === 'gocardless' && $connected) {
            $verificationCodeRaw = strtolower(trim((string) data_get($connection?->metadata, 'creditor_verification_status', '')));
            $customPaymentPagesRaw = data_get($connection?->metadata, 'creditor_custom_payment_pages_enabled');
            $customPaymentPagesLabel = match (true) {
                $customPaymentPagesRaw === true, $customPaymentPagesRaw === 1, $customPaymentPagesRaw === '1', $customPaymentPagesRaw === 'true' => __('common.enabled'),
                $customPaymentPagesRaw === false, $customPaymentPagesRaw === 0, $customPaymentPagesRaw === '0', $customPaymentPagesRaw === 'false' => __('common.disabled'),
                default => __('common.unknown'),
            };
            $schemeIdentifierTotalRaw = data_get($connection?->metadata, 'creditor_scheme_identifier_total');
            $activeSchemeIdentifierCountRaw = data_get($connection?->metadata, 'creditor_active_scheme_identifier_count');
            $schemeIdentifierTotal = is_numeric($schemeIdentifierTotalRaw) ? max(0, (int) $schemeIdentifierTotalRaw) : null;
            $activeSchemeIdentifierCount = is_numeric($activeSchemeIdentifierCountRaw) ? max(0, (int) $activeSchemeIdentifierCountRaw) : null;
            $schemeIdentifierLabel = $schemeIdentifierTotal !== null && $activeSchemeIdentifierCount !== null
                ? __('pages/settings_integrations.shared.scheme_identifiers_active_of_total', [
                    'active' => $activeSchemeIdentifierCount,
                    'total' => $schemeIdentifierTotal,
                ])
                : __('common.unknown');

            $meta = [
                ['label' => __('pages/settings_integrations.gocardless.verification_status'), 'value' => match ($verificationCodeRaw) {
                    'successful' => __('pages/settings_integrations.gocardless.verification_labels.successful'),
                    'in_review' => __('pages/settings_integrations.gocardless.verification_labels.in_review'),
                    'action_required' => __('pages/settings_integrations.gocardless.verification_labels.action_required'),
                    default => __('common.unknown'),
                }],
                ['label' => __('pages/settings_integrations.gocardless.custom_payment_pages'), 'value' => $customPaymentPagesLabel],
                ['label' => __('pages/settings_integrations.gocardless.scheme_identifiers'), 'value' => $schemeIdentifierLabel],
            ];
        }

        $banners = [];
        if ($provider === 'gocardless') {
            if ($verificationStatus === 'action_required') {
                $banners[] = [
                    'tone' => 'amber',
                    'title' => __('settings.integration.statuses.setup_required'),
                    'message' => $verificationMessage !== '' ? $verificationMessage : __('settings.integration.verification_messages.gocardless_more_details_required'),
                    'actionUrl' => $verificationOnboardingUrl,
                    'actionLabel' => __('pages/settings_integrations.gocardless.complete_setup'),
                ];
            } elseif ($verificationStatus === 'in_review') {
                $banners[] = [
                    'tone' => 'neutral',
                    'title' => __('settings.integration.statuses.verification_in_review'),
                    'message' => $verificationMessage !== '' ? $verificationMessage : __('settings.integration.verification_messages.gocardless_in_review'),
                    'actionUrl' => $verificationOnboardingUrl,
                    'actionLabel' => __('pages/settings_integrations.gocardless.view_verification'),
                ];
            } elseif ($verificationStatus === 'unknown') {
                $banners[] = [
                    'tone' => 'amber',
                    'title' => __('settings.integration.statuses.setup_pending'),
                    'message' => $verificationMessage !== '' ? $verificationMessage : __('settings.integration.verification_messages.gocardless_pending'),
                    'actionUrl' => $verificationOnboardingUrl,
                    'actionLabel' => __('pages/settings_integrations.gocardless.complete_setup'),
                ];
            }
        } elseif ($verificationStatus === 'action_required') {
            $banners[] = [
                'tone' => 'amber',
                'title' => __('settings.integration.statuses.setup_required'),
                'message' => $verificationMessage !== '' ? $verificationMessage : __('settings.integration.verification_messages.stripe_incomplete_setup'),
                'actionUrl' => $verificationOnboardingUrl,
                'actionLabel' => __('pages/settings_integrations.stripe.complete_setup'),
            ];
        }
        if ($provider === 'gocardless' && $connectionStatus === 'revoked') {
            $banners[] = [
                'tone' => 'amber',
                'title' => __('pages/settings_integrations.gocardless.access_revoked'),
                'message' => __('pages/settings_integrations.gocardless.access_revoked_help'),
            ];
        }
        if (! $storageReady) {
            $banners[] = [
                'tone' => 'amber',
                'title' => __('pages/settings_integrations.shared.storage_setup_required'),
                'message' => __('settings.integration.issues.billing_storage_unavailable'),
            ];
        }
        if (! $partnerReady) {
            $banners[] = [
                'tone' => 'amber',
                'title' => __('pages/settings_integrations.shared.temporarily_unavailable'),
                'message' => __('pages/settings_integrations.'.$provider.'.temporarily_unavailable_help'),
            ];
        }

        $payload = [
            'provider' => $provider,
            'kicker' => __('pages/settings_integrations.shared.partner_connect'),
            'title' => __('pages/settings_integrations.'.$provider.'.title'),
            'subtitle' => __('pages/settings_integrations.'.$provider.'.subtitle'),
            'note' => $provider === 'gocardless'
                ? "Connect this gym's own GoCardless account for Direct Debit setup and recurring billing."
                : "Connect this gym's own Stripe account for kiosk and staff-led card collection.",
            'connected' => $connected,
            'chips' => $chips,
            'meta' => $meta,
            'lastVerified' => [
                'label' => __('pages/settings_integrations.shared.last_verified'),
                'value' => $connection?->last_verified_at?->diffForHumans() ?? __('pages/settings_integrations.shared.never_verified'),
            ],
            'toggle' => [
                'title' => __('pages/settings_integrations.'.$provider.'.enable_title'),
                'help' => __('pages/settings_integrations.'.$provider.'.enable_help'),
                'enabled' => (bool) ($card['enabled'] ?? false),
                'saveLabel' => __('pages/settings_integrations.'.$provider.'.save_toggle'),
                'action' => route('settings.integrations.'.$provider.'.update', [], false),
            ],
            'disconnect' => $connected ? [
                'action' => route('settings.integrations.'.$provider.'.connect.disconnect', [], false),
                'label' => __('pages/settings_integrations.shared.disconnect'),
            ] : null,
            'environment' => [
                'selected' => $selectedEnvironment,
                'disabled' => ! $connectReady,
                'options' => [
                    ['value' => 'sandbox', 'label' => __('pages/settings_integrations.shared.sandbox')],
                    ['value' => 'live', 'label' => __('pages/settings_integrations.shared.live')],
                ],
            ],
            'connectButton' => [
                'label' => $provider === 'gocardless' && ! $connected && $verificationStatus !== 'action_required' && $verificationStatus !== 'unknown'
                    ? __('pages/settings_integrations.gocardless.sign_in')
                    : $connectButtonLabel,
                'basePath' => $connectStartPath,
                'enabled' => $connectReady,
                'initialView' => 'login',
            ],
            'signupButton' => $provider === 'gocardless' && ! $connected ? [
                'label' => __('pages/settings_integrations.gocardless.sign_up'),
                'basePath' => $connectStartPath,
                'enabled' => $connectReady,
                'initialView' => 'signup',
                'help' => __('pages/settings_integrations.gocardless.sign_up_help'),
            ] : null,
            'connectionStatus' => $provider === 'gocardless' ? [
                'label' => __('pages/settings_integrations.gocardless.connection_label'),
                'value' => match (true) {
                    $connected => __('common.connected'),
                    $connectionStatus === 'revoked' => __('pages/settings_integrations.gocardless.access_revoked'),
                    default => __('common.not_connected'),
                },
                'tone' => $connected ? 'green' : ($connectionStatus === 'revoked' ? 'rose' : 'neutral'),
                'accountLabel' => __('pages/settings_integrations.gocardless.account_status_label'),
                'accountValue' => $connected ? $verificationBadgeLabel : null,
                'accountTone' => $connected ? $badgeTone : null,
            ] : null,
            'test' => [
                'action' => route('settings.integrations.'.$provider.'.test', [], false),
                'label' => __('actions.test_integration'),
                'enabled' => $connected,
            ],
            'links' => [],
            'banners' => $banners,
        ];

        if ($provider === 'gocardless') {
            $payload['links'] = [
                ['href' => route('gym.payments.gocardless-members.index', [], false), 'label' => __('pages/settings_integrations.gocardless.member_operations')],
                ['href' => route('payments.index', ['provider' => 'gocardless'], false), 'label' => __('pages/settings_integrations.gocardless.payment_ledger')],
            ];
        } elseif ($connected) {
            // Standard Connect accounts have no login-link API (Express only), so the
            // account-scoped dashboard URL is the deep link: Stripe selects the gym's
            // account and lands on payments, prompting their own sign-in only if needed.
            $stripeAccountId = trim((string) ($connection?->provider_account_id ?? ''));
            if ($stripeAccountId !== '') {
                $payload['links'][] = [
                    'href' => 'https://dashboard.stripe.com/'
                        . rawurlencode($stripeAccountId)
                        . ($selectedEnvironment === 'live' ? '' : '/test')
                        . '/payments',
                    'label' => __('pages/settings_integrations.stripe.open_dashboard'),
                    'external' => true,
                ];
            }
        }

        // The other way into Stripe: the platform creates the account and the
        // owner fills in their business details on Stripe's own pages. Offered
        // to a gym with no Stripe account yet, and again while an account the
        // platform created is still short of what Stripe needs.
        if ($provider === 'stripe' && app(StripeConnectedAccountService::class)->isEnabled() && $storageReady) {
            if (! $connected) {
                // A form, not a link: this creates a Stripe account, and a
                // browser is free to prefetch a link.
                $payload['managedOnboarding'] = [
                    'action' => route('settings.integrations.stripe.account.start', [], false),
                    'label' => __('pages/settings_integrations.stripe.create_account'),
                ];
            } elseif (StripeConnectedAccountService::isPlatformManaged($connection) && $verificationStatus !== 'connected') {
                $payload['links'][] = [
                    'href' => route('settings.integrations.stripe.account.refresh', [], false),
                    'label' => __('pages/settings_integrations.stripe.finish_account_setup'),
                ];
            }
        }

        return $payload;
    }

    /**
     * @return array<string,mixed>
     */
    private function mailcowEmailSettingsForGym(Gym $gym): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $provisioning = is_array(data_get($settings, 'mailcow.provisioning'))
            ? data_get($settings, 'mailcow.provisioning')
            : [];
        $managedSender = is_array(data_get($settings, 'mail.managed_sender'))
            ? data_get($settings, 'mail.managed_sender')
            : [];
        $managedSmtp = is_array(data_get($managedSender, 'smtp'))
            ? data_get($managedSender, 'smtp')
            : [];
        $mailcowProvisioningStatus = app(MailcowProvisioningService::class)->configurationStatus();

        $mailcowBaseUrl = $this->firstFilledString(
            Setting::get('services.mailcow.provisioning.base_url', config('services.mailcow.provisioning.base_url', '')),
            config('services.mailcow.provisioning.base_url', '')
        );
        $hostFromBaseUrl = $this->hostFromUrl($mailcowBaseUrl);
        $inboundHost = $this->firstFilledString(
            app(\App\Services\MailcowInboundSettingsService::class)->resolveMxHost(),
            $hostFromBaseUrl
        );

        $replyMailbox = $this->firstFilledString(
            data_get($provisioning, 'reply_mailbox'),
            data_get($settings, 'owner_onboarding_wizard.domain_email.catch_all_mailbox')
        );
        $domain = $this->firstFilledString(data_get($provisioning, 'domain'), $gym->custom_domain);
        $byodSenderAddress = (
            strtolower((string) data_get($provisioning, 'status')) === 'provisioned'
            && filter_var($replyMailbox, FILTER_VALIDATE_EMAIL)
        ) ? $replyMailbox : '';
        $catchAllAddress = $this->firstFilledString(data_get($provisioning, 'catch_all_alias.address'));
        $catchAllTarget = $this->firstFilledString(data_get($provisioning, 'catch_all_alias.goto'), $replyMailbox);

        $senderAddress = $this->firstFilledString(
            $byodSenderAddress,
            data_get($managedSender, 'address'),
            data_get($settings, 'owner_onboarding_wizard.domain_email.sender_email')
        );
        $smtpHost = $byodSenderAddress !== ''
            ? $inboundHost
            : $this->firstFilledString(
                data_get($managedSmtp, 'host'),
                Setting::get('mail.mailers.mailcow.host', config('mail.mailers.mailcow.host')),
                config('mail.mailers.mailcow.host'),
                $inboundHost
            );
        $smtpPort = $byodSenderAddress !== ''
            ? 587
            : max(1, (int) $this->firstFilledString(
                data_get($managedSmtp, 'port'),
                Setting::get('mail.mailers.mailcow.port', config('mail.mailers.mailcow.port', 587)),
                config('mail.mailers.mailcow.port', 587),
                587
            ));
        $smtpScheme = $byodSenderAddress !== ''
            ? 'smtp'
            : $this->firstFilledString(
                data_get($managedSmtp, 'scheme'),
                Setting::get('mail.mailers.mailcow.scheme', config('mail.mailers.mailcow.scheme')),
                config('mail.mailers.mailcow.scheme'),
                'smtp'
            );
        $smtpUsername = $this->firstFilledString(
            $byodSenderAddress,
            data_get($managedSmtp, 'username'),
            $senderAddress
        );
        $outboxStatus = $byodSenderAddress !== ''
            ? $this->firstFilledString(data_get($provisioning, 'status'))
            : $this->firstFilledString(data_get($managedSender, 'status'));
        $dkim = data_get($provisioning, 'dkim');
        $storedDnsRecords = data_get($provisioning, 'dns_records');
        $dnsRecords = is_array($storedDnsRecords) && $storedDnsRecords !== []
            ? array_values($storedDnsRecords)
            : ($domain !== ''
                ? app(MailcowInboundSettingsService::class)->buildExpectedDnsRecordsForDomain(
                    domain: $domain,
                    mxHost: $inboundHost,
                    dkim: is_array($dkim) ? $dkim : null
                )
                : []);
        $nameserverVerification = is_array(data_get($settings, 'mailcow.nameserver_verification'))
            ? data_get($settings, 'mailcow.nameserver_verification')
            : [];
        $verificationDomain = $this->normalizeTenantHost((string) data_get($nameserverVerification, 'domain', ''));
        if ($verificationDomain === '' || $verificationDomain !== $this->normalizeTenantHost($domain)) {
            $nameserverVerification = [];
        }
        $verifiedNameservers = is_array(data_get($nameserverVerification, 'nameservers'))
            ? array_values(data_get($nameserverVerification, 'nameservers'))
            : [];
        $dnsStatuses = is_array(data_get($nameserverVerification, 'dns_statuses'))
            ? array_values(data_get($nameserverVerification, 'dns_statuses'))
            : [];
        $defaultReplyLocalPart = $this->firstFilledString(
            Setting::get('services.mailcow.provisioning.reply_local_part', config('services.mailcow.provisioning.reply_local_part', 'reply')),
            'reply'
        );

        return [
            'webmail_url' => $mailcowBaseUrl !== '' ? rtrim($mailcowBaseUrl, '/') : null,
            'password_note' => 'Mailbox passwords are managed by platform provisioning and are not shown in the owner dashboard.',
            'domain' => $domain,
            'has_domain' => $domain !== '',
            'can_provision' => $domain !== '' && (bool) data_get($mailcowProvisioningStatus, 'configured', false),
            'provisioning_config' => $mailcowProvisioningStatus,
            'suggested_reply_address' => $replyMailbox !== ''
                ? $replyMailbox
                : ($domain !== '' ? $defaultReplyLocalPart.'@'.$domain : ''),
            'dns' => [
                'domain' => $domain,
                'records' => $dnsRecords,
                'statuses' => $dnsStatuses,
                'description' => $domain !== ''
                    ? 'Publish these records at the DNS host for '.$domain.'.'
                    : 'Add a custom domain before publishing Mailcow DNS records.',
            ],
            'nameserver_verification' => [
                'status' => $this->firstFilledString(data_get($nameserverVerification, 'status'), 'not_checked'),
                'ready' => (bool) data_get($nameserverVerification, 'ready', false),
                'nameservers' => $verifiedNameservers,
                'message' => $this->firstFilledString(data_get($nameserverVerification, 'message')),
                'checked_at' => $this->firstFilledString(data_get($nameserverVerification, 'checked_at')),
            ],
            'inbox' => [
                'configured' => $replyMailbox !== '',
                'status' => $this->mailcowStatusLabel($this->firstFilledString(data_get($provisioning, 'status'))),
                'address' => $replyMailbox,
                'domain' => $domain,
                'catch_all_address' => $catchAllAddress,
                'catch_all_target' => $catchAllTarget,
                'imap' => [
                    'host' => $inboundHost,
                    'port' => 993,
                    'security' => 'SSL/TLS',
                    'username' => $replyMailbox,
                ],
            ],
            'outbox' => [
                'configured' => $senderAddress !== '',
                'status' => $this->mailcowStatusLabel($outboxStatus),
                'address' => $senderAddress,
                'smtp' => [
                    'host' => $smtpHost,
                    'port' => $smtpPort,
                    'security' => $this->mailcowSmtpSecurityLabel($smtpScheme, $smtpPort),
                    'username' => $smtpUsername,
                ],
            ],
        ];
    }

    public function provisionMailcowInbox(
        Request $request,
        MailcowProvisioningService $mailcowProvisioning,
    ): RedirectResponse {
        $user = $request->user();
        if (! $user || ! $user->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail((int) $user->gym_id);
        $domain = $this->normalizeTenantHost((string) ($gym->custom_domain ?? ''));
        if ($domain === '' || ! $this->isValidMailcowDomain($domain)) {
            return redirect()->route('settings.integrations')
                ->with('error', 'Add a valid custom domain before provisioning the Mailcow inbox.');
        }

        $mailcowConfigurationStatus = $mailcowProvisioning->configurationStatus();
        if (! (bool) data_get($mailcowConfigurationStatus, 'configured', false)) {
            return redirect()->route('settings.integrations')
                ->with('error', (string) data_get(
                    $mailcowConfigurationStatus,
                    'message',
                    'Mailcow API provisioning is not configured.'
                ));
        }

        $validated = $request->validate([
            'mailcow_reply_address' => ['nullable', 'string', 'max:254'],
        ]);
        $replyLocalPart = $this->mailcowReplyLocalPartFromInput(
            $validated['mailcow_reply_address'] ?? null,
            $domain
        );

        $result = $mailcowProvisioning->provisionTenantDomain($gym, $replyLocalPart);
        $status = (string) ($result['status'] ?? '');
        $message = trim((string) ($result['message'] ?? ''));

        if ($status !== 'provisioned') {
            return redirect()->route('settings.integrations')
                ->with('error', $message !== ''
                    ? 'Mailcow inbox provisioning did not complete: '.$message
                    : 'Mailcow inbox provisioning did not complete.');
        }

        return redirect()->route('settings.integrations')
            ->with('success', 'Mailcow inbox provisioned for '.$domain.'.');
    }

    public function verifyMailcowNameservers(
        Request $request,
        DnsRecordInspector $dnsRecordInspector,
    ): RedirectResponse {
        $user = $request->user();
        if (! $user || ! $user->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail((int) $user->gym_id);
        $domain = $this->normalizeTenantHost((string) ($gym->custom_domain ?? ''));
        if ($domain === '' || ! $this->isValidMailcowDomain($domain)) {
            return redirect()->route('settings.integrations')
                ->with('error', 'Add a valid custom domain before verifying nameservers.');
        }

        $mailcowSettings = $this->mailcowEmailSettingsForGym($gym);
        $dnsRecords = is_array(data_get($mailcowSettings, 'dns.records'))
            ? data_get($mailcowSettings, 'dns.records')
            : [];

        try {
            $nameservers = $dnsRecordInspector->nameserversFor($domain);
            $nameserverMessage = $nameservers === []
                ? 'No public nameservers were found for '.$domain.'.'
                : 'Resolved '.count($nameservers).' public nameserver'.(count($nameservers) === 1 ? '' : 's').' for '.$domain.'.';
        } catch (\Throwable $e) {
            $nameservers = [];
            $nameserverMessage = 'Nameserver lookup failed: '.$e->getMessage();
        }

        $dnsStatus = $dnsRecordInspector->inspect($domain, $dnsRecords);
        $dnsReady = (bool) data_get($dnsStatus, 'ready', false);
        $dnsMessage = $this->firstFilledString(data_get($dnsStatus, 'message'));
        $ready = $nameservers !== [] && $dnsReady;
        $message = match (true) {
            $ready => $this->firstFilledString($dnsMessage, $nameserverMessage),
            $nameservers === [] => $nameserverMessage,
            default => $this->firstFilledString($dnsMessage, $nameserverMessage),
        };

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'mailcow.nameserver_verification', [
            'domain' => $domain,
            'status' => $ready ? 'verified' : 'pending',
            'ready' => $ready,
            'nameservers' => $nameservers,
            'message' => $message,
            'dns_ready' => $dnsReady,
            'dns_message' => $dnsMessage,
            'dns_statuses' => is_array(data_get($dnsStatus, 'statuses')) ? array_values(data_get($dnsStatus, 'statuses')) : [],
            'missing_records' => is_array(data_get($dnsStatus, 'missing_records')) ? array_values(data_get($dnsStatus, 'missing_records')) : [],
            'checked_at' => now()->toIso8601String(),
        ]);
        $gym->forceFill(['settings' => $settings])->save();

        return redirect()->route('settings.integrations')
            ->with($ready ? 'success' : 'warning', 'Nameserver verification complete for '.$domain.'. '.$message);
    }

    private function mailcowReplyLocalPartFromInput(mixed $value, string $domain): ?string
    {
        $replyAddress = mb_strtolower(trim((string) $value));
        if ($replyAddress === '') {
            return null;
        }

        $localPart = $replyAddress;
        if (str_contains($replyAddress, '@')) {
            [$localPart, $replyDomain] = explode('@', $replyAddress, 2);
            $replyDomain = $this->normalizeTenantHost($replyDomain);

            if ($replyDomain !== $domain) {
                throw ValidationException::withMessages([
                    'mailcow_reply_address' => 'The Mailcow reply address must use '.$domain.'.',
                ]);
            }
        }

        $localPart = mb_strtolower(trim($localPart));
        if (! preg_match('/^[a-z0-9]{1,60}$/', $localPart)) {
            throw ValidationException::withMessages([
                'mailcow_reply_address' => 'Use only letters and numbers before @'.$domain.'.',
            ]);
        }

        return $localPart;
    }

    private function isValidMailcowDomain(string $domain): bool
    {
        return (bool) preg_match(
            '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/',
            $domain
        );
    }

    private function firstFilledString(mixed ...$values): string
    {
        foreach ($values as $value) {
            $value = trim((string) ($value ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function hostFromUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? trim($host) : '';
    }

    private function mailcowStatusLabel(string $status): string
    {
        return match (strtolower(trim($status))) {
            'provisioned' => 'Provisioned by Mailcow',
            'failed' => 'Needs attention',
            'skipped' => 'Not provisioned',
            default => 'Pending setup',
        };
    }

    private function mailcowSmtpSecurityLabel(string $scheme, int $port): string
    {
        $scheme = strtolower(trim($scheme));

        if (in_array($scheme, ['smtps', 'ssl', 'tls'], true) || $port === 465) {
            return 'SSL/TLS';
        }

        return 'STARTTLS';
    }

    private function consumeGoCardlessCallbackResult(Request $request): ?RedirectResponse
    {
        $result = strtolower(trim($this->scalarInput($request, GoCardlessConnectionController::CALLBACK_RESULT_QUERY_KEY)));
        if (! in_array($result, ['success', 'error'], true)) {
            return null;
        }

        $message = trim($this->scalarInput($request, GoCardlessConnectionController::CALLBACK_MESSAGE_QUERY_KEY));
        if ($message === '') {
            $message = $result === 'success'
                ? 'GoCardless connected successfully.'
                : 'GoCardless connection could not be completed. Please retry.';
        }

        $query = $request->query();
        unset(
            $query[GoCardlessConnectionController::CALLBACK_RESULT_QUERY_KEY],
            $query[GoCardlessConnectionController::CALLBACK_MESSAGE_QUERY_KEY]
        );

        return redirect()
            ->route('settings.integrations', $query)
            ->with($result === 'success' ? 'success' : 'error', $message);
    }

    private function consumeStripeCallbackResult(Request $request): ?RedirectResponse
    {
        $result = strtolower(trim($this->scalarInput($request, StripeConnectionController::CALLBACK_RESULT_QUERY_KEY)));
        if (! in_array($result, ['success', 'error'], true)) {
            return null;
        }

        $message = trim($this->scalarInput($request, StripeConnectionController::CALLBACK_MESSAGE_QUERY_KEY));
        if ($message === '') {
            $message = $result === 'success'
                ? 'Stripe connected successfully.'
                : 'Stripe connection could not be completed. Please retry.';
        }

        $query = $request->query();
        unset(
            $query[StripeConnectionController::CALLBACK_RESULT_QUERY_KEY],
            $query[StripeConnectionController::CALLBACK_MESSAGE_QUERY_KEY]
        );

        return redirect()
            ->route('settings.integrations', $query)
            ->with($result === 'success' ? 'success' : 'error', $message);
    }

    /**
     * @return array{label: string, state: string, reason: ?string}
     */
    protected function buildPaymentSurfaceBadge(
        PaymentMethodAvailabilityService $paymentAvailability,
        Gym $gym,
        string $surface,
        string $method,
        string $label,
    ): array {
        $available = $paymentAvailability->methodIsAvailable($gym, $surface, $method);

        return [
            'label' => $label,
            'state' => $available ? 'supported' : 'unsupported',
            'reason' => $available ? null : $paymentAvailability->reasonUnavailable($gym, $surface, $method),
        ];
    }

    /**
     * Update biometric engine settings for this gym.
     *
     * This supports Cloudflare Tunnel (recommended) or any other reachable URL.
     * Stored per-gym in gyms.settings so multi-tenant SaaS can point different gyms
     * at different on-prem engines.
     */
    public function updateBiometric(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        return redirect()
            ->route('settings.integrations')
            ->with('error', 'Biometric Service Engine settings are managed by platform support.');
    }

    /**
     * Update Stripe billing settings for this gym.
     */
    public function updateStripe(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'publishable_key' => ['nullable', 'string', 'max:255'],
            'secret_key' => ['nullable', 'string', 'max:255'],
            'webhook_secret' => ['nullable', 'string', 'max:255'],
        ]);

        $settings = $gym->settings ?? [];
        data_set($settings, 'billing.stripe.enabled', (bool) ($validated['enabled'] ?? false));
        data_set($settings, 'billing.stripe.publishable_key', $validated['publishable_key'] ?: null);
        data_set($settings, 'billing.stripe.secret_key', $validated['secret_key'] ?: null);
        data_set($settings, 'billing.stripe.webhook_secret', $validated['webhook_secret'] ?: null);

        $gym->update([
            'settings' => $settings,
        ]);

        return back()->with('success', 'Stripe billing settings updated.');
    }

    /**
     * Update Stripe integration settings for this gym.
     */
    public function updateStripeIntegration(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'secret' => ['nullable', 'string', 'max:255'],
            'environment' => ['nullable', 'string', Rule::in(['sandbox', 'live'])],
        ]);

        $settings = $gym->settings ?? [];
        $enabled = array_key_exists('enabled', $validated)
            ? (bool) $validated['enabled']
            : (bool) $gym->getSetting('integrations.stripe.enabled', true);
        data_set($settings, 'integrations.stripe.enabled', $enabled);
        data_set($settings, 'payments.providers.stripe.enabled', $enabled);
        $this->syncRemoteProviderSurfaceMethods(
            $settings,
            'stripe',
            $enabled,
            app(PaymentMethodAvailabilityService::class)->legacyRemoteSurfaceMethods($gym)
        );
        if (array_key_exists('secret', $validated)) {
            data_set($settings, 'integrations.stripe.secret', $validated['secret'] ?: null);
        }
        data_set(
            $settings,
            'integrations.stripe.environment',
            $this->normalizeIntegrationEnvironment((string) ($validated['environment'] ?? $gym->getSetting('integrations.stripe.environment', 'sandbox')))
        );

        $gym->update([
            'settings' => $settings,
        ]);

        return back()->with('success', 'Stripe integration settings updated.');
    }

    /**
     * Update GoCardless integration settings for this gym.
     */
    public function updateGoCardlessIntegration(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'enabled' => ['nullable', 'boolean'],
        ]);

        $settings = $gym->settings ?? [];
        $enabled = array_key_exists('enabled', $validated)
            ? (bool) $validated['enabled']
            : (bool) data_get($gym->settings, 'payments.providers.gocardless.enabled', false);
        data_set($settings, 'integrations.gocardless.enabled', $enabled);
        data_set($settings, 'payments.providers.gocardless.enabled', $enabled);
        $this->syncRemoteProviderSurfaceMethods(
            $settings,
            'gocardless',
            $enabled,
            app(PaymentMethodAvailabilityService::class)->legacyRemoteSurfaceMethods($gym)
        );

        $gym->update([
            'settings' => $settings,
        ]);

        return back()->with('success', 'GoCardless integration settings updated.');
    }

    /**
     * Save the measurement ID for the gym's own Google Analytics tag. An empty
     * value removes the tag from the gym's website.
     */
    public function updateGoogleAnalyticsIntegration(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'google_analytics_measurement_id' => ['nullable', 'string', 'max:32', 'regex:'.GoogleAnalyticsTag::MEASUREMENT_ID_RULE],
        ], [
            'google_analytics_measurement_id.regex' => __('pages/settings_integrations.google_analytics.invalid'),
        ]);

        $measurementId = GoogleAnalyticsTag::normalizeMeasurementId($validated['google_analytics_measurement_id'] ?? '');

        $settings = $gym->settings ?? [];
        data_set($settings, GoogleAnalyticsTag::GYM_MEASUREMENT_ID_SETTING, $measurementId !== '' ? $measurementId : null);

        $gym->update([
            'settings' => $settings,
        ]);

        return redirect()
            ->route('settings.integrations')
            ->with('success', __($measurementId !== ''
                ? 'pages/settings_integrations.google_analytics.saved'
                : 'pages/settings_integrations.google_analytics.removed'));
    }

    /**
     * Update PayPal integration settings for this gym.
     */
    public function updatePayPalIntegration(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'client_id' => ['nullable', 'string', 'max:255'],
            'secret' => ['nullable', 'string', 'max:255'],
            'environment' => ['nullable', 'string', Rule::in(['sandbox', 'live'])],
        ]);

        $settings = $gym->settings ?? [];
        data_set($settings, 'integrations.paypal.enabled', (bool) ($validated['enabled'] ?? false));
        // Member Payments stores this one as well and checkout reads it
        // first, so the switch here has to keep it in step.
        data_set($settings, 'payments.providers.paypal.enabled', (bool) ($validated['enabled'] ?? false));
        // The form always sends both key fields, empty when the owner cleared
        // them. A request without them (only the switch) keeps the saved keys.
        foreach (['client_id', 'secret'] as $field) {
            if (array_key_exists($field, $validated)) {
                data_set($settings, 'integrations.paypal.'.$field, $validated[$field] ?: null);
            }
        }
        data_set(
            $settings,
            'integrations.paypal.environment',
            $this->normalizeIntegrationEnvironment((string) ($validated['environment'] ?? $gym->getSetting('integrations.paypal.environment', 'sandbox')))
        );

        $gym->update([
            'settings' => $settings,
        ]);

        return back()->with('success', 'PayPal integration settings updated.');
    }

    /**
     * Run a connectivity check for the gym's Stripe integration.
     */
    public function testStripeIntegration(Request $request, StripePartnerService $stripePartnerService): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        try {
            $this->assertStripeGymHostedOnCurrentNode($gym);
        } catch (RuntimeException $e) {
            return redirect()->route('settings.integrations')->with('error', $e->getMessage());
        }

        $connection = GymPaymentConnection::findForGym($gym->id, 'stripe');
        if (! $connection || $connection->status !== 'connected') {
            return redirect()->route('settings.integrations')
                ->with('error', 'Stripe test failed: connect this gym account first.');
        }

        $environment = $this->normalizeIntegrationEnvironment((string) $connection->environment);

        // An account the platform created has no access token: the platform
        // key reads it and charges it. It is tested by reading the account
        // back with that key, and is never told to reconnect, which would
        // send the owner through OAuth and could swap the account.
        $platformManaged = StripeConnectedAccountService::isPlatformManaged($connection);
        if ($platformManaged) {
            try {
                $connection = app(StripeConnectedAccountService::class)->readAccountStatus($connection);
            } catch (StripeApiConnectionException) {
                return redirect()->route('settings.integrations')
                    ->with('error', 'Stripe test failed: unable to reach Stripe API.');
            } catch (StripeApiErrorException $e) {
                $errorMessage = trim((string) ($e->getError()?->message ?? $e->getMessage()));

                return redirect()->route('settings.integrations')
                    ->with('error', 'Stripe test failed: '.($errorMessage !== '' ? $errorMessage : 'Stripe rejected the request.'));
            } catch (\Throwable) {
                return redirect()->route('settings.integrations')
                    ->with('error', 'Stripe test failed: unable to reach Stripe API.');
            }
        } else {
            $connection = $stripePartnerService->refreshConnectionVerificationStatus($connection);
        }

        $verification = $stripePartnerService->connectionVerificationSummary($connection);

        if (! (bool) ($verification['is_ready_for_payments'] ?? false)) {
            $message = trim((string) ($verification['message'] ?? ''));
            $onboardingUrl = trim((string) ($verification['onboarding_url'] ?? ''));
            if ($message === '') {
                $message = 'Stripe account setup is incomplete.';
            }
            if ($onboardingUrl !== '') {
                $message .= ' Complete setup in Stripe: '.$onboardingUrl;
            }

            return redirect()->route('settings.integrations')
                ->with('error', 'Stripe test failed: '.$message);
        }

        if ($platformManaged) {
            return redirect()->route('settings.integrations')->with(
                'success',
                'Stripe test passed for connected account '.trim((string) $connection->provider_account_id).' in '.strtoupper($environment).' mode. Charges: enabled. Payouts: enabled. Details submitted: yes.'
            );
        }

        $accessToken = trim((string) ($connection->access_token ?? ''));
        if ($accessToken === '') {
            return redirect()->route('settings.integrations')
                ->with('error', 'Stripe test failed: connected account token is missing. Reconnect Stripe for this gym.');
        }

        try {
            $response = Http::acceptJson()
                ->timeout(12)
                ->withToken($accessToken)
                ->get('https://api.stripe.com/v1/account');
        } catch (\Throwable) {
            return redirect()->route('settings.integrations')
                ->with('error', 'Stripe test failed: unable to reach Stripe API.');
        }

        if (! $response->ok()) {
            $errorMessage = trim((string) ($response->json('error.message') ?? ''));
            $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';
            if (in_array($response->status(), [401, 403], true)) {
                $suffix .= ' The stored connection no longer works — reconnect Stripe for this gym.';
            }

            return redirect()->route('settings.integrations')
                ->with('error', 'Stripe test failed: HTTP '.$response->status().'.'.$suffix);
        }

        $payload = $response->json();
        $payload = is_array($payload) ? $payload : [];
        $accountId = trim((string) ($payload['id'] ?? $connection->provider_account_id ?? ''));
        $storedAccountId = trim((string) ($connection->provider_account_id ?? ''));
        if ($storedAccountId !== '' && $accountId !== '' && ! hash_equals($storedAccountId, $accountId)) {
            return redirect()->route('settings.integrations')
                ->with('error', 'Stripe test failed: connected token account mismatch. Stored account '.$storedAccountId.', Stripe returned '.$accountId.'. Reconnect Stripe for this gym.');
        }

        $chargesEnabled = (bool) ($payload['charges_enabled'] ?? false);
        $payoutsEnabled = (bool) ($payload['payouts_enabled'] ?? false);
        $detailsSubmitted = (bool) ($payload['details_submitted'] ?? false);

        if (! $chargesEnabled || ! $payoutsEnabled || ! $detailsSubmitted) {
            return redirect()->route('settings.integrations')
                ->with('error', 'Stripe test failed: connected account onboarding is incomplete.');
        }

        return redirect()->route('settings.integrations')->with(
            'success',
            'Stripe test passed for connected account '.$accountId.' in '.strtoupper($environment).' mode. Charges: enabled. Payouts: enabled. Details submitted: yes.'
        );
    }

    /**
     * Run a connectivity check for the gym's PayPal integration.
     */
    public function testPayPalIntegration(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        $clientId = trim((string) $gym->getSetting('integrations.paypal.client_id', ''));
        $secret = trim((string) $gym->getSetting('integrations.paypal.secret', ''));
        $environment = $this->normalizeIntegrationEnvironment((string) $gym->getSetting('integrations.paypal.environment', 'sandbox'));
        $baseUrl = $this->paypalBaseUrlForEnvironment($environment);

        if ($clientId === '' || $secret === '') {
            return redirect()->route('settings.integrations')
                ->with('error', 'PayPal test failed: both client ID and secret are required.');
        }
        if ($baseUrl === '') {
            return redirect()->route('settings.integrations')
                ->with('error', 'PayPal test failed: API base URL is not configured for this mode.');
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(12)
                ->withBasicAuth($clientId, $secret)
                ->post("{$baseUrl}/v1/oauth2/token", [
                    'grant_type' => 'client_credentials',
                ]);
        } catch (\Throwable) {
            return redirect()->route('settings.integrations')
                ->with('error', 'PayPal test failed: unable to reach PayPal API.');
        }

        if (! $response->successful()) {
            $errorMessage = trim((string) ($response->json('error_description') ?? $response->json('error') ?? ''));
            $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

            return redirect()->route('settings.integrations')
                ->with('error', 'PayPal test failed: HTTP '.$response->status().'.'.$suffix);
        }

        return redirect()->route('settings.integrations')->with(
            'success',
            'PayPal test passed in '.strtoupper($environment).' mode.'
        );
    }

    /**
     * Run a connectivity check for the gym's GoCardless integration.
     */
    public function testGoCardlessIntegration(Request $request, GoCardlessPartnerService $goCardlessPartnerService): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        try {
            $this->assertGoCardlessGymHostedOnCurrentNode($gym);
        } catch (RuntimeException $e) {
            return redirect()->route('settings.integrations')->with('error', $e->getMessage());
        }

        $connection = GymPaymentConnection::findForGym($gym->id, 'gocardless');

        if (! $connection || $connection->status !== 'connected') {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: connect this gym account first.');
        }

        $environment = $this->normalizeIntegrationEnvironment((string) $connection->environment);
        $accessToken = trim((string) ($connection->access_token ?? ''));
        if ($accessToken !== '' && trim((string) ($connection->provider_creditor_id ?? '')) === '') {
            $connection = $goCardlessPartnerService->ensureConnectionCreditorId($connection);
        }
        $connection = $goCardlessPartnerService->refreshConnectionVerificationStatus($connection);
        $verification = $goCardlessPartnerService->connectionVerificationSummary($connection);

        if (! (bool) ($verification['is_ready_for_payments'] ?? false)) {
            $status = trim((string) ($verification['status'] ?? ''));
            $message = trim((string) ($verification['message'] ?? ''));
            $onboardingUrl = trim((string) ($verification['onboarding_url'] ?? ''));
            if ($message === '') {
                $message = $status === GoCardlessPartnerService::CREDITOR_VERIFICATION_STATUS_IN_REVIEW
                    ? 'account verification is still in review.'
                    : 'account setup is incomplete.';
            }

            $suffix = $onboardingUrl !== '' ? ' Complete setup in GoCardless: '.$onboardingUrl : '';
            $message = rtrim($message, '.');

            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: '.$message.'.'.$suffix);
        }

        $creditorId = trim((string) ($connection->provider_creditor_id ?? ''));
        $baseUrl = $this->goCardlessApiBaseUrlForEnvironment($environment);

        if ($accessToken === '' || $creditorId === '') {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: connected account is missing token or creditor ID.');
        }
        if ($baseUrl === '') {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: API base URL is not configured for this mode.');
        }

        try {
            $response = Http::acceptJson()
                ->timeout(12)
                ->withToken($accessToken)
                ->withHeaders([
                    'GoCardless-Version' => '2015-07-06',
                ])
                ->get("{$baseUrl}/creditors/{$creditorId}");
        } catch (\Throwable) {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: unable to reach GoCardless API.');
        }

        if (! $response->ok()) {
            $errorMessage = trim((string) ($response->json('error.message') ?? $response->json('errors.0.message') ?? ''));
            $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: HTTP '.$response->status().'.'.$suffix);
        }

        $creditorPayload = $response->json('creditors');
        if (is_array($creditorPayload) && array_is_list($creditorPayload)) {
            $creditorPayload = $creditorPayload[0] ?? [];
        }
        $creditorPayload = is_array($creditorPayload) ? $creditorPayload : [];

        $verificationStatus = strtolower(trim((string) (
            data_get($creditorPayload, 'verification_status')
            ?? data_get($creditorPayload, 'verification.status')
            ?? ''
        )));
        $customPaymentPagesEnabled = $this->normalizeNullableBoolean(
            data_get($creditorPayload, 'custom_payment_pages_enabled')
        );
        if ($customPaymentPagesEnabled === null) {
            $customPaymentPagesEnabled = $this->normalizeNullableBoolean(
                data_get($creditorPayload, 'custom_payment_pages.enabled')
            );
        }
        [$schemeIdentifiersPresent, $schemeIdentifierTotal, $activeSchemeIdentifierCount] = $this->extractSchemeIdentifierStats($creditorPayload);

        if ($verificationStatus === 'action_required') {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: account setup is incomplete.');
        }

        if ($verificationStatus === 'in_review') {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: account verification is still in review.');
        }

        if ($verificationStatus === 'successful' && $customPaymentPagesEnabled === false) {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: account onboarding is still incomplete in GoCardless.');
        }

        if (
            $verificationStatus === 'successful'
            && $schemeIdentifiersPresent
            && $activeSchemeIdentifierCount <= 0
        ) {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: this account has no active Direct Debit scheme identifiers yet. Complete setup in GoCardless and retry.');
        }

        $creditorOrganisationId = trim((string) (
            data_get($creditorPayload, 'links.organisation')
            ?? data_get($creditorPayload, 'organisation')
            ?? data_get($creditorPayload, 'organisation_id')
            ?? ''
        ));
        $connectionOrganisationId = trim((string) ($connection->provider_organisation_id ?? ''));

        if (
            $creditorOrganisationId !== ''
            && $connectionOrganisationId !== ''
            && ! hash_equals($connectionOrganisationId, $creditorOrganisationId)
        ) {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: the connected token resolves to a different organisation than the one saved for this gym. Reconnect GoCardless for this gym.');
        }

        $duplicateCreditorRows = GymPaymentConnection::query()
            ->withoutGlobalScope('gym')
            ->where('provider', 'gocardless')
            ->where('provider_creditor_id', $creditorId)
            ->where('gym_id', '!=', $gym->id)
            ->get(['gym_id', 'status']);

        $duplicateConnectedCreditorCount = $duplicateCreditorRows
            ->filter(static fn (GymPaymentConnection $candidate): bool => (string) $candidate->status === 'connected')
            ->count();

        if ($duplicateConnectedCreditorCount > 0) {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: this creditor is already connected to another gym in the platform. Reconnect using the correct gym merchant account.');
        }

        if ($duplicateCreditorRows->isNotEmpty()) {
            return redirect()->route('settings.integrations')
                ->with('error', 'GoCardless test failed: this creditor was previously linked to another gym record in the platform. Disconnect and reconnect with the correct gym merchant account to restore a one-to-one mapping.');
        }

        $verificationLabel = $verificationStatus !== '' ? strtoupper($verificationStatus) : 'UNKNOWN';
        $customPagesLabel = match ($customPaymentPagesEnabled) {
            true => 'enabled',
            false => 'disabled',
            default => 'unknown',
        };
        $schemeIdentifiersLabel = $schemeIdentifiersPresent
            ? ($activeSchemeIdentifierCount.' active of '.$schemeIdentifierTotal)
            : 'unknown';
        $organisationLabel = $creditorOrganisationId !== ''
            ? $creditorOrganisationId
            : ($connectionOrganisationId !== '' ? $connectionOrganisationId : 'unknown');

        return redirect()->route('settings.integrations')->with(
            'success',
            'GoCardless test passed for creditor '.$creditorId.' (organisation '.$organisationLabel.') in '.strtoupper($environment).' mode. Verification: '.$verificationLabel.'. Custom payment pages: '.$customPagesLabel.'. Active scheme identifiers: '.$schemeIdentifiersLabel.'.'
        );
    }

    protected function normalizeNullableBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $creditorPayload
     * @return array{0: bool, 1: int, 2: int}
     */
    protected function extractSchemeIdentifierStats(array $creditorPayload): array
    {
        $schemeIdentifiers = data_get($creditorPayload, 'scheme_identifiers');
        if (! is_array($schemeIdentifiers)) {
            return [false, 0, 0];
        }

        if (! array_is_list($schemeIdentifiers)) {
            $schemeIdentifiers = [$schemeIdentifiers];
        }

        $total = count($schemeIdentifiers);
        $active = 0;

        foreach ($schemeIdentifiers as $identifier) {
            $status = strtolower(trim((string) data_get($identifier, 'status', 'active')));
            if ($status === '' || $status === 'active') {
                $active++;
            }
        }

        return [true, $total, $active];
    }

    protected function normalizeIntegrationEnvironment(string $value, string $default = 'sandbox'): string
    {
        $normalized = strtolower(trim($value));

        return in_array($normalized, ['sandbox', 'live'], true) ? $normalized : $default;
    }

    /**
     * Keep the website, member portal and kiosk registration methods aligned
     * with provider toggles.
     *
     * A surface with no saved list offers $unsavedMethods, so the first list
     * written for it starts from those. Starting from nothing dropped the
     * other connected provider from the website and member portal.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<int, string>  $unsavedMethods
     */
    protected function syncRemoteProviderSurfaceMethods(array &$settings, string $provider, bool $enabled, array $unsavedMethods = []): void
    {
        foreach ([PaymentSurface::PUBLIC_WEBSITE, PaymentSurface::MEMBER_PORTAL] as $surface) {
            $path = 'payments.surfaces.'.$surface.'.methods';
            $current = data_get($settings, $path);
            $methods = $unsavedMethods;

            if (is_array($current)) {
                $methods = [];
                foreach ($current as $method) {
                    $normalized = strtolower(trim((string) $method));
                    if ($normalized !== '') {
                        $methods[] = $normalized;
                    }
                }
            }

            if ($enabled) {
                $methods[] = $provider;
            } else {
                $methods = array_values(array_filter(
                    $methods,
                    static fn (string $method): bool => $method !== $provider
                ));
            }

            $methods = array_values(array_unique($methods));

            if ($methods === [] && ! is_array($current) && ! $enabled) {
                continue;
            }

            data_set($settings, $path, $methods);
        }

        // Member Payments and Finance > Payments store the kiosk registration
        // options as well. Once they have, the switch here moves them too, or
        // a provider turned on here would stay off on the kiosk. A gym that
        // never saved them keeps using its terminal settings.
        $kioskPath = 'payments.surfaces.'.PaymentSurface::KIOSK_REGISTRATION.'.methods';
        $kioskMethods = data_get($settings, $kioskPath);
        if (is_array($kioskMethods)) {
            $kioskMethod = $provider === 'stripe' ? 'card_present' : 'gocardless_handoff';
            $kioskMethods = array_values(array_filter(
                $kioskMethods,
                static fn ($method): bool => $method !== $kioskMethod
            ));
            if ($enabled) {
                $kioskMethods[] = $kioskMethod;
            }

            data_set($settings, $kioskPath, $kioskMethods);
        }

        $handoffPath = 'payments.surfaces.'.PaymentSurface::KIOSK_REGISTRATION.'.phone_handoff.gocardless';
        if ($provider === 'gocardless' && data_get($settings, $handoffPath) !== null) {
            data_set($settings, $handoffPath, $enabled);
        }
    }

    protected function assertStripeGymHostedOnCurrentNode(Gym $gym): void
    {
        $nodeRole = (string) config('cluster.node_role', 'admin');
        if ($nodeRole === 'admin') {
            if ($gym->server_node_id !== null) {
                throw new RuntimeException(
                    'Stripe test is blocked: this gym is assigned to a client node. Run the test from the hosting node.'
                );
            }

            return;
        }

        $currentNodeUuid = trim((string) config('cluster.node_id', ''));
        if ($currentNodeUuid === '') {
            throw new RuntimeException(
                'Stripe test is blocked: CLUSTER_NODE_ID is missing on this node.'
            );
        }

        $currentNode = ServerNode::query()
            ->where('uuid', $currentNodeUuid)
            ->where('is_admin_node', false)
            ->first();

        if (! $currentNode) {
            throw new RuntimeException(
                'Stripe test is blocked: this node is missing from the server registry.'
            );
        }

        if ($gym->server_node_id === null) {
            throw new RuntimeException(
                'Stripe test is blocked: this gym is not assigned to a hosting node.'
            );
        }

        if ((int) $gym->server_node_id !== (int) $currentNode->id) {
            throw new RuntimeException(
                'Stripe test is blocked: this gym is assigned to a different node than the current server.'
            );
        }
    }

    protected function assertGoCardlessGymHostedOnCurrentNode(Gym $gym): void
    {
        $nodeRole = (string) config('cluster.node_role', 'admin');
        if ($nodeRole === 'admin') {
            if ($gym->server_node_id !== null) {
                throw new RuntimeException(
                    'GoCardless test is blocked: this gym is assigned to a client node. Run the test from the hosting node.'
                );
            }

            return;
        }

        $currentNodeUuid = trim((string) config('cluster.node_id', ''));
        if ($currentNodeUuid === '') {
            throw new RuntimeException(
                'GoCardless test is blocked: CLUSTER_NODE_ID is missing on this node.'
            );
        }

        $currentNode = ServerNode::query()
            ->where('uuid', $currentNodeUuid)
            ->where('is_admin_node', false)
            ->first();

        if (! $currentNode) {
            throw new RuntimeException(
                'GoCardless test is blocked: this node is missing from the server registry.'
            );
        }

        if ($gym->server_node_id === null) {
            throw new RuntimeException(
                'GoCardless test is blocked: this gym is not assigned to a hosting node.'
            );
        }

        if ((int) $gym->server_node_id !== (int) $currentNode->id) {
            throw new RuntimeException(
                'GoCardless test is blocked: this gym is assigned to a different node than the current server.'
            );
        }
    }

    protected function paypalBaseUrlForEnvironment(string $environment): string
    {
        $defaultBaseUrl = trim((string) config('services.paypal.base_url', ''));
        $sandboxUrl = trim((string) config('services.paypal.base_url_sandbox', $defaultBaseUrl !== '' ? $defaultBaseUrl : 'https://api-m.sandbox.paypal.com'));
        $liveUrl = trim((string) config('services.paypal.base_url_live', $defaultBaseUrl !== '' ? $defaultBaseUrl : 'https://api-m.paypal.com'));

        return $environment === 'live' ? $liveUrl : $sandboxUrl;
    }

    protected function goCardlessApiBaseUrlForEnvironment(string $environment): string
    {
        $sandboxUrl = trim((string) config('services.gocardless.api_base_sandbox', 'https://api-sandbox.gocardless.com'));
        $liveUrl = trim((string) config('services.gocardless.api_base_live', 'https://api.gocardless.com'));

        return $environment === 'live' ? $liveUrl : $sandboxUrl;
    }

    /**
     * Display staff settings.
     */
    public function staff(Request $request, StaffDirectoryPayload $payload): View
    {
        $viewer = $request->user();

        if ($viewer->cannot('manage-staff-directory')) {
            abort(403, 'Gym owner access required.');
        }

        $gymId = $viewer->gym_id;
        TenantContext::applyGymTimezoneByGymId((int) $gymId);

        $staffPayload = $payload->build($viewer);

        // Retained for anything still reading the old view variables.
        $staff = User::where('gym_id', $gymId)
            ->whereIn('role', [
                User::ROLE_GYM_OWNER,
                User::ROLE_GYM_MANAGER,
                User::ROLE_GYM_FRONT_DESK,
                User::ROLE_GYM_COACH,
            ])
            ->orderBy('role')
            ->orderBy('first_name')
            ->get();

        $pendingInvitations = StaffInvitation::query()
            ->where('gym_id', $gymId)
            ->pending()
            ->orderByDesc('id')
            ->get();

        $inviteEmailLogs = EmailLog::query()
            ->where('gym_id', $gymId)
            ->where('email_type', EmailLog::TYPE_STAFF_INVITE)
            ->orderByDesc('id')
            ->limit(20)
            ->get();
        $logs = $inviteEmailLogs;

        $roleOptions = User::ownerAssignableStaffRoles();

        return view('settings.staff', compact(
            'staffPayload',
            'staff',
            'pendingInvitations',
            'inviteEmailLogs',
            'logs',
            'roleOptions'
        ));
    }

    /**
     * JSON slice behind the staff activity tab.
     */
    public function staffActivity(Request $request, StaffDirectoryPayload $payload): JsonResponse
    {
        $viewer = $request->user();

        if ($viewer->cannot('manage-staff-directory')) {
            abort(403, 'Gym owner access required.');
        }

        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return response()->json($payload->activity($viewer, $request->query()));
    }

    /**
     * Invite new staff member.
     */
    public function inviteStaff(Request $request): RedirectResponse|JsonResponse
    {
        if ($request->user()->cannot('manage-staff-directory')) {
            abort(403, 'Gym owner access required.');
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        $assignableRoles = array_keys(User::ownerAssignableStaffRoles());

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'role' => ['required', Rule::in($assignableRoles)],
        ]);

        $validated['email'] = mb_strtolower(trim((string) $validated['email']));

        $existingUser = User::query()
            ->where('gym_id', $gym->id)
            ->whereRaw('LOWER(email) = ?', [$validated['email']])
            ->whereNull('deleted_at')
            ->exists();

        if ($existingUser) {
            return $this->staffActionResponse($request, 'error', 'A user with this email already exists in your gym.');
        }

        $maxTrainers = $gym->packageLimit('max_trainers');
        if ($validated['role'] === User::ROLE_GYM_COACH && $maxTrainers !== null) {
            $currentTrainers = User::query()
                ->where('gym_id', $gym->id)
                ->where('role', User::ROLE_GYM_COACH)
                ->count();

            if ($currentTrainers >= $maxTrainers) {
                return $this->staffActionResponse($request, 'error', "This gym has reached its package limit of {$maxTrainers} trainer account(s). Please upgrade your plan.");
            }

            // Open coach invites hold a seat too: accepting one creates the
            // coach without asking the owner again, so counting only coach
            // accounts let a gym at 9 of 10 send five invites and end on 14.
            // The invite being replaced for this same address is not counted.
            if ($currentTrainers + $this->openCoachInvitesCount($gym->id, $validated['email']) >= $maxTrainers) {
                return $this->staffActionResponse($request, 'error', $this->coachSeatsTakenMessage($maxTrainers));
            }
        }

        // A switched-off invite email is dropped without an error, and the
        // email is the only way to get the accept link. Say so and change
        // nothing, rather than report an invite that never arrives.
        if ($this->staffInviteEmailSwitchedOff()) {
            return $this->staffActionResponse($request, 'error', $this->staffInviteEmailSwitchedOffMessage());
        }

        $plainToken = StaffInvitation::generateToken();
        $expiresAt = $this->staffInviteExpiresAt();
        $tokenHash = StaffInvitation::hashToken($plainToken);

        $existingInvitation = StaffInvitation::query()
            ->where('gym_id', $gym->id)
            ->pending()
            ->whereRaw('LOWER(email) = ?', [$validated['email']])
            ->latest('id')
            ->first();

        if ($existingInvitation) {
            $existingInvitation->forceFill([
                'invited_by_user_id' => $request->user()->id,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'role' => $validated['role'],
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
                'last_sent_at' => now(),
            ])->save();

            $invitation = $existingInvitation;
        } else {
            $invitation = StaffInvitation::create([
                'gym_id' => $gym->id,
                'invited_by_user_id' => $request->user()->id,
                'email' => $validated['email'],
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'role' => $validated['role'],
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
                'last_sent_at' => now(),
            ]);
        }

        $this->dispatchStaffInvitationEmail($request, $gym, $invitation, $plainToken);

        return $this->staffActionResponse($request, 'success', 'Staff invitation sent. The recipient must accept it before the expiry time.');
    }

    /**
     * Update staff member role.
     */
    public function updateStaff(Request $request, User $user): RedirectResponse|JsonResponse
    {
        if ($request->user()->cannot('manage-staff-directory')) {
            abort(403, 'Gym owner access required.');
        }

        if ($user->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        if ($user->role === User::ROLE_GYM_OWNER) {
            return $this->staffActionResponse($request, 'error', 'Cannot change the gym owner role.');
        }

        $assignableRoles = array_keys(User::ownerAssignableStaffRoles());

        $validated = $request->validate([
            'role' => ['required', Rule::in($assignableRoles)],
        ]);

        if ($validated['role'] === User::ROLE_GYM_COACH && $user->role !== User::ROLE_GYM_COACH) {
            $gym = Gym::findOrFail($request->user()->gym_id);
            $maxTrainers = $gym->packageLimit('max_trainers');

            if ($maxTrainers !== null) {
                $currentTrainers = User::where('gym_id', $gym->id)
                    ->where('role', User::ROLE_GYM_COACH)
                    ->count();

                if ($currentTrainers >= $maxTrainers) {
                    return $this->staffActionResponse($request, 'error', "This gym has reached its package limit of {$maxTrainers} trainer account(s). Please upgrade your plan.");
                }
            }
        }

        $hadReports = $user->hasDashboardCapability('reports.view');

        \Illuminate\Support\Facades\DB::transaction(function () use ($user, $validated, $hadReports): void {
            $user->update($validated);

            // A manager moved to coach or front desk loses the Reports page,
            // so their scheduled report emails stop with it.
            if ($hadReports && ! $user->hasDashboardCapability('reports.view')) {
                app(\App\Services\Reports\GymReportScheduleAccess::class)->retireFor($user);
            }
        });

        return $this->staffActionResponse($request, 'success', 'Staff role updated.');
    }

    /**
     * Remove staff member.
     */
    public function removeStaff(Request $request, User $user): RedirectResponse|JsonResponse
    {
        if ($request->user()->cannot('manage-staff-directory')) {
            abort(403, 'Gym owner access required.');
        }

        if ($user->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        // Cannot remove self
        if ($user->id === $request->user()->id) {
            return $this->staffActionResponse($request, 'error', 'You cannot remove yourself.');
        }

        // Cannot remove gym owner
        if ($user->role === 'gym_owner') {
            return $this->staffActionResponse($request, 'error', 'Cannot remove the gym owner.');
        }

        $uncovered = \Illuminate\Support\Facades\DB::transaction(function () use ($user): int {
            $user->delete();

            // Scheduled reports carry member emails and takings. Without this
            // a removed manager kept getting them after losing all access.
            app(\App\Services\Reports\GymReportScheduleAccess::class)->retireFor($user);

            return $this->unassignRemovedStaffFromClasses($user);
        });

        $message = match (true) {
            $uncovered === 1 => 'Staff member removed. 1 upcoming class now has no coach.',
            $uncovered > 1 => 'Staff member removed. '.$uncovered.' upcoming classes now have no coach.',
            default => 'Staff member removed.',
        };

        return $this->staffActionResponse($request, 'success', $message);
    }

    /**
     * Take a removed staff member off the classes they were due to teach, and
     * return how many upcoming sessions are left with no coach.
     *
     * Removing staff only soft-deletes the account, so the users foreign key
     * never clears these. Every upcoming session, members already booked,
     * kept pointing at someone who can no longer teach it: members and the
     * website showed no coach, and the staff page still counted the class as
     * covered. Past sessions keep the name, as a record of who taught them.
     */
    private function unassignRemovedStaffFromClasses(User $user): int
    {
        $gymId = (int) $user->gym_id;
        $userId = (int) $user->id;

        // Session times are the gym's own clock time.
        TenantContext::applyGymTimezoneByGymId($gymId);

        $uncovered = 0;

        \App\Models\ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->where('starts_at', '>', now())
            ->where(function ($query) use ($userId): void {
                $query->where('trainer_id', $userId)
                    ->orWhere('substitute_trainer_id', $userId);
            })
            ->get()
            ->each(function (\App\Models\ClassSchedule $schedule) use ($userId, &$uncovered): void {
                $changes = [];

                if ((int) $schedule->trainer_id === $userId) {
                    $changes['trainer_id'] = null;
                }

                if ((int) $schedule->substitute_trainer_id === $userId) {
                    $changes['substitute_trainer_id'] = null;
                    $changes['is_substitute'] = false;
                }

                // Saved one by one so the timetable and dashboard caches clear.
                $schedule->update($changes);

                if ($schedule->status !== 'cancelled'
                    && $schedule->trainer_id === null
                    && $schedule->substitute_trainer_id === null) {
                    $uncovered++;
                }
            });

        // New sessions of these class types would start with them as coach.
        GymClass::query()
            ->where('gym_id', $gymId)
            ->where('default_trainer_id', $userId)
            ->get()
            ->each(fn (GymClass $class) => $class->update(['default_trainer_id' => null]));

        return $uncovered;
    }

    /**
     * Resend invitation email for a pending staff invitation.
     */
    public function resendStaffInvite(Request $request, StaffInvitation $staffInvitation): RedirectResponse|JsonResponse
    {
        if ($request->user()->cannot('manage-staff-directory')) {
            abort(403, 'Gym owner access required.');
        }

        if ($staffInvitation->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        if ($staffInvitation->isAccepted()) {
            return $this->staffActionResponse($request, 'error', 'This invitation has already been accepted.');
        }

        if ($staffInvitation->isRevoked()) {
            return $this->staffActionResponse($request, 'error', 'This invitation has been cancelled.');
        }

        $existingUser = User::query()
            ->where('gym_id', $staffInvitation->gym_id)
            ->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $staffInvitation->email)])
            ->whereNull('deleted_at')
            ->exists();

        if ($existingUser) {
            return $this->staffActionResponse($request, 'error', 'A user with this email already exists in this gym.');
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        // Resending brings an expired coach invite back to life, so it needs
        // a free seat just like a new one.
        $maxTrainers = $gym->packageLimit('max_trainers');
        if ($staffInvitation->role === User::ROLE_GYM_COACH && $maxTrainers !== null) {
            $currentTrainers = User::query()
                ->where('gym_id', $gym->id)
                ->where('role', User::ROLE_GYM_COACH)
                ->count();

            if ($currentTrainers + $this->openCoachInvitesCount($gym->id, (string) $staffInvitation->email) >= $maxTrainers) {
                return $this->staffActionResponse($request, 'error', $this->coachSeatsTakenMessage($maxTrainers));
            }
        }

        // Checked before the new token replaces the old one, so a link the
        // person already has keeps working when nothing new can be sent.
        if ($this->staffInviteEmailSwitchedOff()) {
            return $this->staffActionResponse($request, 'error', $this->staffInviteEmailSwitchedOffMessage());
        }

        $plainToken = StaffInvitation::generateToken();
        $staffInvitation->forceFill([
            'token_hash' => StaffInvitation::hashToken($plainToken),
            'expires_at' => $this->staffInviteExpiresAt(),
            'invited_by_user_id' => $request->user()->id,
            'last_sent_at' => now(),
        ])->save();

        $this->dispatchStaffInvitationEmail($request, $gym, $staffInvitation, $plainToken, true);

        return $this->staffActionResponse($request, 'success', 'Invitation email resent to '.$staffInvitation->email.'.');
    }

    /**
     * Cancel a pending invitation.
     */
    public function cancelStaffInvite(Request $request, StaffInvitation $staffInvitation): RedirectResponse|JsonResponse
    {
        if ($request->user()->cannot('manage-staff-directory')) {
            abort(403, 'Gym owner access required.');
        }

        if ($staffInvitation->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        if ($staffInvitation->isAccepted()) {
            return $this->staffActionResponse($request, 'error', 'Accepted invitations cannot be cancelled.');
        }

        if ($staffInvitation->isRevoked()) {
            return $this->staffActionResponse($request, 'info', 'This invitation was already cancelled.');
        }

        $staffInvitation->forceFill(['revoked_at' => now()])->save();

        return $this->staffActionResponse($request, 'success', 'Invitation cancelled.');
    }

    /**
     * Answer a staff action the way the caller asked for it: JSON for the React
     * page, a flashed redirect for a plain form post.
     */
    protected function staffActionResponse(Request $request, string $tone, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(
                ['tone' => $tone, 'message' => $message],
                $tone === 'error' ? 422 : 200
            );
        }

        return back()->with($tone, $message);
    }

    protected function staffInviteExpiresAt(): \Illuminate\Support\Carbon
    {
        $hours = (int) config('security.auth.staff_invites.expiry_hours', 72);

        return now()->addHours(max(1, $hours));
    }

    /**
     * Coach invites that can still be accepted, leaving out the one for
     * `$exceptEmail` (the invite being replaced or resent).
     */
    protected function openCoachInvitesCount(int $gymId, string $exceptEmail): int
    {
        return StaffInvitation::query()
            ->where('gym_id', $gymId)
            ->active()
            ->where('role', User::ROLE_GYM_COACH)
            ->whereRaw('LOWER(email) <> ?', [mb_strtolower(trim($exceptEmail))])
            ->count();
    }

    protected function coachSeatsTakenMessage(int $maxTrainers): string
    {
        return "Your plan allows {$maxTrainers} coach account(s), and coaches plus open coach invites already fill them. Cancel an invite or upgrade your plan.";
    }

    /**
     * Same test the mailer applies on send (EnforceEmailNotificationSettings):
     * the whole email service off, or the category holding staff invites off.
     */
    protected function staffInviteEmailSwitchedOff(): bool
    {
        $settings = app(\App\Services\EmailNotificationSettingsService::class);
        if ($settings->outboundDisabled()) {
            return true;
        }

        $category = $settings->categoryForClass(StaffInvitationMail::class);

        return $category !== null && ! $settings->enabled($category);
    }

    protected function staffInviteEmailSwitchedOffMessage(): string
    {
        return 'Invite emails are switched off at the moment, so nothing was sent. Please contact support.';
    }

    protected function resolveStaffInvitationAcceptUrl(Gym $gym, string $token): string
    {
        $acceptPath = route('staff.invitations.accept.show', ['token' => $token], false);
        $loginUrl = $this->resolveGymAuthLoginUrl($gym, 'gym');
        $parts = parse_url($loginUrl);

        if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
            $origin = $parts['scheme'].'://'.$parts['host'];
            if (isset($parts['port']) && is_numeric($parts['port'])) {
                $origin .= ':'.$parts['port'];
            }

            return rtrim($origin, '/').$acceptPath;
        }

        return route('staff.invitations.accept.show', ['token' => $token]);
    }

    protected function dispatchStaffInvitationEmail(
        Request $request,
        Gym $gym,
        StaffInvitation $invitation,
        string $plainToken,
        bool $resend = false
    ): void {
        $automationKey = EmailLog::TYPE_STAFF_INVITE;
        $defaultSubject = "You're invited to {$gym->name} on Gyms Software";

        // Bootstrap default Reach template + automation setting so this email is editable in Reach → Automations.
        $defaultDef = null;
        foreach (ReachEmailTemplateLibrary::gymAutomationTemplates() as $def) {
            if (($def['automation_key'] ?? null) === $automationKey) {
                $defaultDef = $def;
                break;
            }
        }

        if ($defaultDef) {
            $template = ReachEmailTemplate::query()
                ->where('gym_id', $gym->id)
                ->where('name', $defaultDef['name'])
                ->first();

            if (! $template) {
                $template = ReachEmailTemplate::create([
                    'gym_id' => $gym->id,
                    'name' => $defaultDef['name'],
                    'subject' => $defaultDef['subject'],
                    'editor_state_json' => null,
                    'html' => $defaultDef['html'],
                    'created_by_user_id' => $request->user()?->id,
                ]);
            } elseif ($template->editor_state_json === null) {
                $template->update([
                    'subject' => $defaultDef['subject'],
                    'html' => $defaultDef['html'],
                ]);
            }

            $setting = ReachAutomationSetting::query()
                ->where('gym_id', $gym->id)
                ->where('automation_key', $automationKey)
                ->first();

            if (! $setting) {
                ReachAutomationSetting::create([
                    'gym_id' => $gym->id,
                    'automation_key' => $automationKey,
                    'enabled' => true,
                    'reach_email_template_id' => $template->id,
                ]);
            } elseif (! $setting->reach_email_template_id) {
                $setting->update([
                    'reach_email_template_id' => $template->id,
                ]);
            }
        }

        $setting = ReachAutomationSetting::query()
            ->where('gym_id', $gym->id)
            ->where('automation_key', $automationKey)
            ->first();

        $reachTemplate = null;
        if ($setting && $setting->enabled && $setting->reach_email_template_id) {
            $reachTemplate = ReachEmailTemplate::query()
                ->where('gym_id', $gym->id)
                ->where('id', $setting->reach_email_template_id)
                ->first();
        }

        $loginUrl = $this->resolveGymAuthLoginUrl($gym, 'gym');
        $acceptUrl = $this->resolveStaffInvitationAcceptUrl($gym, $plainToken);
        $expiresAt = $invitation->expires_at ?? $this->staffInviteExpiresAt();
        $invitedFullName = trim(($invitation->first_name ?? '').' '.($invitation->last_name ?? ''));

        $subject = $defaultSubject;
        $htmlOverride = null;
        $templateUuid = null;

        if ($reachTemplate) {
            $tokens = ReachEmailPersonalization::tokensForAutomation($gym, null, null);
            $tokens = array_merge($tokens, [
                'platform_name' => (string) config('app.name', 'Gyms Software'),
                'invited_first_name' => (string) ($invitation->first_name ?? 'there'),
                'invited_full_name' => $invitedFullName,
                'invited_email' => (string) ($invitation->email ?? ''),
                'invited_role' => $invitation->role_display,
                'invited_by_email' => (string) ($request->user()?->email ?? ''),
                'login_url' => $loginUrl,
                'invite_accept_url' => $acceptUrl,
                'invite_expires_at' => $expiresAt->format('Y-m-d H:i'),
                // Kept for backwards compatibility with older custom templates.
                'temp_password' => '',
            ]);

            $subject = ReachEmailPersonalization::renderSubject(
                subject: $reachTemplate->subject,
                tokens: $tokens,
                fallback: $defaultSubject,
                default: $defaultSubject,
            );

            $htmlCandidate = ReachEmailPersonalization::renderHtml((string) ($reachTemplate->html ?? ''), $tokens);
            if (trim($htmlCandidate) !== '') {
                $htmlOverride = $htmlCandidate;
                $templateUuid = $reachTemplate->uuid;
            }
        }

        $metadata = [
            'invitation_id' => $invitation->id,
            'role' => $invitation->role,
            'invited_by' => $request->user()->id,
            'invited_by_email' => $request->user()->email,
            'expires_at' => $expiresAt->toIso8601String(),
            'resend' => $resend,
        ];

        if ($templateUuid) {
            $metadata['template_uuid'] = $templateUuid;
        }

        $emailLog = EmailLog::logPending(
            EmailLog::TYPE_STAFF_INVITE,
            $invitation->email,
            $subject,
            $gym->id,
            null,
            $invitedFullName !== '' ? $invitedFullName : null,
            $metadata
        );

        try {
            Mail::to($invitation->email)->send(new StaffInvitationMail(
                gym: $gym,
                invitation: $invitation,
                acceptUrl: $acceptUrl,
                loginUrl: $loginUrl,
                expiresAt: $expiresAt,
                subjectLineOverride: $subject,
                htmlContentOverride: $htmlOverride,
            ));

            $emailLog->markAsSent();
        } catch (\Throwable $e) {
            $emailLog->markAsFailed($e->getMessage());
            throw $e;
        }
    }

    /**
     * Display kiosk settings.
     */
    public function kiosk(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        return redirect()
            ->route('settings.kiosk.links.index')
            ->with('info', 'Kiosk settings are now managed per terminal.');
    }

    /**
     * Display kiosk terminal link settings (tokenized URLs + QR codes).
     */
    public function kioskLinks(Request $request): View
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        return view('settings.kiosk-links', $this->terminalLicensingViewData($gym));
    }

    /**
     * @return array{
     *     gym: Gym,
     *     kioskLinkRows: array<int, array<string, mixed>>,
     *     cardReaders: array<int, array<string, mixed>>,
     *     cardReaderStripeReady: bool
     * }
     */
    protected function terminalLicensingViewData(Gym $gym): array
    {
        return [
            'gym' => $gym,
            'kioskLinkRows' => $this->buildKioskLinkRowsForGym($gym),
            'cardReaders' => $this->cardReaderRows($gym),
            // One row per reader model the gym owns that can show its own
            // picture while it waits for a payment.
            'cardReaderScreens' => Schema::hasTable('stripe_terminal_readers')
                ? app(StripeTerminalSplashScreenService::class)->rowsFor($gym)
                : [],
            // What a picture must be for every model, so a gym can get one
            // ready before the reader arrives.
            'cardReaderScreenSpecs' => StripeTerminalSplashScreenService::allSpecs(),
            // Registering a reader goes through the gym's own Stripe account,
            // so without one there is nothing for the pairing code to attach to
            // and the section says that instead of failing on submit.
            'cardReaderStripeReady' => app(StripeTerminalService::class)->connectedAccountId($gym) !== '',
        ] + $this->turnstileRelayViewData($gym);
    }

    /**
     * @return array{
     *     turnstileRelayTerminal: ?Terminal,
     *     turnstileRelaySettings: array<string, mixed>,
     *     turnstileRelayKioskTerminalIds: string
     * }
     */
    protected function turnstileRelayViewData(Gym $gym): array
    {
        $turnstileRelayTerminal = $this->resolveTurnstileRelayTerminalForGym($gym);
        $turnstileRelaySettings = $this->resolveTurnstileRelaySettings($turnstileRelayTerminal);

        return [
            'turnstileRelayTerminal' => $turnstileRelayTerminal,
            'turnstileRelaySettings' => $turnstileRelaySettings,
            'turnstileRelayKioskTerminalIds' => implode("\n", $turnstileRelaySettings['kiosk_terminal_ids']),
        ];
    }

    protected function resolveTurnstileRelayTerminalForGym(Gym $gym): ?Terminal
    {
        return app(TurnstileRelayConfig::class)->terminalFor($gym);
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultTurnstileRelaySettings(): array
    {
        return app(TurnstileRelayConfig::class)->defaults();
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveTurnstileRelaySettings(?Terminal $terminal): array
    {
        return app(TurnstileRelayConfig::class)->settingsFor($terminal);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    protected function normalizeTurnstileRelaySettings(array $settings): array
    {
        return app(TurnstileRelayConfig::class)->normalize($settings);
    }

    /**
     * @return array<int, string>
     */
    protected function normalizeKioskTerminalIds(mixed $value): array
    {
        return app(TurnstileRelayConfig::class)->normalizeTerminalIds($value);
    }

    /**
     * @return array<int, array{
     *     type: string,
     *     label: string,
     *     description: string,
     *     enabled: bool,
     *     license_limit: int|null,
     *     license_display_limit: int|null,
     *     license_display_used: int,
     *     can_issue: bool,
     *     plus_available: bool,
     *     active_links_count: int,
     *     links: array<int, array{
     *         id: int,
     *         link: KioskLink,
     *         is_plus: bool,
     *         secret: string,
     *         secret_qr_svg: string,
     *         settings: array<string, mixed>,
     *         allowed_methods: array<int, string>,
     *         urls: array<int, array{label: string, url: string, qr_svg: string}>
     *     }>
     * }>
     */
    protected function buildKioskLinkRowsForGym(Gym $gym): array
    {
        $qr = app(QrCodeService::class);
        $nonPosKioskTypes = [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CLASSES,
        ];

        $rows = [
            [
                'type' => KioskLink::TYPE_CHECK_IN,
                'label' => 'Sign-in & Registration Terminal',
                'description' => 'Member authentication terminal with built-in member registration.',
            ],
            [
                'type' => KioskLink::TYPE_CHECK_OUT,
                'label' => 'Sign-out Terminal',
                'description' => 'Member check-out.',
            ],
            [
                'type' => KioskLink::TYPE_REGISTRATION,
                'label' => 'Registration Terminal',
                'description' => 'New member signup + guest registration.',
            ],
            [
                'type' => KioskLink::TYPE_CLASSES,
                'label' => 'Classes Terminal',
                'description' => 'Book classes at the kiosk.',
            ],
            [
                'type' => KioskLink::TYPE_POS,
                'label' => 'POS Terminal',
                'description' => 'POS / EPOS terminal (staff-facing).',
            ],
        ];

        $activeLinkCountsByType = KioskLink::query()
            ->where('gym_id', (int) $gym->id)
            ->whereNull('revoked_at')
            ->selectRaw('type, COUNT(*) AS aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
        $activeNonPosKioskLinksCount = $gym->activeNonPosKioskLinksCount();
        $effectiveNonPosKioskLicenseLimit = $gym->effectiveNonPosKioskLicenseLimit();

        // Show terminal families enabled by package, plus disabled families
        // that still have active licenses so admins can see orphaned state.
        $rows = array_values(array_filter(
            $rows,
            function (array $row) use ($gym, $activeLinkCountsByType): bool {
                $type = (string) ($row['type'] ?? '');
                $enabled = $this->isKioskTerminalTypeEnabledForSettingsPage($gym, $type);
                $activeCount = (int) ($activeLinkCountsByType[$type] ?? 0);

                return $enabled || $activeCount > 0;
            }
        ));

        return array_map(function (array $row) use ($gym, $qr, $activeLinkCountsByType, $activeNonPosKioskLinksCount, $effectiveNonPosKioskLicenseLimit, $nonPosKioskTypes) {
            $type = (string) $row['type'];
            $enabled = $this->isKioskTerminalTypeEnabledForSettingsPage($gym, $type);
            $activeLinksCount = (int) ($activeLinkCountsByType[$type] ?? 0);
            $plusAvailable = in_array($type, [
                KioskLink::TYPE_CHECK_IN,
                KioskLink::TYPE_CHECK_OUT,
                KioskLink::TYPE_REGISTRATION,
            ], true) && $gym->kioskPlusEnabledForType($type);

            $row['enabled'] = $enabled;
            $row['license_limit'] = $enabled ? $gym->kioskLicenseLimit($type) : 0;
            $row['license_display_limit'] = $row['license_limit'];
            $row['license_display_used'] = $activeLinksCount;
            if ($enabled && in_array($type, $nonPosKioskTypes, true)) {
                $row['license_display_limit'] = $effectiveNonPosKioskLicenseLimit;
                $row['license_display_used'] = $activeNonPosKioskLinksCount;
            }
            $row['can_issue'] = $enabled && $gym->canIssueKioskLink($type);
            $row['plus_available'] = $plusAvailable;

            if ($enabled) {
                $gym->syncKioskLinkTiersForType($type);
            }

            $activeLinks = $activeLinksCount > 0
                ? KioskLink::query()
                    ->where('gym_id', (int) $gym->id)
                    ->where('type', $type)
                    ->whereNull('revoked_at')
                    ->orderBy('id')
                    ->get()
                : collect();

            $linksData = [];
            foreach ($activeLinks as $link) {
                if (KioskLink::supportsShortCode() && empty($link->short_code)) {
                    $link->forceFill([
                        'short_code' => KioskLink::generateUniqueShortCode(),
                    ])->save();
                }

                $settings = $enabled
                    ? $this->resolveTerminalSettingsForLink($gym, $type, $link)
                    : [];
                $isPlus = $enabled
                    ? ($link->isPlusEnabled() && $gym->kioskPlusEnabledForType($type))
                    : $link->isPlusEnabled();
                $secret = (string) ($link->secret() ?: '');
                $linksData[] = [
                    'id' => (int) $link->id,
                    'link' => $link,
                    'is_plus' => $isPlus,
                    'secret' => $secret,
                    'secret_qr_svg' => $secret !== ''
                        ? $qr->svg($this->kioskSecretQrPayload($secret), 160, 1)
                        : '',
                    'settings' => $settings,
                    'allowed_methods' => $enabled ? $this->allowedMethodsForTerminal($gym, $type, $isPlus) : [],
                    'urls' => $enabled ? $this->buildTerminalUrlsForLink($gym, $type, $link, $settings, $qr) : [],
                ];
            }

            $row['active_links_count'] = count($activeLinks);
            $row['links'] = $linksData;

            return $row;
        }, $rows);
    }

    protected function isKioskTerminalTypeEnabledForSettingsPage(Gym $gym, string $type): bool
    {
        if (! $gym->hasCurrentPlan()) {
            return false;
        }

        $package = $gym->effectiveGymPackage();
        if (! $package) {
            return false;
        }

        return match ($type) {
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CLASSES => $gym->allowsKioskLinkType($type),
            KioskLink::TYPE_POS => $gym->allowsKioskLinkType(KioskLink::TYPE_POS),
            default => false,
        };
    }

    /**
     * @return array<int, array{label: string, url: string, qr_svg: string}>
     */
    protected function buildTerminalUrlsForLink(Gym $gym, string $type, KioskLink $link, array $settings, QrCodeService $qr): array
    {
        $token = (KioskLink::supportsShortCode() ? ($link->short_code ?: null) : null) ?: $link->token();
        if (! is_string($token) || trim($token) === '') {
            return [];
        }

        $routeToTenantUrl = fn (string $routeName): string => $this->resolveGymHostedPathUrl(
            $gym,
            route($routeName, ['token' => $token], absolute: false)
        );

        $showFeedbackPrompt = (bool) ($settings['show_feedback_prompt'] ?? true);

        $urls = match ($type) {
            KioskLink::TYPE_CHECK_IN => [
                ['label' => 'Sign-in', 'url' => $routeToTenantUrl('kiosk.index')],
            ],
            KioskLink::TYPE_CHECK_OUT => array_values(array_filter([
                ['label' => 'Check-out', 'url' => $routeToTenantUrl('kiosk.checkout')],
                $showFeedbackPrompt ? ['label' => 'Feedback', 'url' => $routeToTenantUrl('kiosk.feedback')] : null,
            ])),
            KioskLink::TYPE_REGISTRATION => [
                ['label' => 'Registration', 'url' => $routeToTenantUrl('kiosk.registration')],
                ['label' => 'Member registration', 'url' => $routeToTenantUrl('kiosk.register')],
                ['label' => 'Guest registration', 'url' => $routeToTenantUrl('kiosk.register.guest')],
            ],
            KioskLink::TYPE_CLASSES => [
                ['label' => 'Classes', 'url' => $routeToTenantUrl('kiosk.classes')],
            ],
            // The till is a staff page, not a kiosk page on a token, and it is
            // not in the staff menu: this link and the POS app are the only
            // ways in. The link carries the licence secret, which signs the
            // till device in (SignInPosTerminal). The app gets the bare /pos
            // (app_url) and sends the same secret in a header instead; the
            // licence still lives on the kiosk link, which is what pairing
            // claims and what counts against the gym's POS terminals.
            KioskLink::TYPE_POS => (function () use ($gym, $link): array {
                $tillUrl = $this->resolveGymHostedPathUrl($gym, route('pos.index', absolute: false));
                $secret = (string) ($link->secret() ?: '');

                return [[
                    'label' => 'POS terminal',
                    'url' => $secret !== '' ? $tillUrl.'?secret='.rawurlencode($secret) : $tillUrl,
                    'app_url' => $tillUrl,
                ]];
            })(),
            default => [],
        };

        return array_map(function (array $u) use ($qr) {
            $u['qr_svg'] = $qr->svg((string) ($u['url'] ?? ''), 160, 1);

            return $u;
        }, $urls);
    }

    protected function kioskSecretQrPayload(string $secret): string
    {
        return 'KIOSK_SECRET:'.trim($secret);
    }

    protected function legacyKioskDefaultsForGym(Gym $gym): array
    {
        $legacy = is_array($gym->kiosk_settings ?? null) ? $gym->kiosk_settings : [];
        $theme = (string) data_get($legacy, 'theme', 'dark');
        $idleTimeout = (int) data_get($legacy, 'idle_timeout', 60);
        $resolvedRegistrationMethods = $this->normalizeRegistrationPaymentMethods(
            is_array(data_get($legacy, 'registration_payment_methods'))
                ? data_get($legacy, 'registration_payment_methods')
                : $this->globallyEnabledRegistrationPaymentMethods($gym)
        );

        return [
            'enabled' => array_key_exists('enabled', $legacy)
                ? (bool) data_get($legacy, 'enabled', true)
                : (bool) $gym->getSetting('kiosk_enabled', true),
            'allow_guest_checkin' => array_key_exists('allow_guest_checkin', $legacy)
                ? (bool) data_get($legacy, 'allow_guest_checkin', true)
                : (bool) $gym->getSetting('allow_guest_checkins', true),
            'require_waiver' => array_key_exists('require_waiver', $legacy)
                ? (bool) data_get($legacy, 'require_waiver', true)
                : true,
            'show_mascot' => array_key_exists('show_mascot', $legacy)
                ? (bool) data_get($legacy, 'show_mascot', true)
                : true,
            'show_feedback_prompt' => array_key_exists('show_feedback_prompt', $legacy)
                ? (bool) data_get($legacy, 'show_feedback_prompt', true)
                : true,
            'registration_fingerprint_precheck' => array_key_exists('registration_fingerprint_precheck', $legacy)
                ? (bool) data_get($legacy, 'registration_fingerprint_precheck', true)
                : true,
            'registration_require_email_otp' => array_key_exists('registration_require_email_otp', $legacy)
                ? (bool) data_get($legacy, 'registration_require_email_otp', false)
                : false,
            'registration_collect_fingerprint' => array_key_exists('registration_collect_fingerprint', $legacy)
                ? (bool) data_get($legacy, 'registration_collect_fingerprint', true)
                : true,
            'registration_collect_photo' => array_key_exists('registration_collect_photo', $legacy)
                ? (bool) data_get($legacy, 'registration_collect_photo', true)
                : true,
            'registration_payment_methods' => $resolvedRegistrationMethods,
            'registration_pay_at_reception' => array_key_exists('registration_pay_at_reception', $legacy)
                ? (bool) data_get($legacy, 'registration_pay_at_reception', true)
                : true,
            'spa_navigation' => (bool) data_get($legacy, 'spa_navigation', false),
            'idle_timeout' => max(30, min(300, $idleTimeout > 0 ? $idleTimeout : 60)),
            'theme' => in_array($theme, ['light', 'dark'], true) ? $theme : 'dark',
            // How the terminal's camera is mounted; previews and captured
            // photos are rotated by this many degrees so members look upright.
            'camera_rotation' => in_array((int) data_get($legacy, 'camera_rotation', 0), [0, 90, 180, 270], true)
                ? (int) data_get($legacy, 'camera_rotation', 0)
                : 0,
            'check_in_methods' => is_array(data_get($legacy, 'check_in_methods'))
                ? array_values(data_get($legacy, 'check_in_methods'))
                : ['pin', 'qr_code'],
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function allowedMethodsForTerminal(Gym $gym, string $type, bool $isPlus = false): array
    {
        if (! in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CLASSES,
        ], true)) {
            return [];
        }

        $allowed = [];
        if ($gym->hasFeature('kiosk_pin')) {
            $allowed[] = 'pin';
        }
        if ($gym->hasFeature('kiosk_qr_code')) {
            $allowed[] = 'qr_code';
        }
        $fingerprintAllowed = $type === KioskLink::TYPE_CLASSES
            ? $gym->hasFeature('fingerprint')
            : ($this->advancedAccessFingerprintAllowed($gym) || ($isPlus && $gym->kioskPlusEnabledForType($type)));
        if ($fingerprintAllowed) {
            $allowed[] = 'fingerprint';
        }
        if ($gym->hasFeature('kiosk_rfid')) {
            $allowed[] = 'rfid';
        }

        return $allowed;
    }

    protected function advancedAccessFingerprintAllowed(Gym $gym): bool
    {
        if (! $gym->hasFeature('fingerprint')) {
            return false;
        }

        return $gym->hasActivePackageAddon(PackageAddonConfigService::FINGERPRINT_ACCESS)
            || (
                $gym->effectiveGymPackage() instanceof GymPackage
                && app(PackageAddonConfigService::class)->packageIncludesAccessMethod($gym->effectiveGymPackage(), 'fingerprint')
            );
    }

    protected function registrationFingerprintControlsAllowed(Gym $gym, string $type, bool $isPlus): bool
    {
        return in_array($type, [KioskLink::TYPE_CHECK_IN, KioskLink::TYPE_REGISTRATION], true)
            && ($isPlus || $this->advancedAccessFingerprintAllowed($gym));
    }

    /**
     * @return array<int, string>
     */
    protected function globallyEnabledRegistrationPaymentMethods(Gym $gym): array
    {
        $enabled = [];

        /** @var PaymentMethodAvailabilityService $paymentAvailability */
        $paymentAvailability = app(PaymentMethodAvailabilityService::class);

        if ($paymentAvailability->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION, 'card_present')) {
            $enabled[] = 'card_present';
        }

        if ($paymentAvailability->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION_HANDOFF, 'gocardless')) {
            $enabled[] = 'gocardless_handoff';
        }

        return $enabled;
    }

    /**
     * @param  array<int, mixed>  $methods
     * @return array<int, string>
     */
    protected function normalizeRegistrationPaymentMethods(array $methods): array
    {
        $normalized = [];

        foreach ($methods as $method) {
            $value = strtolower(trim((string) $method));

            if ($value === 'stripe' || $value === 'card_present') {
                $normalized[] = 'card_present';

                continue;
            }

            if ($value === 'gocardless' || $value === 'gocardless_handoff') {
                $normalized[] = 'gocardless_handoff';
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveTerminalSettingsForLink(
        Gym $gym,
        string $type,
        ?KioskLink $link = null,
        ?bool $forcedPlusState = null
    ): array {
        if ($link) {
            $gym->syncKioskLinkTiersForType($type);
            $link = $link->fresh() ?? $link;
        }

        $defaults = $this->legacyKioskDefaultsForGym($gym);
        $resolved = array_merge($defaults, [
            'check_in_methods' => is_array($defaults['check_in_methods'] ?? null)
                ? array_values($defaults['check_in_methods'])
                : [],
        ]);

        $linkSettings = is_array($link?->settings ?? null) ? $link->settings : [];
        if ($linkSettings !== []) {
            $resolved = array_merge($resolved, $linkSettings);
        }

        $canUsePlus = in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
        ], true) && $gym->kioskPlusEnabledForType($type);

        $plusFromLink = $link ? $link->isPlusEnabled() : false;
        $plusEnabled = $forcedPlusState === null
            ? ($canUsePlus && $plusFromLink)
            : ($canUsePlus && $forcedPlusState);

        $resolved['enabled'] = (bool) ($resolved['enabled'] ?? true);
        $resolved['allow_guest_checkin'] = (bool) ($resolved['allow_guest_checkin'] ?? true);
        $resolved['require_waiver'] = (bool) ($resolved['require_waiver'] ?? true);
        $resolved['show_mascot'] = (bool) ($resolved['show_mascot'] ?? true);
        $resolved['show_feedback_prompt'] = (bool) ($resolved['show_feedback_prompt'] ?? true);
        $registrationFingerprintControlsAllowed = $this->registrationFingerprintControlsAllowed($gym, $type, $plusEnabled);
        $resolved['registration_fingerprint_precheck'] = $registrationFingerprintControlsAllowed
            ? (bool) ($resolved['registration_fingerprint_precheck'] ?? true)
            : false;
        $resolved['registration_require_email_otp'] = (bool) ($resolved['registration_require_email_otp'] ?? false);
        $resolved['registration_collect_fingerprint'] = $registrationFingerprintControlsAllowed
            ? (bool) ($resolved['registration_collect_fingerprint'] ?? true)
            : false;
        $resolved['registration_collect_photo'] = (bool) ($resolved['registration_collect_photo'] ?? true);
        $resolved['registration_pay_at_reception'] = (bool) ($resolved['registration_pay_at_reception'] ?? true);
        $resolved['idle_timeout'] = max(30, min(300, (int) ($resolved['idle_timeout'] ?? 60)));
        $resolved['camera_rotation'] = in_array((int) ($resolved['camera_rotation'] ?? 0), [0, 90, 180, 270], true)
            ? (int) ($resolved['camera_rotation'] ?? 0)
            : 0;
        $resolved['plus_enabled'] = $plusEnabled;
        // The reader assigned to this terminal, or 0 for none. Kept as a plain
        // int here; whether it still exists is settled where it is used.
        $resolved['card_reader_id'] = max(0, (int) ($resolved['card_reader_id'] ?? 0));

        $resolvedRegistrationMethods = is_array($resolved['registration_payment_methods'] ?? null)
            ? $resolved['registration_payment_methods']
            : $this->globallyEnabledRegistrationPaymentMethods($gym);
        $normalizedRegistrationMethods = $this->normalizeRegistrationPaymentMethods($resolvedRegistrationMethods);
        $resolved['registration_payment_methods'] = array_values(array_intersect(
            $normalizedRegistrationMethods,
            $this->globallyEnabledRegistrationPaymentMethods($gym)
        ));

        $theme = (string) ($resolved['theme'] ?? 'dark');
        $resolved['theme'] = in_array($theme, ['light', 'dark'], true) ? $theme : 'dark';

        $allowedMethods = $this->allowedMethodsForTerminal($gym, $type, $plusEnabled);
        $preferredMethods = array_values(array_intersect(['pin', 'qr_code', 'fingerprint', 'rfid'], $allowedMethods));

        $requestedMethods = is_array($resolved['check_in_methods'] ?? null)
            ? array_values($resolved['check_in_methods'])
            : [];
        $resolvedMethods = array_values(array_intersect($requestedMethods, $allowedMethods));
        if ($resolvedMethods === [] && $allowedMethods !== []) {
            $resolvedMethods = $preferredMethods;
        }
        $resolved['check_in_methods'] = $resolvedMethods;

        return $resolved;
    }

    protected function findActiveKioskLinkForType(Gym $gym, string $type, int $linkId): ?KioskLink
    {
        if ($linkId <= 0) {
            return null;
        }

        $gym->syncKioskLinkTiersForType($type);

        return KioskLink::query()
            ->where('gym_id', (int) $gym->id)
            ->where('type', $type)
            ->whereNull('revoked_at')
            ->where('id', $linkId)
            ->first();
    }

    protected function resolveTierForNextIssuedKioskLink(Gym $gym, string $type): string
    {
        if (! KioskLink::supportsLicenseTier()) {
            return KioskLink::TIER_STANDARD;
        }

        if (! in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
        ], true)) {
            return KioskLink::TIER_STANDARD;
        }

        if (! $gym->kioskPlusEnabledForType($type)) {
            return KioskLink::TIER_STANDARD;
        }

        $plusLimit = $gym->kioskLicenseLimit($type, KioskLink::TIER_PLUS);
        if ($plusLimit === null) {
            return KioskLink::TIER_PLUS;
        }

        $activeCount = KioskLink::query()
            ->where('gym_id', (int) $gym->id)
            ->where('type', $type)
            ->whereNull('revoked_at')
            ->count();

        return $activeCount < max(0, (int) $plusLimit)
            ? KioskLink::TIER_PLUS
            : KioskLink::TIER_STANDARD;
    }

    public function rotateKioskLink(Request $request, string $type, ?string $tier = null): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        if (! in_array($type, KioskLink::validTypes(), true)) {
            abort(404);
        }

        if ($tier !== null && ! in_array(trim($tier), KioskLink::validTiers(), true)) {
            abort(404);
        }

        if (! $gym->allowsKioskLinkType($type)) {
            return back()->with('error', 'This kiosk terminal type is not enabled for your current package.');
        }

        $targetLinkId = (int) $request->input('link_id', 0);
        if ($targetLinkId > 0) {
            $existingLink = $this->findActiveKioskLinkForType($gym, $type, $targetLinkId);
            if (! $existingLink) {
                return back()->with('error', 'Unable to find the selected terminal license.');
            }

            $settings = $this->resolveTerminalSettingsForLink($gym, $type, $existingLink);
            $reissuedTier = $existingLink->isPlusEnabled()
                ? KioskLink::TIER_PLUS
                : KioskLink::TIER_STANDARD;
            $existingLink->revoke();

            KioskLink::issueForGym(
                gymId: (int) $gym->id,
                type: $type,
                tier: $reissuedTier,
                createdByUserId: (int) $request->user()->id,
                settings: $settings
            );

            $gym->syncKioskLinkTiersForType($type);

            return back()->with('success', 'Terminal license rotated.');
        }

        if (! $gym->canIssueKioskLink($type)) {
            if (in_array($type, [
                KioskLink::TYPE_CHECK_IN,
                KioskLink::TYPE_CHECK_OUT,
                KioskLink::TYPE_REGISTRATION,
                KioskLink::TYPE_CLASSES,
            ], true)) {
                $effectiveLimit = $gym->effectiveNonPosKioskLicenseLimit();
                if ($effectiveLimit !== null) {
                    return back()->with('error', "This package allows up to {$effectiveLimit} kiosk terminal license(s). Buy additional kiosks to add more.");
                }
            }

            $limit = $gym->kioskLicenseLimit($type);
            if ($limit !== null) {
                return back()->with('error', "This package allows up to {$limit} terminal license(s) for this type.");
            }

            return back()->with('error', 'No terminal licenses are available for this type.');
        }

        $issueTier = $this->resolveTierForNextIssuedKioskLink($gym, $type);
        $settings = $this->resolveTerminalSettingsForLink(
            $gym,
            $type,
            null,
            $issueTier === KioskLink::TIER_PLUS
        );
        KioskLink::issueForGym(
            gymId: (int) $gym->id,
            type: $type,
            tier: $issueTier,
            createdByUserId: (int) $request->user()->id,
            settings: $settings
        );

        $gym->syncKioskLinkTiersForType($type);

        return back()->with('success', 'Terminal license issued.');
    }

    public function revokeKioskLink(Request $request, string $type, ?string $tier = null): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        if (! in_array($type, KioskLink::validTypes(), true)) {
            abort(404);
        }

        if ($tier !== null && ! in_array(trim($tier), KioskLink::validTiers(), true)) {
            abort(404);
        }

        $targetLinkId = (int) $request->input('link_id', 0);
        $link = $this->findActiveKioskLinkForType($gym, $type, $targetLinkId);
        if (! $link) {
            return back()->with('error', 'Unable to find the selected terminal license.');
        }

        $link->revoke();

        return back()->with('success', 'Terminal license revoked.');
    }

    /**
     * Link a kiosk that is showing a three-word pairing key to one of this
     * gym's terminal licences. The kiosk receives the licence's entry URL,
     * secret and the gym's turnstile relay settings via gyms.software.
     */
    public function pairKioskLink(Request $request, string $type, ?string $tier = null): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        if (! in_array($type, KioskLink::validTypes(), true)) {
            abort(404);
        }

        if ($tier !== null && ! in_array(trim($tier), KioskLink::validTiers(), true)) {
            abort(404);
        }

        $validated = $request->validate([
            'link_id' => ['required', 'integer', 'min:1'],
            'kiosk_key' => ['required', 'string', 'max:120'],
        ]);

        $link = $this->findActiveKioskLinkForType($gym, $type, (int) $validated['link_id']);
        if (! $link) {
            return back()->with('error', 'Unable to find the selected terminal license.');
        }

        if (PairingWords::normalize((string) $validated['kiosk_key']) === null) {
            return back()
                ->withInput()
                ->with('error', 'Enter the three words exactly as the kiosk shows them, for example "amber tiger kiosk".');
        }

        if (! $gym->allowsKioskLinkType($type)) {
            return back()->with('error', 'This terminal type is not enabled for your current package.');
        }

        $settings = $this->resolveTerminalSettingsForLink($gym, $type, $link);
        $urls = $this->buildTerminalUrlsForLink($gym, $type, $link, $settings, app(QrCodeService::class));
        // The app sends the secret in a header, so it gets the address without it.
        $entryUrl = trim((string) ($urls[0]['app_url'] ?? $urls[0]['url'] ?? ''));
        $secret = (string) ($link->secret() ?: '');

        if ($entryUrl === '' || $secret === '') {
            return back()->with('error', 'This license has no terminal URL or secret yet. Rotate it and try again.');
        }

        $relayConfig = app(TurnstileRelayConfig::class);
        $relayTerminal = $relayConfig->terminalFor($gym);
        $relay = null;
        if ($relayTerminal) {
            $relaySettings = $relayConfig->settingsFor($relayTerminal);
            $terminalIds = (array) ($relaySettings['kiosk_terminal_ids'] ?? []);
            $relay = [
                'gateway_url' => (string) ($relaySettings['relay_gateway_url'] ?? ''),
                'gateway_token' => (string) ($relaySettings['relay_gateway_token'] ?? ''),
                'device_id' => (string) ($terminalIds[0] ?? 'front-kiosk-1'),
                'topic_prefix' => (string) ($relaySettings['mqtt_topic_prefix'] ?? ''),
                'channel' => (int) ($relaySettings['relay_channel'] ?? 1),
                'pulse_ms' => (int) ($relaySettings['relay_pulse_ms'] ?? 1000),
                'contact_mode' => (string) ($relaySettings['relay_contact_mode'] ?? 'normally_open'),
            ];
        }

        $result = app(KioskPairingClaimClient::class)->claim(
            $gym,
            $link,
            (string) $validated['kiosk_key'],
            $entryUrl,
            $secret,
            $relay,
        );

        if (! $result['ok']) {
            return back()->withInput()->with('error', $result['message']);
        }

        return back()->with('success', $result['message']);
    }

    public function updateTurnstileRelaySettings(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $terminalId = (int) $request->input('turnstile_terminal_id', 0);
        $terminal = $terminalId > 0
            ? Terminal::query()
                ->where('gym_id', (int) $gym->id)
                ->where('device_type', 'turnstile_controller')
                ->where('id', $terminalId)
                ->first()
            : null;

        $relay = app(TurnstileRelayConfig::class);
        $terminal ??= $relay->terminalFor($gym);

        // The form sends back the address already on file (the default is
        // 127.0.0.1, which the policy refuses). Only check an address the
        // owner typed, as the Access page does, or no other relay setting
        // could be saved here.
        $storedUrl = trim((string) ($relay->settingsFor($terminal)['relay_gateway_url'] ?? ''));
        $submittedUrl = $request->input('relay_gateway_url');
        $submittedUrl = is_string($submittedUrl) ? trim($submittedUrl) : '';
        $urlRules = ['nullable', 'url', 'max:255'];
        if ($submittedUrl !== '' && $submittedUrl !== $storedUrl) {
            $urlRules[] = app(AllowedTurnstileRelayUrl::class);
        }

        $validated = $request->validate([
            'turnstile_terminal_id' => ['nullable', 'integer'],
            'name' => ['nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:120'],
            'relay_driver' => ['required', Rule::in(['mqtt_gateway', 'http'])],
            'relay_gateway_url' => $urlRules,
            'relay_gateway_token' => ['nullable', 'string', 'max:500'],
            'mqtt_topic_prefix' => ['nullable', 'string', 'max:255'],
            'relay_channel' => ['required', 'integer', 'min:1', 'max:32'],
            'relay_pulse_ms' => ['required', 'integer', 'min:100', 'max:10000'],
            'relay_contact_mode' => ['required', Rule::in(['normally_open', 'normally_closed'])],
            'kiosk_terminal_ids' => ['nullable', 'string', 'max:2000'],
        ]);

        $relay->save(
            $gym,
            $terminal,
            (string) ($validated['name'] ?? ''),
            $validated['location'] ?? null,
            array_merge($relay->defaults(), [
                'relay_driver' => $validated['relay_driver'],
                'relay_gateway_url' => $validated['relay_gateway_url'] ?? 'http://127.0.0.1:8787',
                'relay_gateway_token' => $validated['relay_gateway_token'] ?? '',
                'mqtt_topic_prefix' => $validated['mqtt_topic_prefix'] ?? '/dingtian/relay100',
                'relay_channel' => $validated['relay_channel'],
                'relay_pulse_ms' => $validated['relay_pulse_ms'],
                'relay_contact_mode' => $validated['relay_contact_mode'],
                'kiosk_terminal_ids' => $validated['kiosk_terminal_ids'] ?? 'front-kiosk-1',
                'default_for_kiosk' => true,
            ])
        );

        return back()->with('success', 'Turnstile relay settings updated.');
    }

    /**
     * Set, change or remove the PIN that opens every kiosk tablet's hidden
     * admin menu, where the owner can sign a tablet out.
     */
    public function updateKioskAdminPin(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        if ($request->boolean('remove')) {
            $gym->forceFill([
                'kiosk_admin_pin_hash' => null,
                'kiosk_admin_pin_set_at' => null,
            ])->save();

            return back()->with('success', 'Kiosk admin PIN removed. Tablets can no longer be signed out from their admin menu.');
        }

        $validated = $request->validate([
            'kiosk_admin_pin' => ['required', 'string', 'regex:/^\d{4,8}$/', 'confirmed'],
        ], [
            'kiosk_admin_pin.regex' => 'The kiosk admin PIN must be 4 to 8 digits.',
            'kiosk_admin_pin.confirmed' => 'The two PINs do not match.',
        ]);

        $gym->forceFill([
            'kiosk_admin_pin_hash' => Hash::make((string) $validated['kiosk_admin_pin']),
            'kiosk_admin_pin_set_at' => now(),
        ])->save();

        return back()->with('success', 'Kiosk admin PIN saved.');
    }

    /**
     * Switch site visitors on or off for every terminal the gym has.
     *
     * Saved on the gym, never on a terminal: sign-in, registration and
     * sign-out terminals all read this one answer.
     */
    public function updateKioskSiteVisitors(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $gym = Gym::findOrFail($request->user()->gym_id);
        $enabled = (bool) $validated['enabled'];

        $settings = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : [];
        $settings[SiteVisitors::KEY] = $enabled;

        $gym->update([
            'kiosk_settings' => $settings,
        ]);

        return back()->with('success', $enabled
            ? 'Site visitors switched on. Your terminals show the visitor options again.'
            : 'Site visitors switched off. The visitor options are gone from every terminal.');
    }

    public function updateKioskLinkSettings(Request $request, string $type, ?string $tier = null): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        if (! in_array($type, KioskLink::validTypes(), true)) {
            abort(404);
        }

        if ($tier !== null && ! in_array(trim($tier), KioskLink::validTiers(), true)) {
            abort(404);
        }

        if (! $gym->allowsKioskLinkType($type)) {
            return back()->with('error', 'This terminal type is not enabled for your current package.');
        }

        $targetLinkId = (int) $request->input('link_id', 0);
        $link = $this->findActiveKioskLinkForType($gym, $type, $targetLinkId);
        if (! $link) {
            return back()->with('error', 'Unable to find the selected terminal license.');
        }

        $validated = $request->validate([
            'enabled' => ['boolean'],
            'plus_enabled' => ['boolean'],
            'allow_guest_checkin' => ['boolean'],
            'require_waiver' => ['boolean'],
            'show_mascot' => ['boolean'],
            'show_feedback_prompt' => ['boolean'],
            'registration_fingerprint_precheck' => ['boolean'],
            'registration_require_email_otp' => ['boolean'],
            'registration_collect_fingerprint' => ['boolean'],
            'registration_collect_photo' => ['boolean'],
            'registration_pay_at_reception' => ['boolean'],
            'spa_navigation' => ['boolean'],
            'registration_payment_methods_present' => ['nullable', 'boolean'],
            'registration_payment_methods' => ['nullable', 'array'],
            'registration_payment_methods.*' => ['in:card_present,gocardless_handoff'],
            // Which card reader stands next to this terminal. 0 is "none".
            'card_reader_id' => ['nullable', 'integer', 'min:0'],
            'idle_timeout' => ['integer', 'min:30', 'max:300'],
            'theme' => ['in:light,dark'],
            'camera_rotation' => ['nullable', 'integer', 'in:0,90,180,270'],
            'check_in_methods' => ['nullable', 'array'],
            'check_in_methods.*' => ['in:pin,qr_code,fingerprint,rfid'],
        ]);

        $defaults = $this->resolveTerminalSettingsForLink($gym, $type, $link);
        $plusCapableTerminal = in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
        ], true);
        $resolvedPlusEnabled = $plusCapableTerminal
            ? ($gym->kioskPlusEnabledForType($type) && (bool) ($validated['plus_enabled'] ?? ($defaults['plus_enabled'] ?? false)))
            : false;

        $allowedMethods = $this->allowedMethodsForTerminal($gym, $type, $resolvedPlusEnabled);
        $requestedMethods = $validated['check_in_methods'] ?? [];
        $requestedMethods = is_array($requestedMethods) ? $requestedMethods : [];

        $resolvedMethods = array_values(array_intersect($requestedMethods, $allowedMethods));
        if ($allowedMethods !== [] && $resolvedMethods === []) {
            $resolvedMethods = is_array($defaults['check_in_methods'] ?? null) ? $defaults['check_in_methods'] : $allowedMethods;
        }

        $registrationPaymentMethodsSubmitted = (bool) ($validated['registration_payment_methods_present'] ?? false);
        $requestedRegistrationPaymentMethods = $registrationPaymentMethodsSubmitted
            ? ($validated['registration_payment_methods'] ?? [])
            : null;
        $globallyEnabledRegistrationPaymentMethods = $this->globallyEnabledRegistrationPaymentMethods($gym);
        $resolvedRegistrationPaymentMethods = is_array($requestedRegistrationPaymentMethods)
            ? $this->normalizeRegistrationPaymentMethods($requestedRegistrationPaymentMethods)
            : (is_array($defaults['registration_payment_methods'] ?? null) ? $this->normalizeRegistrationPaymentMethods($defaults['registration_payment_methods']) : $this->globallyEnabledRegistrationPaymentMethods($gym));
        $resolvedRegistrationPaymentMethods = array_values(array_unique(array_intersect(
            $resolvedRegistrationPaymentMethods,
            $globallyEnabledRegistrationPaymentMethods
        )));

        $showRegistrationPaymentControls = in_array($type, [KioskLink::TYPE_CHECK_IN, KioskLink::TYPE_REGISTRATION], true);
        $showRegistrationFingerprintControls = $this->registrationFingerprintControlsAllowed($gym, $type, $resolvedPlusEnabled);
        $resolvedPayAtReception = $showRegistrationPaymentControls
            ? (bool) ($validated['registration_pay_at_reception'] ?? ($defaults['registration_pay_at_reception'] ?? true))
            : (bool) ($defaults['registration_pay_at_reception'] ?? true);

        if ($showRegistrationPaymentControls && $resolvedRegistrationPaymentMethods === [] && ! $resolvedPayAtReception) {
            return back()
                ->withErrors([
                    'registration_payment_methods' => 'Enable at least one registration payment method or enable pay at reception.',
                ])
                ->withInput();
        }

        // Only the terminals whose card actually renders these two switches may
        // set them. The check-out and classes cards never have: their form
        // posted a hidden field carrying whatever was already stored, which for
        // a link created before the key existed meant a silent false. That
        // false then merged over the gym's own setting, and a check-out
        // terminal that believed guest check-in was off dropped the Visitor
        // tile from the sign-out screen — with no switch anywhere in the admin
        // UI to show an owner why, or to put it back.
        $showGuestControls = in_array($type, [KioskLink::TYPE_CHECK_IN, KioskLink::TYPE_REGISTRATION], true);

        $settings = array_merge($defaults, [
            'enabled' => (bool) ($validated['enabled'] ?? false),
            'plus_enabled' => $resolvedPlusEnabled,
            'show_mascot' => (bool) ($validated['show_mascot'] ?? ($defaults['show_mascot'] ?? true)),
            'show_feedback_prompt' => (bool) ($validated['show_feedback_prompt'] ?? false),
            'registration_fingerprint_precheck' => $showRegistrationFingerprintControls
                ? (bool) ($validated['registration_fingerprint_precheck'] ?? ($defaults['registration_fingerprint_precheck'] ?? true))
                : false,
            'registration_require_email_otp' => (bool) ($validated['registration_require_email_otp'] ?? ($defaults['registration_require_email_otp'] ?? false)),
            'registration_collect_fingerprint' => $showRegistrationFingerprintControls
                ? (bool) ($validated['registration_collect_fingerprint'] ?? ($defaults['registration_collect_fingerprint'] ?? true))
                : false,
            'registration_collect_photo' => $showRegistrationPaymentControls
                ? (bool) ($validated['registration_collect_photo'] ?? ($defaults['registration_collect_photo'] ?? true))
                : (bool) ($defaults['registration_collect_photo'] ?? true),
            'registration_payment_methods' => $resolvedRegistrationPaymentMethods,
            'registration_pay_at_reception' => $resolvedPayAtReception,
            // Client-side screen switching. Off by default: it is rolled out a
            // terminal at a time.
            'spa_navigation' => (bool) ($validated['spa_navigation'] ?? ($defaults['spa_navigation'] ?? false)),
            'idle_timeout' => max(30, min(300, (int) ($validated['idle_timeout'] ?? 60))),
            'theme' => (string) ($validated['theme'] ?? 'dark'),
            'camera_rotation' => (int) ($validated['camera_rotation'] ?? ($defaults['camera_rotation'] ?? 0)),
            'check_in_methods' => $resolvedMethods,
        ]);

        // Only a card that actually showed the reader picker may change it.
        // Keying off the posted field rather than the terminal type is what
        // stops a form that never rendered the control from posting a silent
        // "none" over the reader somebody assigned on another screen.
        if (array_key_exists('card_reader_id', $validated)) {
            $settings['card_reader_id'] = $this->resolveAssignedCardReaderId(
                $gym,
                (int) $validated['card_reader_id']
            );
        }

        if ($showGuestControls) {
            $settings['allow_guest_checkin'] = (bool) ($validated['allow_guest_checkin'] ?? false);
            $settings['require_waiver'] = (bool) ($validated['require_waiver'] ?? false);
        } else {
            // No opinion is the honest answer for a terminal that never asked.
            // Dropping the keys lets the gym's own setting through, instead of
            // freezing a value this card had no way to display or change.
            unset($settings['allow_guest_checkin'], $settings['require_waiver']);
        }

        $link->forceFill([
            'settings' => $settings,
        ])->save();

        return back()->with('success', 'Terminal license settings updated.');
    }

    /**
     * The reader a terminal may be assigned, or 0 when it may not have that one.
     *
     * A reader id that is not this gym's, or has been removed since the page was
     * loaded, is treated as "none" rather than refused: the owner is assigning a
     * device, and the honest outcome of assigning one that is gone is that the
     * terminal has no reader, not that their other settings fail to save.
     */
    /**
     * What each of this gym's handhelds is doing, for the Terminals page.
     *
     * A first pairing installs firmware on the reader and takes twenty minutes
     * or more, which is far too long to watch a page that only tells you when
     * you reload it. Nothing here is a secret and nothing here is money: it is
     * the pill on a settings page, polled while somebody is looking.
     */
    public function kioskLinkAppActivity(Request $request): JsonResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $links = KioskLink::query()
            ->where('gym_id', (int) $request->user()->gym_id)
            ->active()
            ->get(['id', 'app_active_at', 'revoked_at'])
            ->map(static fn (KioskLink $link): array => [
                'id' => (int) $link->id,
                'active' => $link->isAppActive(),
            ])
            ->values()
            ->all();

        return response()->json(['links' => $links]);
    }

    public function cardReaderStates(Request $request): JsonResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        if (! Schema::hasTable('stripe_terminal_readers')) {
            return response()->json(['readers' => []]);
        }

        // A countertop reader's status is whatever Stripe said last time it
        // was asked, so ask again while somebody is looking. Throttled per gym,
        // and a failure leaves the stored status to age out on its own.
        app(StripeTerminalService::class)->refreshStatusesIfStale($gym);

        $readers = StripeTerminalReader::query()
            ->where('gym_id', (int) $gym->id)
            ->whereNull('archived_at')
            ->get()
            ->map(static fn (StripeTerminalReader $reader): array => $reader->isMobile()
                ? [
                    'id' => (int) $reader->id,
                    'is_mobile' => true,
                    'pairing_state' => $reader->livePairingState(),
                    'update_progress' => (int) ($reader->update_progress ?? 0),
                    'awaiting_pairing' => trim((string) $reader->stripe_reader_id) === '',
                ]
                : [
                    'id' => (int) $reader->id,
                    'is_mobile' => false,
                    'online' => $reader->isConfirmedOnline(StripeTerminalService::STATUS_TRUST_SECONDS),
                ])
            ->values()
            ->all();

        return response()->json(['readers' => $readers]);
    }

    protected function resolveAssignedCardReaderId(Gym $gym, int $readerId): int
    {
        if ($readerId <= 0 || ! Schema::hasTable('stripe_terminal_readers')) {
            return 0;
        }

        $exists = StripeTerminalReader::query()
            ->where('id', $readerId)
            ->where('gym_id', (int) $gym->id)
            ->whereNull('archived_at')
            ->exists();

        return $exists ? $readerId : 0;
    }

    /**
     * The gym's readers, as the Terminals page needs them.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function cardReaderRows(Gym $gym): array
    {
        if (! Schema::hasTable('stripe_terminal_readers')) {
            return [];
        }

        // availableReaders() also drops readers registered against a Stripe
        // account this gym has since replaced. Offering one of those would put
        // a reader in the dropdown whose id means nothing at payment time.
        return app(StripeTerminalService::class)->availableReaders($gym)
            ->map(static fn (StripeTerminalReader $reader): array => [
                'id' => (int) $reader->id,
                'name' => $reader->displayName(),
                'device_type' => (string) $reader->device_type,
                'device_name' => $reader->modelName(),
                'serial_number' => (string) $reader->serial_number,
                // "offline" is the wrong word for a handheld. Stripe reports
                // every Bluetooth reader that way, because it has no
                // connection of its own to be online on — printing that on a
                // settings page sends an owner hunting a fault that is not
                // there. Whether it is in range is something only the tablet
                // it is paired with can say.
                'status' => $reader->isMobile() ? 'paired' : (string) $reader->status,
                // Only what Stripe said in the last couple of minutes. An older
                // "online" is shown as "Checking…" until the page's own poll
                // reads Stripe again, rather than vouching for a reader that
                // may have lost its network since.
                'online' => ! $reader->isMobile() && $reader->isConfirmedOnline(StripeTerminalService::STATUS_TRUST_SECONDS),
                'status_checking' => ! $reader->isMobile() && $reader->isOnline()
                    && ! $reader->isConfirmedOnline(StripeTerminalService::STATUS_TRUST_SECONDS),
                'is_mobile' => $reader->isMobile(),
                // Stripe issues a handheld its id the first time a tablet
                // connects to it. Until then the reader is only a serial
                // number somebody typed, and the owner needs telling that the
                // tablet has not found it yet.
                'awaiting_pairing' => $reader->isMobile() && trim((string) $reader->stripe_reader_id) === '',
                // A reader on a test-mode Stripe account takes test cards and
                // moves no money — true for a simulated device and equally true
                // for a real one on a gym's sandbox account. Saying so is what
                // stops an owner waiting for a payout that was never coming.
                // What the tablet holding this handheld says it is doing, and
                // how far through the compulsory firmware update a first
                // pairing pulls down. Empty once the tablet stops saying.
                'pairing_state' => $reader->livePairingState(),
                'update_progress' => (int) ($reader->update_progress ?? 0),
                'test_mode' => ! $reader->livemode,
                'simulated' => $reader->isSimulated(),
                'last_seen_at' => optional($reader->last_seen_at)->diffForHumans(),
            ])
            ->all();
    }

    /**
     * Add a card reader, by whichever route its model allows.
     *
     * The model is asked for first because it decides everything after it. A
     * countertop reader shows a pairing code and Stripe registers it on the
     * spot. A handheld has no code: the gym gives its serial number, and the
     * tablet it is assigned to pairs with it over Bluetooth.
     */
    public function registerCardReader(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'device_model' => ['required', 'string', 'max:64'],
            'registration_code' => ['nullable', 'string', 'max:64'],
            'serial_number' => ['nullable', 'string', 'max:64'],
            'label' => ['nullable', 'string', 'max:80'],
        ], [
            'device_model.required' => 'Choose which reader model you are adding.',
        ]);

        $model = (string) $validated['device_model'];
        $connection = StripeTerminalReader::connectionFor($model);

        if ($connection === null) {
            return back()
                ->withErrors(['device_model' => 'Choose which reader model you are adding.'])
                ->withInput();
        }

        $label = (string) ($validated['label'] ?? '');
        $bluetooth = $connection === StripeTerminalReader::CONNECTION_BLUETOOTH;
        $errorField = $bluetooth ? 'serial_number' : 'registration_code';

        try {
            $reader = $bluetooth
                ? app(StripeTerminalService::class)->addBluetoothReader($gym, $model, (string) ($validated['serial_number'] ?? ''), $label)
                : app(StripeTerminalService::class)->registerReader($gym, (string) ($validated['registration_code'] ?? ''), $label);
        } catch (\Throwable $e) {
            return back()
                ->withErrors([$errorField => $this->cardReaderErrorMessage($e)])
                ->withInput();
        }

        if ($bluetooth) {
            return back()->with('success', sprintf(
                '%s is added. Assign it to the terminal or till it will sit beside, then switch it on next to that tablet.',
                $reader->displayName()
            ));
        }

        return back()->with('success', sprintf('%s is registered and ready to take payments.', $reader->displayName()));
    }

    /**
     * Re-read the gym's readers from Stripe.
     */
    public function syncCardReaders(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        try {
            $readers = app(StripeTerminalService::class)->syncReaders($gym);
        } catch (\Throwable $e) {
            return back()->with('error', $this->cardReaderErrorMessage($e));
        }

        return back()->with('success', trans_choice(
            '{0}No card readers are registered on this gym\'s Stripe account.|{1}One card reader found.|[2,*]:count card readers found.',
            $readers->count(),
            ['count' => $readers->count()]
        ));
    }

    /**
     * Take a reader out of service.
     */
    public function removeCardReader(Request $request, StripeTerminalReader $cardReader): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        if ((int) $cardReader->gym_id !== (int) $gym->id) {
            abort(404);
        }

        $name = $cardReader->displayName();
        app(StripeTerminalService::class)->archiveReader($cardReader);

        return back()->with('success', sprintf('%s has been removed.', $name));
    }

    /**
     * Clear a payment a reader is stuck on.
     *
     * A reader that lost its network mid-payment keeps saying it is busy, and
     * refuses every payment after it, until somebody cancels the action.
     */
    public function resetCardReader(Request $request, StripeTerminalReader $cardReader): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        if ((int) $cardReader->gym_id !== (int) $gym->id) {
            abort(404);
        }

        try {
            app(StripeTerminalPaymentService::class)->resetReader($cardReader);
            app(StripeTerminalService::class)->refreshReader($cardReader);
        } catch (\Throwable $e) {
            return back()->with('error', $this->cardReaderErrorMessage($e));
        }

        return back()->with('success', sprintf('%s is clear and ready.', $cardReader->displayName()));
    }

    /**
     * Rename a reader.
     *
     * Until now a gym could name a reader when it added one and never again,
     * so a name that went wrong could only be put right by removing the reader
     * and adding it back — which drops the terminal it was assigned to. Stripe
     * is not told: for a handheld it holds a label of its own invention, and
     * for a countertop reader the name that matters is the one on this page.
     */
    public function renameCardReader(Request $request, StripeTerminalReader $cardReader): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        if ((int) $cardReader->gym_id !== (int) $gym->id) {
            abort(404);
        }

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:80'],
        ], [
            'label.required' => 'Give the reader a name, like "Front till".',
        ]);

        $cardReader->forceFill(['label' => trim((string) $validated['label'])])->save();

        return back()->with('success', sprintf('Reader renamed to %s.', $cardReader->displayName()));
    }

    /**
     * Put the gym's own picture on the idle screen of one reader model.
     */
    public function uploadCardReaderScreen(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'screen_model' => ['required', 'string', 'max:64'],
            // Stripe's largest allowance is a 4 MB GIF. The service checks the
            // format, the exact size in pixels and the smaller JPG/PNG limit,
            // because its message can name the size that model needs.
            'screen_image' => ['required', 'file', 'max:4096'],
        ], [
            'screen_image.required' => 'Choose a picture to upload.',
            'screen_image.max' => 'The picture is too large. A JPG or PNG has to be smaller than 2 MB, a GIF smaller than 4 MB.',
        ]);

        $model = (string) $validated['screen_model'];

        try {
            app(StripeTerminalSplashScreenService::class)->upload($gym, $model, $request->file('screen_image'));
        } catch (\Throwable $e) {
            // The model goes back with the error so the page can print it
            // under the reader it belongs to.
            return back()
                ->withErrors(['screen_image' => $this->cardReaderErrorMessage($e)])
                ->withInput(['screen_model' => $model]);
        }

        return back()->with('success', sprintf(
            'The picture is saved for every %s. %s',
            StripeTerminalReader::modelNameFor($model),
            $this->cardReaderScreenDelay($model)
        ));
    }

    /**
     * Take the gym's picture off one reader model.
     */
    public function removeCardReaderScreen(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'screen_model' => ['required', 'string', 'max:64'],
        ]);

        $model = (string) $validated['screen_model'];

        try {
            $showing = app(StripeTerminalSplashScreenService::class)->remove($gym, $model);
        } catch (\Throwable $e) {
            return back()->with('error', $this->cardReaderErrorMessage($e));
        }

        return back()->with('success', sprintf(
            $showing === StripeTerminalSplashScreenService::SOURCE_LOGO
                ? 'The picture is removed from every %s, which goes back to your gym logo. %s'
                : 'The picture is removed from every %s, which goes back to the standard Stripe screen. %s',
            StripeTerminalReader::modelNameFor($model),
            $this->cardReaderScreenDelay($model)
        ));
    }

    /**
     * Put the gym's logo back on one reader model, over an uploaded picture or
     * the standard Stripe screen.
     */
    public function useLogoOnCardReaderScreen(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'screen_model' => ['required', 'string', 'max:64'],
        ]);

        $model = (string) $validated['screen_model'];

        try {
            $changed = app(StripeTerminalSplashScreenService::class)->applyLogo($gym, $model);
        } catch (\Throwable $e) {
            return back()->with('error', $this->cardReaderErrorMessage($e));
        }

        if ($changed === 0) {
            return back()->with('error', 'There is no gym logo to put on the reader. Add one under General settings first.');
        }

        return back()->with('success', sprintf(
            'Every %s now shows your gym logo. %s',
            StripeTerminalReader::modelNameFor($model),
            $this->cardReaderScreenDelay($model)
        ));
    }

    /**
     * When the change actually lands on the reader.
     *
     * A countertop reader talks to Stripe itself and picks the picture up on
     * its own. A handheld has no connection of its own, so it only hears about
     * it the next time a terminal holds it over Bluetooth.
     */
    protected function cardReaderScreenDelay(string $deviceType): string
    {
        return in_array($deviceType, StripeTerminalReader::MOBILE_DEVICE_TYPES, true)
            ? 'Each reader changes next time a terminal connects to it.'
            : 'Readers can take up to 10 minutes to change.';
    }

    /**
     * Stripe's reader errors name something the owner can act on — a stale
     * pairing code, an address it will not accept — so they are shown as sent
     * rather than replaced with a generic failure.
     */
    protected function cardReaderErrorMessage(\Throwable $e): string
    {
        $message = trim($e->getMessage());

        return $message !== ''
            ? $message
            : 'Stripe could not be reached. Try again in a moment.';
    }

    /**
     * Update kiosk settings.
     */
    public function updateKiosk(Request $request): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'enabled' => ['boolean'],
            'allow_guest_checkin' => ['boolean'],
            'require_waiver' => ['boolean'],
            'show_mascot' => ['boolean'],
            'show_feedback_prompt' => ['boolean'],
            'registration_fingerprint_precheck' => ['boolean'],
            'registration_require_email_otp' => ['boolean'],
            'registration_collect_fingerprint' => ['boolean'],
            'registration_collect_photo' => ['boolean'],
            'idle_timeout' => ['integer', 'min:30', 'max:300'],
            'theme' => ['in:light,dark'],
            'camera_rotation' => ['nullable', 'integer', 'in:0,90,180,270'],
            'check_in_methods' => ['nullable', 'array'],
            'check_in_methods.*' => ['in:pin,qr_code,fingerprint,rfid'],
        ]);

        $requestedMethods = $validated['check_in_methods'] ?? [];
        $requestedMethods = is_array($requestedMethods) ? $requestedMethods : [];

        $packageAllowed = [];
        if ($gym->hasFeature('kiosk_pin')) {
            $packageAllowed[] = 'pin';
        }
        if ($gym->hasFeature('kiosk_qr_code')) {
            $packageAllowed[] = 'qr_code';
        }
        if ($gym->hasFeature('fingerprint')) {
            $packageAllowed[] = 'fingerprint';
        }
        if ($gym->hasFeature('kiosk_rfid')) {
            $packageAllowed[] = 'rfid';
        }

        $validated['check_in_methods'] = array_values(array_intersect($requestedMethods, $packageAllowed));

        // Merge with existing settings so we don't accidentally drop unrelated kiosk keys.
        $existing = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : [];
        $next = array_merge($existing, $validated);

        $gym->update([
            'kiosk_settings' => $next,
        ]);

        // Backwards-compat: push legacy global settings to active links that
        // don't yet have link-level terminal settings configured.
        KioskLink::query()
            ->where('gym_id', (int) $gym->id)
            ->whereNull('revoked_at')
            ->get()
            ->each(function (KioskLink $link) use ($gym): void {
                $currentSettings = is_array($link->settings ?? null) ? $link->settings : [];
                if ($currentSettings !== []) {
                    return;
                }

                $link->forceFill([
                    'settings' => $this->resolveTerminalSettingsForLink($gym, (string) $link->type, $link),
                ])->save();
            });

        return back()->with('success', 'Kiosk settings updated.');
    }

    /**
     * Display notification settings.
     */
    public function notifications(Request $request, NotificationSettingsPayload $payload): View
    {
        $gym = Gym::findOrFail($request->user()->gym_id);

        return view('settings.notifications', [
            'notificationSettings' => $payload->build($request->user(), $gym),
        ]);
    }

    /**
     * Update staff notification preferences. Accepts a map of notification
     * key => partial fields, so a single channel toggle and a full details
     * form save go through the same endpoint.
     */
    public function updateNotifications(Request $request, NotificationSettingsPayload $payload)
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        $validated = $request->validate([
            'notifications' => ['required', 'array'],
            'notifications.*' => ['array'],
        ]);

        GymStaffNotificationSettings::apply($gym, $validated['notifications']);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Notification settings saved.',
                'settings' => $payload->build($request->user(), $gym->refresh()),
            ]);
        }

        return back()->with('success', 'Notification settings updated.');
    }

    /**
     * Database cleanup page.
     */
    public function databaseCleanupPage(Request $request): View
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        $deletedUsersCount = User::onlyTrashed()->where('gym_id', $gym->id)->count();

        return view('settings.database-cleanup', compact('gym', 'deletedUsersCount'));
    }

    /**
     * Permanently remove old soft-deleted records for this gym.
     */
    public function runDatabaseCleanup(Request $request, DatabaseCleanupService $cleanupService): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gymId = (int) $request->user()->gym_id;

        $validated = $request->validate([
            'retention_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        $retentionDays = (int) ($validated['retention_days'] ?? 30);
        $results = $cleanupService->cleanupGym($gymId, $retentionDays);

        if (! $results) {
            return back()->with('success', 'Database cleanup complete — nothing to remove.');
        }

        $parts = [];
        foreach ($results as $key => $count) {
            $label = str_replace('_', ' ', $key);
            $parts[] = $count.' '.$label;
        }

        return back()->with('success', 'Database cleanup complete — removed: '.implode(', ', $parts).'.');
    }

    /**
     * Remove fingerprint-engine enrollments for users that no longer exist (or are soft-deleted) in this gym.
     */
    public function cleanupBiometricEnrollments(Request $request, BiometricService $biometricService): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gymId = (int) $request->user()->gym_id;

        // Default query excludes soft-deleted rows (SoftDeletes global scope).
        $keepUserIds = User::where('gym_id', $gymId)->pluck('id')->all();

        try {
            $result = $biometricService->cleanupOrphanedEnrollments($gymId, $keepUserIds);
        } catch (BiometricException $e) {
            // Most common failure in the field: the remote fingerprint engine is running
            // an older server.js that doesn't have the cleanup endpoint yet.
            if ((int) $e->getCode() === 404 || str_contains($e->getMessage(), 'Not found')) {
                return back()->with('error', 'Fingerprint enrollments cleanup failed: your fingerprint engine is out of date (missing /cleanup/orphaned-enrollments). Update the kiosk service on the gym PC and restart the tunnel/connector, then retry.');
            }

            return back()->with('error', 'Fingerprint enrollments cleanup failed: '.$e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Fingerprint enrollments cleanup failed: '.$e->getMessage());
        }

        if (! ($result['success'] ?? false)) {
            return back()->with('error', 'Fingerprint enrollments cleanup failed.');
        }

        $removed = (int) ($result['cleared_count'] ?? 0);
        $remaining = (int) ($result['remaining_count'] ?? 0);

        return back()->with('success', "Fingerprint enrollments cleanup complete — removed {$removed} stale enrollment(s). Remaining enrollments: {$remaining}.");
    }

    /**
     * Reset fingerprint-engine enrollments for this gym back to an empty state.
     *
     * WARNING: This is destructive; existing fingerprints will need to be re-enrolled.
     */
    public function resetBiometricEnrollments(Request $request, BiometricService $biometricService): RedirectResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gymId = (int) $request->user()->gym_id;

        try {
            $result = $biometricService->resetEnrollments($gymId);
        } catch (BiometricException $e) {
            // Most common failure in the field: the remote fingerprint engine is running
            // an older server.js that doesn't have the reset endpoint yet.
            if ((int) $e->getCode() === 404 || str_contains($e->getMessage(), 'Not found')) {
                return back()->with('error', 'Fingerprint enrollments reset failed: your fingerprint engine is out of date (missing /reset/enrollments). Update the kiosk service on the gym PC and restart the tunnel/connector, then retry.');
            }

            return back()->with('error', 'Fingerprint enrollments reset failed: '.$e->getMessage());
        } catch (\Exception $e) {
            return back()->with('error', 'Fingerprint enrollments reset failed: '.$e->getMessage());
        }

        if (! ($result['success'] ?? false)) {
            return back()->with('error', 'Fingerprint enrollments reset failed.');
        }

        $removed = (int) ($result['cleared_count'] ?? 0);

        return back()->with('success', "Fingerprint enrollments reset complete — cleared {$removed} enrollment(s) for this gym.");
    }

    private function resolveGymAuthLoginUrl(Gym $gym, string $surface): string
    {
        $surface = trim($surface, '/');

        return $this->resolveGymHostedPathUrl($gym, '/'.$surface.'/login');
    }

    private function resolveGymHostedPathUrl(Gym $gym, string $path): string
    {
        $normalizedPath = '/'.ltrim($path, '/');
        $host = $this->resolveGymTenantHost($gym);

        if ($host !== null) {
            return 'https://'.$host.$normalizedPath;
        }

        return url($normalizedPath);
    }

    private function resolveGymTenantHost(Gym $gym): ?string
    {
        // Only once it is live: see Gym::liveCustomDomain().
        $customDomain = $this->normalizeTenantHost($gym->liveCustomDomain());
        if ($customDomain !== '') {
            return $customDomain;
        }

        $baseDomain = $this->normalizeTenantHost((string) config('cluster.cloudflare.base_domain', 'gyms.software'));
        $subdomain = $this->normalizeTenantHost((string) ($gym->subdomain ?? ''));

        if ($subdomain !== '' && $baseDomain !== '') {
            return $subdomain.'.'.$baseDomain;
        }

        $slug = $this->normalizeTenantHost((string) ($gym->slug ?? ''));

        if ($slug !== '' && $baseDomain !== '') {
            return $slug.'.'.$baseDomain;
        }

        return null;
    }

    private function normalizeTenantHost(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (str_contains($value, '://')) {
            $parsedHost = parse_url($value, PHP_URL_HOST);
            $value = is_string($parsedHost) ? $parsedHost : '';
        } else {
            $value = preg_replace('#^https?://#i', '', $value) ?? $value;
            $value = explode('/', $value, 2)[0];
        }

        return strtolower(trim($value, '.'));
    }
}
