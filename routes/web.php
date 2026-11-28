<?php

use App\Http\Controllers\Addons\HardwareController as AddonHardwareController;
use App\Http\Controllers\Addons\PackageAddonsController as AddonPackageAddonsController;
use App\Http\Controllers\Addons\SmsController as AddonSmsController;
use App\Http\Controllers\Admin\AdminBillingController;
use App\Http\Controllers\Admin\AdminBillingSettingsController;
use App\Http\Controllers\Admin\AdminClusterSyncJobController;
use App\Http\Controllers\Admin\AdminConversationApiController;
use App\Http\Controllers\Admin\AdminEmailPackageController;
use App\Http\Controllers\Admin\AdminGymController;
use App\Http\Controllers\Admin\AdminGymInvitationController;
use App\Http\Controllers\Admin\AdminAdvancedSettingsController;
use App\Http\Controllers\Admin\AdminIntegrationSettingsController;
use App\Http\Controllers\Admin\AdminGymPackageController;
use App\Http\Controllers\Admin\AdminKioskAppReleaseController;
use App\Http\Controllers\Admin\AdminLoginAttemptController;
use App\Http\Controllers\Admin\AdminMailHistoryController;
use App\Http\Controllers\Admin\AdminMailQueueController;
use App\Http\Controllers\Admin\AdminPackageAddonController;
use App\Http\Controllers\Admin\AdminReachAutomationController;
use App\Http\Controllers\Admin\AdminReachCampaignController;
use App\Http\Controllers\Admin\AdminReachEditorController;
use App\Http\Controllers\Admin\AdminReachConversationController;
use App\Http\Controllers\Admin\AdminReachPushNotificationController;
use App\Http\Controllers\Admin\AdminReachSendEmailController;
use App\Http\Controllers\Admin\AdminReachSmsController;
use App\Http\Controllers\Admin\AdminReachTemplateController;
use App\Http\Controllers\Admin\AdminGymReportsController;
use App\Http\Controllers\Admin\AdminUserReportsController;
use App\Http\Controllers\Admin\AdminReportScheduleController;
use App\Http\Controllers\Admin\AdminRevenueReportsController;
use App\Http\Controllers\Admin\AdminErrorReportsController;
use App\Http\Controllers\Admin\AdminServerReportsController;
use App\Http\Controllers\Admin\AdminSystemReportsController;
use App\Http\Controllers\Admin\AdminServerController;
use App\Http\Controllers\Admin\AdminServerLaunchController;
use App\Http\Controllers\Admin\AdminSecuritySettingsController;
use App\Http\Controllers\Admin\AdminSettingsController;
use App\Http\Controllers\Admin\AdminEmailSettingsController;
use App\Http\Controllers\Admin\AdminSmsSettingsController;
use App\Http\Controllers\Admin\AdminLocalizationSettingsController;
use App\Http\Controllers\Admin\AdminMaintenanceSettingsController;
use App\Http\Controllers\Admin\AdminSystemSettingsController;
use App\Http\Controllers\Admin\AdminShopHardwareController;
use App\Http\Controllers\Admin\AdminShopOrderController;
use App\Http\Controllers\Admin\AdminSmsPackagesController;
use App\Http\Controllers\Admin\AdminEnquiryController;
use App\Http\Controllers\Admin\AdminSupportTicketController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Api\SuperAdminDashboardController;
use App\Http\Controllers\Auth\StaffInvitationAcceptanceController;
use App\Http\Controllers\Auth\WebAuthnController;
use App\Http\Controllers\Billing\PackageAddonController;
use App\Http\Controllers\ClassController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmailUnsubscribeController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\Gym\GoCardlessMembersController;
use App\Http\Controllers\Gym\MemberSupportCaseController as GymMemberSupportCaseController;
use App\Http\Controllers\GymMediaController;
use App\Http\Controllers\KioskController;
use App\Http\Controllers\KioskAppDownloadController;
use App\Http\Controllers\PublicKioskAppDownloadController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MemberPortal\MemberBillingController;
use App\Http\Controllers\MemberPortal\MemberClassBookingController;
use App\Http\Controllers\MemberPortal\MemberPortalController;
use App\Http\Controllers\MemberPortal\MemberProfileController;
use App\Http\Controllers\MemberPortal\MemberVisitsController;
use App\Http\Controllers\MemberPortal\MemberSupportCaseController as MemberPortalSupportCaseController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\OwnerOnboardingController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\Pos\PosCustomersController;
use App\Http\Controllers\Pos\PosOperationsController;
use App\Http\Controllers\Pos\PosOrdersController;
use App\Http\Controllers\Pos\PosPaymentsController;
use App\Http\Controllers\Pos\PosProductsController;
use App\Http\Controllers\Pos\PosRegisterController;
use App\Http\Controllers\Pos\PosSettingsController;
use App\Http\Controllers\Pos\PosSyncController;
use App\Http\Controllers\Reach\AutomationController;
use App\Http\Controllers\Reach\CampaignController;
use App\Http\Controllers\Reach\EditorController as ReachEditorController;
use App\Http\Controllers\Reach\ConversationController;
use App\Http\Controllers\Reach\PushNotificationController;
use App\Http\Controllers\Reach\TemplateController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\Settings\AccessController;
use App\Http\Controllers\Settings\BillingPaymentsController;
use App\Http\Controllers\Settings\GoCardlessConnectionController;
use App\Http\Controllers\Settings\LocalizationController;
use App\Http\Controllers\Settings\StripeAccountOnboardingController;
use App\Http\Controllers\Settings\StripeConnectionController;
use App\Http\Controllers\Settings\WebsiteMediaController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\TenantWebsite\PublicContactEnquiryController;
use App\Http\Controllers\TenantWebsite\WebsiteMembershipCheckoutController;
use App\Http\Controllers\TenantWebsiteController;
use App\Http\Controllers\WebcamCaptureController;
use App\Http\Controllers\Webhooks\GoCardlessWebhookController;
use App\Http\Controllers\Webhooks\StripeAccountEventController;
use App\Http\Controllers\Webhooks\StripeWebhookController;
use App\Http\Controllers\Webhooks\TwilioWebhookController;
use App\Http\Middleware\EnsureGymBillingCurrency;
use App\Http\Middleware\EnsureGymFeatureEnabled;
use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Http\Middleware\EnsureGymOwner;
use App\Http\Middleware\EnsureGymSettingEnabled;
use App\Services\LocaleResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::get('/', [TenantWebsiteController::class, 'root'])->name('home');
Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');
Route::match(['GET', 'POST'], '/email/unsubscribe', EmailUnsubscribeController::class)
    ->middleware('signed')
    ->name('email.unsubscribe');

$supportedLocaleSegments = app(LocaleResolver::class)->supportedLocaleSegments();
if ($supportedLocaleSegments !== []) {
    Route::pattern('locale', implode('|', array_map(
        static fn (string $segment): string => preg_quote($segment, '/'),
        $supportedLocaleSegments
    )));
}

// Public marketing/legal pages
Route::get('/privacy', function () {
    return redirect()->route('privacy.localized', [
        'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('privacy');
Route::get('/terms', function () {
    return redirect()->route('terms.localized', [
        'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('terms');
Route::get('/acceptable-use', function () {
    return redirect()->route('acceptable-use.localized', [
        'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('acceptable-use');
// Domain ownership notice for the registrar (Spaceship). Served at the bare
// path with no locale redirect so the checker gets a 200 on the exact URL.
Route::view('/domainowner', 'marketing.domain-owner')->middleware('route.surface:master')->name('domain-owner');
Route::get('/contact', [TenantWebsiteController::class, 'contact'])->name('contact');
Route::get('/gyms/{gym}/public-logo', [GymMediaController::class, 'publicLogo'])->name('gyms.logo.public');
Route::get('/gyms/{gym}/public-logo-light', [GymMediaController::class, 'publicLightLogo'])->name('gyms.logo.light.public');
Route::get('/kiosk/member-registration/{member}/confirm-email', [KioskController::class, 'confirmMemberRegistrationEmail'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('kiosk.member-registration.confirm-email');
// Opened on the member's phone part-way through signing up at a kiosk, before
// any member row exists. The GET only draws a button; the POST is what marks
// the address verified, so a mail scanner fetching the link cannot do it for
// them.
Route::get('/kiosk/register/verify-email/{linkToken}', [KioskController::class, 'showMemberRegistrationEmailVerification'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('kiosk.member-registration.verify-email');
Route::post('/kiosk/register/verify-email/{linkToken}', [KioskController::class, 'confirmMemberRegistrationEmailVerification'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('kiosk.member-registration.verify-email.confirm');
Route::post('/contact', [ContactController::class, 'store'])
    ->middleware(['route.surface:master', 'throttle:contact-form'])
    ->name('contact.submit');
Route::post('/contact/enquiry', [PublicContactEnquiryController::class, 'store'])
    ->middleware(['route.surface:tenant', 'throttle:contact-form'])
    ->name('tenant.website.contact.enquiry.store');
// Unprefixed master marketing pages exist only as entry points: redirect to
// the locale-prefixed canonical URL, keeping safe query params (currency,
// tracking) but never letting the query override the locale segment.
$redirectToLocalizedMarketingPage = static function (string $localizedRouteName): Closure {
    return static function (Request $request) use ($localizedRouteName) {
        $query = \Illuminate\Support\Arr::except($request->query(), ['locale', '_token']);

        return redirect()->route($localizedRouteName, array_merge(
            ['locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale())],
            $query
        ));
    };
};

Route::get('/solutions', $redirectToLocalizedMarketingPage('solutions.localized'))->middleware('route.surface:master')->name('solutions');
Route::get('/solutions/gyms', function () {
    return redirect()->route('solutions.gyms.localized', [
        'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('solutions.gyms');
Route::get('/solutions/yoga-studio-management', function () {
    return redirect()->route('solutions.yoga.localized', [
        'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('solutions.yoga');
Route::get('/solutions/personal-trainer-software', function () {
    return redirect()->route('solutions.personal-training.localized', [
        'locale' => app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('solutions.personal-training');
Route::get('/solutions/cycling-studio-software', function () {
    return redirect()->route('solutions.cycling.localized', [
        'locale' => app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('solutions.cycling');
Route::get('/solutions/wellness-studio-management-software', function () {
    return redirect()->route('solutions.wellness.localized', [
        'locale' => app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('solutions.wellness');
Route::get('/solutions/pilates-management-software', function () {
    return redirect()->route('solutions.pilates.localized', [
        'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('solutions.pilates');
Route::get('/solutions/boxing-gym-management-software', function () {
    return redirect()->route('solutions.boxing.localized', [
        'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('solutions.boxing');
Route::get('/solutions/mixed-martial-arts-mma-gym-software', function () {
    return redirect()->route('solutions.martial-arts.localized', [
        'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('solutions.martial-arts');
Route::get('/features', $redirectToLocalizedMarketingPage('features.localized'))->middleware('route.surface:master')->name('features');
// Feature detail pages — static first segment, registered before the /{locale} wildcard routes.
Route::get('/features/membership-management-software', $redirectToLocalizedMarketingPage('features.membership-management.localized'))->middleware('route.surface:master')->name('features.membership-management');
Route::get('/features/branded-mobile-app', $redirectToLocalizedMarketingPage('features.branded-mobile-app.localized'))->middleware('route.surface:master')->name('features.branded-mobile-app');
Route::get('/features/class-scheduling', $redirectToLocalizedMarketingPage('features.class-scheduling.localized'))->middleware('route.surface:master')->name('features.class-scheduling');
Route::get('/features/member-crm', $redirectToLocalizedMarketingPage('features.member-crm.localized'))->middleware('route.surface:master')->name('features.member-crm');
Route::get('/features/staff-management', $redirectToLocalizedMarketingPage('features.staff-management.localized'))->middleware('route.surface:master')->name('features.staff-management');
Route::get('/features/cloud-access-control', $redirectToLocalizedMarketingPage('features.access-control.localized'))->middleware('route.surface:master')->name('features.access-control');
Route::get('/features/billing-and-payments', $redirectToLocalizedMarketingPage('features.billing-and-payments.localized'))->middleware('route.surface:master')->name('features.billing-and-payments');
Route::get('/features/reports', $redirectToLocalizedMarketingPage('features.reports.localized'))->middleware('route.surface:master')->name('features.reports');
Route::get('/features/multi-location', $redirectToLocalizedMarketingPage('features.multi-location.localized'))->middleware('route.surface:master')->name('features.multi-location');
Route::get('/solutions/fitness-studio-management-software', function () {
    return redirect()->route('solutions.fitness.localized', [
        'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
    ]);
})->middleware('route.surface:master')->name('solutions.fitness');
Route::get('/pricing', $redirectToLocalizedMarketingPage('pricing.localized'))->middleware('route.surface:master')->name('pricing');
Route::get('/customers', $redirectToLocalizedMarketingPage('customers.localized'))->middleware('route.surface:master')->name('customers');
Route::get('/resources', $redirectToLocalizedMarketingPage('resources.localized'))->middleware('route.surface:master')->name('resources');
Route::get('/resources/help-center', $redirectToLocalizedMarketingPage('resources.help-center.localized'))->middleware('route.surface:master')->name('resources.help-center');
Route::middleware(['route.surface:master', \App\Http\Middleware\ProtectKioskDownloads::class])->group(function () use ($redirectToLocalizedMarketingPage) {
    Route::get('/resources/downloads', $redirectToLocalizedMarketingPage('resources.downloads.localized'))->name('resources.downloads');
    Route::post('/resources/downloads/unlock', [PublicKioskAppDownloadController::class, 'unlock'])->name('resources.downloads.unlock');
    Route::post('/resources/downloads/lock', [PublicKioskAppDownloadController::class, 'lock'])->name('resources.downloads.lock');
    Route::get('/resources/downloads/kiosks/{type}/download', [PublicKioskAppDownloadController::class, 'latest'])
        ->whereIn('type', \App\Support\Kiosk\KioskAppFlavors::types())->name('resources.downloads.latest');
    Route::get('/resources/downloads/{release}/download', [PublicKioskAppDownloadController::class, 'download'])
        ->whereUuid('release')->name('resources.downloads.download');
});
Route::get('/resources/blog', $redirectToLocalizedMarketingPage('resources.blog.localized'))->middleware('route.surface:master')->name('resources.blog');
Route::get('/resources/blog/uk-fitness-market-2026', $redirectToLocalizedMarketingPage('resources.blog.uk-fitness-market-2026.localized'))->middleware('route.surface:master')->name('resources.blog.uk-fitness-market-2026');
Route::get('/resources/blog/member-retention-benchmark-2026', $redirectToLocalizedMarketingPage('resources.blog.member-retention-benchmark-2026.localized'))->middleware('route.surface:master')->name('resources.blog.member-retention-benchmark-2026');
Route::get('/resources/blog/uk-gym-membership-prices-2026', $redirectToLocalizedMarketingPage('resources.blog.uk-gym-membership-prices-2026.localized'))->middleware('route.surface:master')->name('resources.blog.uk-gym-membership-prices-2026');
Route::get('/resources/about', $redirectToLocalizedMarketingPage('resources.about.localized'))->middleware('route.surface:master')->name('resources.about');
Route::get('/plans', $redirectToLocalizedMarketingPage('pricing.localized'))->middleware('route.surface:master')->name('plans');
// /{locale} home and /{locale}/contact serve both master and tenant — the controller differentiates.
Route::get('/{locale}', [TenantWebsiteController::class, 'root'])->name('home.localized');
Route::get('/{locale}/contact', [TenantWebsiteController::class, 'contact'])->name('contact.localized');

// Master-only localized routes (legal pages, plans, master contact form POST).
Route::middleware('route.surface:master')->group(function () {
    Route::view('/{locale}/privacy', 'legal.privacy')->name('privacy.localized');
    Route::view('/{locale}/terms', 'legal.terms')->name('terms.localized');
    Route::view('/{locale}/acceptable-use', 'legal.acceptable-use')->name('acceptable-use.localized');
    Route::view('/{locale}/solutions', 'marketing.solutions')->name('solutions.localized');
    Route::view('/{locale}/solutions/gyms', 'marketing.gyms')->name('solutions.gyms.localized');
    Route::view('/{locale}/solutions/yoga-studio-management', 'marketing.yoga')->name('solutions.yoga.localized');
    Route::view('/{locale}/solutions/personal-trainer-software', 'marketing.personal-training')->name('solutions.personal-training.localized');
    Route::view('/{locale}/solutions/cycling-studio-software', 'marketing.cycling')->name('solutions.cycling.localized');
    Route::view('/{locale}/solutions/wellness-studio-management-software', 'marketing.wellness')->name('solutions.wellness.localized');
    Route::view('/{locale}/solutions/fitness-studio-management-software', 'marketing.fitness')->name('solutions.fitness.localized');
    Route::view('/{locale}/solutions/pilates-management-software', 'marketing.pilates')->name('solutions.pilates.localized');
    Route::view('/{locale}/solutions/boxing-gym-management-software', 'marketing.boxing')->name('solutions.boxing.localized');
    Route::view('/{locale}/solutions/mixed-martial-arts-mma-gym-software', 'marketing.martial-arts')->name('solutions.martial-arts.localized');
    Route::view('/{locale}/features', 'marketing.features')->name('features.localized');
    Route::view('/{locale}/features/membership-management-software', 'marketing.features.membership-management-software')->name('features.membership-management.localized');
    Route::view('/{locale}/features/branded-mobile-app', 'marketing.features.branded-mobile-app')->name('features.branded-mobile-app.localized');
    Route::view('/{locale}/features/class-scheduling', 'marketing.features.class-scheduling')->name('features.class-scheduling.localized');
    Route::view('/{locale}/features/member-crm', 'marketing.features.member-crm')->name('features.member-crm.localized');
    Route::view('/{locale}/features/staff-management', 'marketing.features.staff-management')->name('features.staff-management.localized');
    Route::view('/{locale}/features/cloud-access-control', 'marketing.features.cloud-access-control')->name('features.access-control.localized');
    Route::view('/{locale}/features/billing-and-payments', 'marketing.features.billing-and-payments')->name('features.billing-and-payments.localized');
    Route::view('/{locale}/features/reports', 'marketing.features.reports')->name('features.reports.localized');
    Route::view('/{locale}/features/multi-location', 'marketing.features.multi-location')->name('features.multi-location.localized');
    Route::view('/{locale}/pricing', 'plans')->name('pricing.localized');
    Route::view('/{locale}/customers', 'marketing.customers')->name('customers.localized');
    Route::view('/{locale}/resources', 'marketing.resources')->name('resources.localized');
    Route::view('/{locale}/resources/help-center', 'marketing.help-center')->name('resources.help-center.localized');
    Route::middleware(\App\Http\Middleware\ProtectKioskDownloads::class)->group(function () {
        Route::get('/{locale}/resources/downloads', [PublicKioskAppDownloadController::class, 'index'])->name('resources.downloads.localized');
        Route::post('/{locale}/resources/downloads/unlock', [PublicKioskAppDownloadController::class, 'unlock'])->name('resources.downloads.unlock.localized');
        Route::post('/{locale}/resources/downloads/lock', [PublicKioskAppDownloadController::class, 'lock'])->name('resources.downloads.lock.localized');
    });
    Route::view('/{locale}/resources/blog', 'marketing.blog.index')->name('resources.blog.localized');
    Route::view('/{locale}/resources/blog/uk-fitness-market-2026', 'marketing.blog.uk-fitness-market-2026')->name('resources.blog.uk-fitness-market-2026.localized');
    Route::view('/{locale}/resources/blog/member-retention-benchmark-2026', 'marketing.blog.member-retention-benchmark-2026')->name('resources.blog.member-retention-benchmark-2026.localized');
    Route::view('/{locale}/resources/blog/uk-gym-membership-prices-2026', 'marketing.blog.uk-gym-membership-prices-2026')->name('resources.blog.uk-gym-membership-prices-2026.localized');
    Route::view('/{locale}/resources/about', 'marketing.about')->name('resources.about.localized');
    Route::get('/{locale}/plans', function (string $locale) {
        return redirect()->route('pricing.localized', ['locale' => $locale]);
    })->name('plans.localized');
    Route::post('/{locale}/contact', [ContactController::class, 'store'])
        ->middleware('throttle:contact-form')
        ->name('contact.submit.localized');
    // The homepage "Notify me when registration is open" form.
    Route::post('/{locale}/registration-waitlist', [ContactController::class, 'joinRegistrationWaitlist'])
        ->middleware('throttle:registration-waitlist')
        ->name('registration-waitlist.submit.localized');
});

// Tenant locale-prefixed public routes.
Route::middleware('route.surface:tenant')->group(function () {
    Route::get('/{locale}/classes', [TenantWebsiteController::class, 'classes'])
        ->name('tenant.website.classes.localized');
    Route::get('/{locale}/facilities', [TenantWebsiteController::class, 'facilities'])
        ->name('tenant.website.facilities.localized');
    Route::get('/{locale}/memberships', [TenantWebsiteController::class, 'memberships'])
        ->name('tenant.website.memberships.localized');
    Route::get('/{locale}/memberships/checkout', [WebsiteMembershipCheckoutController::class, 'show'])
        ->name('tenant.website.memberships.checkout.show.localized');
    Route::post('/{locale}/memberships/checkout', [WebsiteMembershipCheckoutController::class, 'start'])
        ->name('tenant.website.memberships.checkout.start.localized');
    Route::post('/{locale}/memberships/checkout/email-check', [WebsiteMembershipCheckoutController::class, 'checkEmail'])
        ->name('tenant.website.memberships.checkout.email-check.localized');
    Route::get('/{locale}/memberships/checkout/return', [WebsiteMembershipCheckoutController::class, 'returnPage'])
        ->name('tenant.website.memberships.checkout.return.localized');
    Route::post('/{locale}/contact/enquiry', [PublicContactEnquiryController::class, 'store'])
        ->middleware('throttle:contact-form')
        ->name('tenant.website.contact.enquiry.store.localized');
});
Route::get('/classes', [TenantWebsiteController::class, 'classes'])
    ->middleware('route.surface:tenant')
    ->name('tenant.website.classes');
Route::get('/facilities', [TenantWebsiteController::class, 'facilities'])
    ->middleware('route.surface:tenant')
    ->name('tenant.website.facilities');
Route::get('/memberships', [TenantWebsiteController::class, 'memberships'])
    ->middleware('route.surface:tenant')
    ->name('tenant.website.memberships');
Route::get('/memberships/checkout', [WebsiteMembershipCheckoutController::class, 'show'])
    ->middleware('route.surface:tenant')
    ->name('tenant.website.memberships.checkout.show');
Route::post('/memberships/checkout', [WebsiteMembershipCheckoutController::class, 'start'])
    ->middleware('route.surface:tenant')
    ->name('tenant.website.memberships.checkout.start');
Route::post('/memberships/checkout/email-check', [WebsiteMembershipCheckoutController::class, 'checkEmail'])
    ->middleware('route.surface:tenant')
    ->name('tenant.website.memberships.checkout.email-check');
Route::get('/memberships/checkout/return', [WebsiteMembershipCheckoutController::class, 'returnPage'])
    ->middleware('route.surface:tenant')
    ->name('tenant.website.memberships.checkout.return');

Route::middleware('route.surface:tenant')->group(function () {
    Route::get('/staff/invitations/accept/{token}', [StaffInvitationAcceptanceController::class, 'show'])
        ->name('staff.invitations.accept.show');
    Route::post('/staff/invitations/accept/{token}', [StaffInvitationAcceptanceController::class, 'accept'])
        ->name('staff.invitations.accept.store');
});

// One address, two sitemaps: the controller serves the platform index on the
// admin node's master host and a gym's own website pages on that gym's host.
Route::get('/sitemap.xml', [\App\Http\Controllers\SitemapController::class, 'index'])
    ->middleware('route.surface:master-or-tenant')
    ->name('sitemap');
Route::middleware(['cluster.role:admin', 'route.surface:master'])->group(function () {
    Route::get('/sitemap-{section}.xml', [\App\Http\Controllers\SitemapController::class, 'section'])
        ->where('section', '[a-z]+')
        ->name('sitemap.section');
});

// Kiosk routes (token + secret required)
Route::prefix('kiosk')->name('kiosk.')->middleware('kiosk.secret')->group(function () {
    Route::get('/{token}', [KioskController::class, 'index'])->name('index');
    Route::get('/{token}/feedback', [KioskController::class, 'feedbackForm'])->name('feedback');
    Route::get('/{token}/gym/logo', [KioskController::class, 'gymLogo'])->name('gym.logo');
    // Payload for one screen, so a terminal with client-side navigation can swap
    // screens without rebuilding the whole application.
    Route::get('/{token}/screen/{screen}', [KioskController::class, 'screenPayload'])->name('screen.payload');
    Route::get('/{token}/registration', [KioskController::class, 'registrationPage'])->name('registration');
    Route::get('/{token}/register', [KioskController::class, 'memberRegistrationForm'])->name('register');
    Route::get('/{token}/register/guest', [KioskController::class, 'guestRegistrationForm'])->name('register.guest');
    Route::get('/{token}/checkout', [KioskController::class, 'checkoutPage'])->name('checkout');
    Route::get('/{token}/classes', [KioskController::class, 'classesPage'])->name('classes');
    Route::get('/{token}/pos', [KioskController::class, 'posPage'])->name('pos');
    Route::get('/{token}/pos/transactions/{transactionId}/receipt', [KioskController::class, 'posReceipt'])->name('pos.receipt');
});

Route::prefix('member')
    ->name('member.')
    ->middleware(['route.surface:tenant', 'auth', 'auth.ip_block', 'member.portal', 'password.change.required'])
    ->group(function () {
        Route::get('/dashboard', [MemberPortalController::class, 'dashboard'])->name('dashboard');
        Route::get('/visits', [MemberVisitsController::class, 'show'])->name('visits');
        Route::get('/visits/data', [MemberVisitsController::class, 'data'])->name('visits.data');
        Route::get('/visits/{checkIn}/photo', [MemberVisitsController::class, 'photo'])
            ->whereNumber('checkIn')
            ->name('visits.photo');
        Route::get('/billing', [MemberBillingController::class, 'show'])->name('billing');
        Route::get('/billing/data', [MemberBillingController::class, 'data'])->name('billing.data');
        Route::get('/billing/payments/{payment}/receipt', [MemberBillingController::class, 'receipt'])
            ->whereNumber('payment')
            ->name('billing.receipt');
        Route::get('/billing/setup', [MemberBillingController::class, 'setup'])->name('billing.setup.show');
        Route::post('/billing/setup', [MemberBillingController::class, 'start'])->name('billing.setup.start');
        Route::post('/billing/renewal', [MemberBillingController::class, 'updateRenewal'])
            ->middleware('throttle:20,1')
            ->name('billing.renewal.update');
        Route::post('/billing/card/setup', [MemberBillingController::class, 'startCardSetup'])
            ->middleware('throttle:10,1')
            ->name('billing.card.setup');
        Route::post('/billing/pay-outstanding', [MemberBillingController::class, 'startPayOutstanding'])
            ->middleware('throttle:10,1')
            ->name('billing.pay-outstanding');
        Route::get('/billing/card/return', [MemberBillingController::class, 'cardReturn'])->name('billing.card.return');
        Route::get('/profile', [MemberProfileController::class, 'show'])->name('profile');
        Route::put('/profile/details', [MemberProfileController::class, 'updateDetails'])->name('profile.details.update');
        Route::put('/profile/contact', [MemberProfileController::class, 'updateContact'])->name('profile.contact.update');
        Route::put('/profile/preferences', [MemberProfileController::class, 'updatePreferences'])->name('profile.preferences.update');
        Route::get('/profile/photo', [MemberProfileController::class, 'photo'])->name('profile.photo');
        Route::post('/profile/photo', [MemberProfileController::class, 'updatePhoto'])->name('profile.photo.update');
        Route::put('/profile/password', [MemberProfileController::class, 'updatePassword'])->name('profile.password.update');
        Route::get('/card', [MemberPortalController::class, 'card'])->name('card');
        Route::get('/bookings', [MemberPortalController::class, 'bookings'])->name('bookings');
        Route::get('/classes', [MemberClassBookingController::class, 'index'])->name('classes.index');
        Route::get('/classes/data', [MemberClassBookingController::class, 'data'])->name('classes.data');
        Route::post('/classes/{schedule}/book', [MemberClassBookingController::class, 'book'])
            ->where('schedule', '[0-9]{1,18}')
            ->name('classes.book');
        Route::post('/bookings/{booking}/cancel', [MemberClassBookingController::class, 'cancel'])
            ->where('booking', '[0-9]{1,18}')
            ->name('bookings.cancel');
        Route::get('/support', [MemberPortalSupportCaseController::class, 'index'])->name('support.index');
        Route::get('/support/data', [MemberPortalSupportCaseController::class, 'data'])->name('support.data');
        Route::get('/support/create', [MemberPortalSupportCaseController::class, 'create'])->name('support.create');
        Route::post('/support', [MemberPortalSupportCaseController::class, 'store'])->name('support.store');
        Route::get('/support/{supportTicket}', [MemberPortalSupportCaseController::class, 'show'])
            ->whereNumber('supportTicket')
            ->name('support.show');
        Route::post('/support/{supportTicket}/reply', [MemberPortalSupportCaseController::class, 'reply'])
            ->whereNumber('supportTicket')
            ->name('support.reply');
        Route::post('/support/{supportTicket}/close', [MemberPortalSupportCaseController::class, 'close'])
            ->whereNumber('supportTicket')
            ->name('support.close');
        Route::post('/support/{supportTicket}/reopen', [MemberPortalSupportCaseController::class, 'reopen'])
            ->whereNumber('supportTicket')
            ->name('support.reopen');
    });

Route::get('/billing/gocardless/return', [GoCardlessWebhookController::class, 'returnFromFlow'])
    ->middleware('route.surface:tenant')
    ->name('billing.gocardless.return');

Route::get('/settings/integrations/gocardless/connect/callback', [GoCardlessConnectionController::class, 'callback'])
    ->name('settings.integrations.gocardless.connect.callback');

Route::get('/settings/integrations/stripe/connect/callback', [StripeConnectionController::class, 'callback'])
    ->name('settings.integrations.stripe.connect.callback');

// Authenticated routes
Route::middleware(['auth', 'auth.ip_block', 'staff.portal', 'password.change.required'])->group(function () {
    Route::middleware('owner.onboarding')->group(function () {
        Route::get('/onboarding', [OwnerOnboardingController::class, 'show'])->name('owner.onboarding.show');
        Route::get('/onboarding/server-status', [OwnerOnboardingController::class, 'serverStatus'])->name('owner.onboarding.server-status');
        Route::post('/onboarding/step/{step}', [OwnerOnboardingController::class, 'storeStep'])->name('owner.onboarding.step');
        Route::post('/onboarding/complete', [OwnerOnboardingController::class, 'complete'])->name('owner.onboarding.complete');
    });

    Route::prefix('gym')->group(function () {
        Route::name('gym.')->group(function () {
            Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        });

        Route::prefix('support/members')->name('gym.support.members.')->group(function () {
            Route::get('/', [GymMemberSupportCaseController::class, 'index'])->name('index');
            Route::get('/data', [GymMemberSupportCaseController::class, 'data'])->name('data');
            Route::get('/{supportTicket}', [GymMemberSupportCaseController::class, 'show'])
                ->whereNumber('supportTicket')
                ->name('show');
            Route::post('/{supportTicket}/reply', [GymMemberSupportCaseController::class, 'reply'])
                ->whereNumber('supportTicket')
                ->name('reply');
            Route::post('/{supportTicket}/close', [GymMemberSupportCaseController::class, 'close'])
                ->whereNumber('supportTicket')
                ->name('close');
            Route::post('/{supportTicket}/reopen', [GymMemberSupportCaseController::class, 'reopen'])
                ->whereNumber('supportTicket')
                ->name('reopen');
            Route::post('/{supportTicket}/assign', [GymMemberSupportCaseController::class, 'assign'])
                ->whereNumber('supportTicket')
                ->name('assign');
        });

        // Memberships
        Route::prefix('memberships')->middleware(EnsureGymHasCurrentPlan::class)->name('memberships.')->group(function () {
            // The plans page shows the gym's monthly income per plan, so it is
            // for staff who see the money (finance.view), like the ledger. A
            // coach does not, and the sidebar never offers them this page.
            Route::get('/', [MembershipController::class, 'index'])->middleware('can:view-finance')->name('index');
            // Selling a membership records a card or cash payment and can start
            // access at once, so it is desk work (members.manage), not a coach's.
            Route::get('/create', [MembershipController::class, 'create'])->middleware('can:manage-members')->name('create');
            Route::post('/', [MembershipController::class, 'store'])->middleware('can:manage-members')->name('store');
            Route::get('/plans', [MembershipController::class, 'plans'])->middleware('can:view-finance')->name('plans');
            Route::get('/plans/data', [MembershipController::class, 'plansData'])->middleware('can:view-finance')->name('plans.data');
            // Plans are the gym's prices, so only whoever runs the gym's
            // settings (owner, manager) may create or change them.
            Route::post('/plans', [MembershipController::class, 'storePlan'])->middleware('can:manage-settings')->name('plans.store');
            Route::put('/plans/{plan}', [MembershipController::class, 'updatePlan'])->middleware('can:manage-settings')->name('plans.update');
            Route::post('/plans/{plan}/active', [MembershipController::class, 'setPlanActive'])->middleware('can:manage-settings')->name('plans.active');
            Route::post('/plans/{plan}/duplicate', [MembershipController::class, 'duplicatePlan'])->middleware('can:manage-settings')->name('plans.duplicate');
            Route::post('/plans/{plan}/reorder', [MembershipController::class, 'reorderPlan'])->middleware('can:manage-settings')->name('plans.reorder');
            Route::get('/{membership}', [MembershipController::class, 'show'])->name('show');
            Route::delete('/{membership}', [MembershipController::class, 'destroy'])->name('destroy');
            Route::post('/{membership}/pause', [MembershipController::class, 'pause'])->middleware('can:manage-members')->name('pause');
            Route::post('/{membership}/resume', [MembershipController::class, 'resume'])->middleware('can:manage-members')->name('resume');
            Route::post('/{membership}/cancel', [MembershipController::class, 'cancel'])->middleware('can:manage-members')->name('cancel');
            Route::post('/{membership}/change-plan', [MembershipController::class, 'changePlan'])->middleware('can:manage-members')->name('change-plan');
            Route::post('/{membership}/renew', [MembershipController::class, 'renew'])->middleware('can:manage-members')->name('renew');
            // Turning auto-renew off cancels the member's Direct Debit or card
            // subscription, so it needs the same ability as pause and cancel.
            Route::post('/{membership}/auto-renew', [MembershipController::class, 'updateAutoRenew'])->middleware('can:manage-members')->name('auto-renew');
            Route::get('/{membership}/stripe-card', [MembershipController::class, 'stripeCard'])->name('stripe-card');
            Route::post('/{membership}/record-payment', [MembershipController::class, 'recordOutstandingPayment'])->middleware('can:process-epos')->name('record-payment');
            Route::post('/{membership}/notes', [MembershipController::class, 'updateNotes'])->name('notes');
        });

        // Classes
        Route::prefix('classes')
            ->middleware([EnsureGymHasCurrentPlan::class, EnsureGymFeatureEnabled::class.':classes'])
            ->name('classes.')
            ->group(function () {
                Route::get('/', [ClassController::class, 'index'])->name('index');
                Route::get('/data', [ClassController::class, 'data'])->name('data');
                Route::get('/schedule', [ClassController::class, 'schedule'])->name('schedule');
                Route::get('/schedule/data', [ClassController::class, 'scheduleData'])->name('schedule.data');
                Route::get('/trainers', [ClassController::class, 'trainers'])->name('trainers');
                Route::get('/trainers/data', [ClassController::class, 'trainersData'])->name('trainers.data');
                Route::get('/schedule/create', [ClassController::class, 'createSchedule'])->name('create-schedule');
                Route::post('/schedule/availability', [ClassController::class, 'scheduleAvailability'])->name('schedule.availability');
                Route::post('/schedule', [ClassController::class, 'storeSchedule'])->name('store-schedule');
                Route::get('/schedule/{schedule}', [ClassController::class, 'showSchedule'])->name('show-schedule');
                Route::get('/create', [ClassController::class, 'create'])->name('create');
                Route::post('/', [ClassController::class, 'store'])->name('store');
                Route::get('/{class}', [ClassController::class, 'show'])->name('show');
                Route::get('/{class}/edit', [ClassController::class, 'edit'])->name('edit');
                Route::put('/{class}', [ClassController::class, 'update'])->name('update');
                Route::delete('/{class}', [ClassController::class, 'destroy'])->name('destroy');
                Route::post('/{class}/schedules', [ClassController::class, 'storeSchedule'])->name('schedules.store');
                Route::put('/schedules/{schedule}', [ClassController::class, 'updateSchedule'])->name('schedules.update');
                Route::post('/schedules/{schedule}/cancel', [ClassController::class, 'cancelSchedule'])->name('schedules.cancel');
                Route::delete('/schedules/{schedule}', [ClassController::class, 'destroySchedule'])->name('schedules.destroy');
                Route::get('/schedules/{schedule}/bookings', [ClassController::class, 'bookings'])->name('schedules.bookings');
                Route::post('/bookings', [ClassController::class, 'storeBooking'])->name('bookings.store');
                Route::post('/bookings/{booking}/cancel', [ClassController::class, 'cancelBooking'])->name('bookings.cancel');
                Route::post('/bookings/{booking}/check-in', [ClassController::class, 'checkInBooking'])->name('bookings.check-in');
                Route::post('/bookings/{booking}/no-show', [ClassController::class, 'markNoShow'])->name('bookings.no-show');
                Route::post('/bookings/{booking}/drop-in-paid', [ClassController::class, 'recordDropInPayment'])->name('bookings.drop-in-paid');
            });
    });

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/view', [DashboardController::class, 'ownerDashboard'])->name('dashboard.view');
    Route::get('/dashboard/monitoring', [DashboardController::class, 'monitoring'])->name('dashboard.monitoring');
    Route::get('/dashboard/monitoring/feed', [DashboardController::class, 'monitoringFeed'])->name('dashboard.monitoring.feed');
    Route::post('/dashboard/monitoring/entries/{checkIn}/review', [DashboardController::class, 'reviewMonitoringEntry'])->name('dashboard.monitoring.review');
    Route::post('/dashboard/monitoring/members/{user}/release-hold', [DashboardController::class, 'releaseMemberDeskHold'])->name('dashboard.monitoring.hold.release');
    Route::post('/dashboard/monitoring/members/{user}/reset-presence', [DashboardController::class, 'resetMemberPresence'])->name('dashboard.monitoring.presence.reset');
    Route::post('/dashboard/monitoring/end-of-day', [DashboardController::class, 'runMonitoringEndOfDay'])->name('dashboard.monitoring.end-of-day');
    Route::get('/dashboard/activity', [DashboardController::class, 'activity'])->name('dashboard.activity');
    Route::get('/dashboard/activity/data', [DashboardController::class, 'activityData'])->name('dashboard.activity.data');
    Route::get('/dashboard/activity/export', [DashboardController::class, 'activityExport'])->name('dashboard.activity.export');
    Route::get('/dashboard/activity/live', [DashboardController::class, 'activityLive'])->name('dashboard.activity.live');
    Route::get('/dashboard/occupancy', [DashboardController::class, 'occupancy'])->name('dashboard.occupancy');
    Route::get('/dashboard/pulse', [DashboardController::class, 'pulse'])->name('dashboard.pulse');
    Route::get('/dashboard/recent-check-ins', [DashboardController::class, 'recentCheckIns'])->name('dashboard.recent-check-ins');
    Route::get('/dashboard/chart-data/{type}', [DashboardController::class, 'chartData'])->name('dashboard.chart-data');

    // Webcam capture images (restricted: software admins only)
    Route::get('/webcam-captures/{webcamCapture}/image', [WebcamCaptureController::class, 'image'])
        ->name('webcam-captures.image');

    // Gym media (private; served behind auth + GymPolicy::view)
    Route::get('/gyms/{gym}/logo', [GymMediaController::class, 'logo'])->name('gyms.logo');
    Route::get('/gyms/{gym}/logo-light', [GymMediaController::class, 'lightLogo'])->name('gyms.logo.light');
    Route::get('/gyms/{gym}/banner', [GymMediaController::class, 'banner'])->name('gyms.banner');

    // WebAuthn / Windows Hello (authenticated enrollment)
    Route::prefix('webauthn')->name('webauthn.')->group(function () {
        Route::get('/register/options', [WebAuthnController::class, 'registerOptions'])->name('register.options');
        Route::post('/register', [WebAuthnController::class, 'register'])->name('register');
    });

    // Gym Packages (subscription packages gyms buy from Gyms.Software)
    Route::prefix('packages')->name('packages.')->group(function () {
        Route::get('/', [AdminGymPackageController::class, 'index'])->name('index');
        Route::get('/create', [AdminGymPackageController::class, 'create'])->name('create');
        Route::post('/', [AdminGymPackageController::class, 'store'])->name('store');
        Route::get('/{package}/edit', [AdminGymPackageController::class, 'edit'])->name('edit');
        Route::put('/{package}', [AdminGymPackageController::class, 'update'])->name('update');
        Route::delete('/{package}', [AdminGymPackageController::class, 'destroy'])->name('destroy');
    });

    // Members Management
    Route::prefix('members')->middleware(EnsureGymHasCurrentPlan::class)->name('members.')->group(function () {
        Route::get('/', [MemberController::class, 'index'])->name('index');
        Route::get('/data', [MemberController::class, 'data'])->name('data');
        Route::post('/bulk', [MemberController::class, 'bulk'])->middleware('can:manage-members')->name('bulk');
        // The export is every member's personal details, fingerprint templates
        // included, so it stays with whoever runs the gym's settings.
        Route::get('/export', [MemberController::class, 'export'])
            ->middleware(['can:manage-settings', EnsureGymSettingEnabled::class.':features.member_import_enabled'])
            ->name('export');
        Route::get('/import', [MemberController::class, 'importForm'])
            ->middleware(['can:manage-members', EnsureGymSettingEnabled::class.':features.member_import_enabled'])
            ->name('import.form');
        Route::post('/import', [MemberController::class, 'import'])
            ->middleware(['can:manage-members', EnsureGymSettingEnabled::class.':features.member_import_enabled'])
            ->name('import');
        Route::get('/import/template', [MemberController::class, 'downloadImportTemplate'])
            ->middleware(['can:manage-members', EnsureGymSettingEnabled::class.':features.member_import_enabled'])
            ->name('import.template');
        // Adding a member can put them straight onto a plan with access and
        // no payment, so it needs members.manage, which a coach does not have.
        Route::get('/create', [MemberController::class, 'create'])->middleware('can:manage-members')->name('create');
        Route::post('/', [MemberController::class, 'store'])->middleware('can:manage-members')->name('store');
        Route::get('/{member}', [MemberController::class, 'show'])->name('show');
        Route::get('/{member}/photo', [MemberController::class, 'photo'])->name('photo');
        Route::get('/{member}/edit', [MemberController::class, 'edit'])->name('edit');
        Route::put('/{member}', [MemberController::class, 'update'])->name('update');

        // Fingerprint enrollment management (staff UI)
        Route::post('/{member}/fingerprint', [MemberController::class, 'updateFingerprint'])->name('fingerprint.update');
        Route::delete('/{member}/fingerprint', [MemberController::class, 'deleteFingerprint'])->name('fingerprint.delete');
        Route::post('/{member}/fingerprint/verify', [MemberController::class, 'verifyFingerprintMatch'])->name('fingerprint.verify');
        Route::delete('/{member}/pin', [MemberController::class, 'removePin'])->name('pin.delete');

        Route::delete('/{member}', [MemberController::class, 'destroy'])->name('destroy');
        Route::post('/{member}/check-in', [MemberController::class, 'checkIn'])->name('check-in');
        Route::post('/{member}/regenerate-qr', [MemberController::class, 'regenerateQr'])->name('regenerate-qr');
        Route::post('/{member}/reset-pin', [MemberController::class, 'resetPin'])->name('reset-pin');
        Route::post('/{member}/send-credentials-email', [MemberController::class, 'sendCredentialsEmail'])->name('send-credentials-email');
        Route::post('/{member}/send-manual-email', [MemberController::class, 'sendManualEmail'])->name('send-manual-email');
        Route::post('/{member}/sms-verification/send', [MemberController::class, 'sendSmsVerification'])->name('sms-verification.send');
        Route::post('/{member}/sms-verification/verify', [MemberController::class, 'verifySmsVerification'])->name('sms-verification.verify');
    });

    // Payments (membership billing). The ledger is for staff who see the
    // money (finance.view); the actions below check their own ability.
    Route::get('/payments', [PaymentController::class, 'index'])
        ->middleware(['can:view-finance', EnsureGymHasCurrentPlan::class])
        ->name('payments.index');
    Route::get('/payments/data', [PaymentController::class, 'data'])
        ->middleware(['can:view-finance', EnsureGymHasCurrentPlan::class])
        ->name('payments.data');
    Route::get('/payments/insights', [PaymentController::class, 'insights'])
        ->middleware(['can:view-finance', EnsureGymHasCurrentPlan::class])
        ->name('payments.insights');
    Route::get('/payments/collectable-members', [PaymentController::class, 'collectableMembers'])
        ->middleware(EnsureGymHasCurrentPlan::class)
        ->name('payments.collectable-members');
    Route::post('/payments/collect', [PaymentController::class, 'collect'])
        ->middleware(EnsureGymHasCurrentPlan::class)
        ->name('payments.collect');
    Route::post('/payments/methods', [PaymentController::class, 'updateMethods'])
        ->middleware(EnsureGymHasCurrentPlan::class)
        ->name('payments.methods');
    Route::post('/payments/{payment}/retry', [PaymentController::class, 'retry'])
        ->whereNumber('payment')
        ->middleware(EnsureGymHasCurrentPlan::class)
        ->name('payments.retry');
    // One payment and its receipt are the ledger one row at a time (amount,
    // refunds, notes, the member's details), so they need finance.view too.
    Route::get('/payments/{payment}', [PaymentController::class, 'show'])
        ->whereNumber('payment')
        ->middleware(['can:view-finance', EnsureGymHasCurrentPlan::class])
        ->name('payments.show');
    Route::get('/payments/{payment}/receipt', [PaymentController::class, 'receipt'])
        ->whereNumber('payment')
        ->middleware(['can:view-finance', EnsureGymHasCurrentPlan::class])
        ->name('payments.receipt');
    Route::post('/payments/{payment}/note', [PaymentController::class, 'updateNote'])
        ->whereNumber('payment')
        ->middleware(EnsureGymHasCurrentPlan::class)
        ->name('payments.note');
    Route::post('/payments/{payment}/refund', [PaymentController::class, 'refund'])
        ->whereNumber('payment')
        ->middleware(EnsureGymHasCurrentPlan::class)
        ->name('payments.refund');

    Route::prefix('gym/payments/gocardless')
        ->middleware(EnsureGymHasCurrentPlan::class)
        ->name('gym.payments.gocardless-members.')
        ->group(function () {
            Route::get('/', [GoCardlessMembersController::class, 'index'])->name('index');
            Route::get('/data', [GoCardlessMembersController::class, 'data'])->name('data');
            Route::get('/export', [GoCardlessMembersController::class, 'export'])->name('export');
            Route::get('/{profile}', [GoCardlessMembersController::class, 'show'])->whereNumber('profile')->name('show');
            Route::get('/{profile}/data', [GoCardlessMembersController::class, 'showData'])->whereNumber('profile')->name('show.data');
            Route::get('/{profile}/export', [GoCardlessMembersController::class, 'showExport'])->whereNumber('profile')->name('show.export');
            Route::post('/{profile}/refund', [GoCardlessMembersController::class, 'refund'])->whereNumber('profile')->name('refund');
            Route::post('/{profile}/subscription/pause', [GoCardlessMembersController::class, 'pauseSubscription'])->whereNumber('profile')->name('subscription.pause');
            Route::post('/{profile}/subscription/resume', [GoCardlessMembersController::class, 'resumeSubscription'])->whereNumber('profile')->name('subscription.resume');
            Route::post('/{profile}/mandate/cancel', [GoCardlessMembersController::class, 'cancelMandate'])->whereNumber('profile')->name('mandate.cancel');
            Route::post('/{profile}/instalment-schedules', [GoCardlessMembersController::class, 'createInstalmentSchedule'])->whereNumber('profile')->name('instalment-schedules.store');
            Route::post('/{profile}/instalment-schedules/{schedule}/cancel', [GoCardlessMembersController::class, 'cancelInstalmentSchedule'])->whereNumber('profile')->where('schedule', '[A-Za-z0-9_]+')->name('instalment-schedules.cancel');
            Route::post('/{profile}/outbound-payments', [GoCardlessMembersController::class, 'sendOutboundPayment'])->whereNumber('profile')->name('outbound-payments.store');
            Route::post('/{profile}/outbound-payments/{outbound}/cancel', [GoCardlessMembersController::class, 'cancelOutboundPayment'])->whereNumber('profile')->where('outbound', '[A-Za-z0-9_]+')->name('outbound-payments.cancel');
        });

    // Feedback
    Route::prefix('feedback')->middleware(EnsureGymHasCurrentPlan::class)->name('feedback.')->group(function () {
        Route::get('/', [FeedbackController::class, 'index'])->name('index');
        Route::get('/export', [FeedbackController::class, 'export'])->name('export');
        Route::get('/{feedback}', [FeedbackController::class, 'show'])->name('show');
        Route::post('/{feedback}/respond', [FeedbackController::class, 'respond'])->name('respond');
        Route::patch('/{feedback}/resolve', [FeedbackController::class, 'resolve'])->name('resolve');
        Route::patch('/{feedback}/archive', [FeedbackController::class, 'archive'])->name('archive');
        Route::delete('/{feedback}', [FeedbackController::class, 'destroy'])->name('destroy');
    });

    // Support tickets (gym owners)
    Route::prefix('support-tickets')
        ->middleware([EnsureGymOwner::class])
        ->name('support-tickets.')
        ->group(function () {
            Route::get('/', [SupportTicketController::class, 'index'])->name('index');
            Route::get('/data', [SupportTicketController::class, 'data'])->name('data');
            Route::get('/create', [SupportTicketController::class, 'create'])->name('create');
            Route::post('/', [SupportTicketController::class, 'store'])->name('store');
            Route::get('/{supportTicket}', [SupportTicketController::class, 'show'])
                ->whereNumber('supportTicket')
                ->name('show');
            Route::post('/{supportTicket}/reply', [SupportTicketController::class, 'reply'])
                ->whereNumber('supportTicket')
                ->name('reply');
            Route::post('/{supportTicket}/close', [SupportTicketController::class, 'close'])
                ->whereNumber('supportTicket')
                ->name('close');
            Route::post('/{supportTicket}/reopen', [SupportTicketController::class, 'reopen'])
                ->whereNumber('supportTicket')
                ->name('reopen');
        });

    Route::redirect('/reach/sms', '/addons/sms')->name('reach.sms.index');

    // Reach (Email campaigns / automations)
    Route::prefix('reach')
        ->middleware([
            EnsureGymHasCurrentPlan::class,
            EnsureGymFeatureEnabled::class.':reach',
            EnsureGymOwner::class,
        ])
        ->name('reach.')
        ->group(function () {
            // Self-hosted email editor API (Vue editor island on template/campaign pages)
            Route::prefix('editor')->name('editor.')->group(function () {
                Route::get('/workspace', [ReachEditorController::class, 'workspace'])->name('workspace');
                Route::get('/merge-tags', [ReachEditorController::class, 'mergeTags'])->name('merge-tags');
                Route::get('/saved-rows', [ReachEditorController::class, 'savedRows'])->name('saved-rows');
                Route::post('/templates', [ReachEditorController::class, 'store'])->name('templates.store');
                Route::post('/templates/import-html', [ReachEditorController::class, 'importHtml'])->name('templates.import-html');
                Route::get('/templates/{template}', [ReachEditorController::class, 'show'])->name('templates.show');
                Route::put('/templates/{template}', [ReachEditorController::class, 'update'])->name('templates.update');
                Route::post('/templates/{template}/export-html', [ReachEditorController::class, 'exportHtml'])->name('templates.export-html');
                Route::post('/templates/{template}/send-test', [ReachEditorController::class, 'sendTest'])
                    ->middleware('throttle:reach-test-send')
                    ->name('templates.send-test');
                Route::post('/render', [ReachEditorController::class, 'render'])->name('render');
                Route::post('/previews/dark', [ReachEditorController::class, 'darkPreview'])->name('previews.dark');
                Route::post('/audit', [ReachEditorController::class, 'audit'])->name('audit');
            });

            Route::get('/templates', [TemplateController::class, 'index'])->name('templates.index');
            Route::get('/templates/data', [TemplateController::class, 'data'])->name('templates.data');
            Route::get('/templates/create', [TemplateController::class, 'create'])->name('templates.create');
            Route::post('/templates', [TemplateController::class, 'store'])->name('templates.store');
            Route::post('/templates/install-starters', [TemplateController::class, 'installStarters'])->name('templates.install-starters');
            Route::post('/templates/update-starters', [TemplateController::class, 'updateStarters'])->name('templates.update-starters');
            Route::get('/templates/{template}/edit', [TemplateController::class, 'edit'])->name('templates.edit');
            Route::put('/templates/{template}', [TemplateController::class, 'update'])->name('templates.update');
            Route::post('/templates/{template}/send-test', [TemplateController::class, 'sendTest'])
                ->middleware('throttle:reach-test-send')
                ->name('templates.send-test');
            Route::post('/templates/{template}/duplicate', [TemplateController::class, 'duplicate'])->name('templates.duplicate');
            Route::delete('/templates/{template}', [TemplateController::class, 'destroy'])->name('templates.destroy');
            Route::get('/templates/{template}/preview', [TemplateController::class, 'preview'])->name('templates.preview');

            Route::get('/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
            Route::get('/campaigns/create', [CampaignController::class, 'create'])->name('campaigns.create');
            Route::post('/campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
            Route::get('/campaigns/{campaign}/edit', [CampaignController::class, 'edit'])->name('campaigns.edit');
            Route::put('/campaigns/{campaign}', [CampaignController::class, 'update'])->name('campaigns.update');
            Route::post('/campaigns/{campaign}/queue', [CampaignController::class, 'queue'])->name('campaigns.queue');
            Route::get('/automations', [AutomationController::class, 'index'])->name('automations.index');
            Route::post('/automations', [AutomationController::class, 'update'])->name('automations.update');
            Route::get('/push', [PushNotificationController::class, 'index'])->name('push.index');
            Route::get('/conversations', [ConversationController::class, 'index'])->name('conversations.index');
            Route::get('/conversations/{conversation:uuid}', [ConversationController::class, 'show'])->name('conversations.show');
            Route::post('/conversations/{conversation:uuid}/reply', [ConversationController::class, 'reply'])->name('conversations.reply');
            Route::get('/conversations/attachments/{attachment}', [ConversationController::class, 'downloadAttachment'])->name('conversations.attachments.download');
        });

    Route::get('/hardware', [AddonHardwareController::class, 'index'])
        ->middleware([
            EnsureGymHasCurrentPlan::class,
            EnsureGymOwner::class,
        ])
        ->name('addons.hardware.index');

    Route::get('/hardware/cart', [AddonHardwareController::class, 'cart'])
        ->middleware([
            EnsureGymHasCurrentPlan::class,
            EnsureGymOwner::class,
        ])
        ->name('addons.hardware.cart');

    Route::post('/hardware/orders', [AddonHardwareController::class, 'storeOrder'])
        ->middleware([
            EnsureGymHasCurrentPlan::class,
            EnsureGymOwner::class,
        ])
        ->name('addons.hardware.orders.store');

    // Card payment for a hardware order through Stripe Checkout.
    Route::middleware([
        EnsureGymHasCurrentPlan::class,
        EnsureGymOwner::class,
    ])->where(['orderUuid' => '[0-9a-fA-F-]{36}'])->group(function () {
        Route::post('/hardware/orders/{orderUuid}/pay', [AddonHardwareController::class, 'pay'])->name('addons.hardware.orders.pay');
        Route::get('/hardware/orders/{orderUuid}/paid', [AddonHardwareController::class, 'paid'])->name('addons.hardware.orders.paid');
        Route::get('/hardware/orders/{orderUuid}/cancelled', [AddonHardwareController::class, 'cancelled'])->name('addons.hardware.orders.cancelled');
    });

    Route::prefix('addons')
        ->middleware([
            EnsureGymHasCurrentPlan::class,
            EnsureGymOwner::class,
        ])
        ->name('addons.')
        ->group(function () {
            // Shop → Add-ons: the plan add-ons, on the plan and available to add.
            Route::get('/', [AddonPackageAddonsController::class, 'index'])->name('index');
            Route::redirect('/hardware', '/hardware');
            Route::view('/email', 'addons.email')->name('email.index');

            Route::middleware([
                EnsureGymBillingCurrency::class.':GBP',
            ])->group(function () {
                Route::get('/sms', [AddonSmsController::class, 'index'])->name('sms.index');
                Route::post('/sms/alpha-onboarding', [AddonSmsController::class, 'provisionAlphaOnboarding'])->name('sms.alpha-onboarding.store');
                Route::post('/sms/numbers/search', [AddonSmsController::class, 'searchNumbers'])->name('sms.numbers.search');
                Route::post('/sms/numbers/purchase', [AddonSmsController::class, 'purchaseNumber'])->name('sms.numbers.purchase');
                Route::post('/sms/numbers/resume', [AddonSmsController::class, 'resumeNumber'])->name('sms.numbers.resume');
                Route::get('/sms/top-up', [AddonSmsController::class, 'showTopUp'])->name('sms.topup.show');
                Route::post('/sms/top-up/checkout', [AddonSmsController::class, 'checkout'])->name('sms.topup.checkout');
                Route::get('/sms/top-up/success', [AddonSmsController::class, 'topUpSuccess'])->name('sms.topup.success');
                Route::get('/sms/pricing', [AddonSmsController::class, 'pricing'])->name('sms.pricing');
                Route::put('/sms/alpha-sender', [AddonSmsController::class, 'updateAlphaSender'])->name('sms.alpha-sender.update');
                Route::post('/sms/alpha-sender/registrations', [AddonSmsController::class, 'storeAlphaSenderRegistration'])->name('sms.alpha-sender.registrations.store');
                Route::get('/sms/threads/{user}', [AddonSmsController::class, 'thread'])->name('sms.thread');
                Route::post('/sms/threads/{user}/send', [AddonSmsController::class, 'send'])->name('sms.send');
            });
        });

    // Downloads — the Android kiosk app builds a gym installs on its tablets.
    Route::prefix('kiosk-app')
        ->middleware([EnsureGymHasCurrentPlan::class, EnsureGymFeatureEnabled::class.':kiosk'])
        ->name('kiosk-app.')
        ->group(function () {
            Route::get('/', [KioskAppDownloadController::class, 'index'])->name('index');
            Route::get('/{release}/download', [KioskAppDownloadController::class, 'download'])
                ->where('release', '[0-9a-fA-F-]{36}')
                ->name('download');
        });

    // The till. Two surfaces sell the same stock: the tablet kiosk on a token
    // (routes/api.php) and this one, the staffed register a receptionist works
    // on. Both ring a sale up through App\Services\Pos\PosSaleService.
    //
    // The URL shapes are fixed by the register itself — it builds them as
    // strings in its own code — so /pos/register/{register}/... is not a
    // choice. Route names are pos.*; note that kiosk.pos already exists, so an
    // active-nav check has to be routeIs('pos.*') exactly.
    Route::prefix('pos')
        ->middleware([
            'can:process-epos',
            EnsureGymHasCurrentPlan::class,
            EnsureGymFeatureEnabled::class.':epos',
        ])
        ->name('pos.')
        ->group(function () {
            // The till page. Not in the menu: it opens from the POS app or
            // from the terminal link on the Terminals page, and nothing else.
            Route::get('/', [PosRegisterController::class, 'index'])
                ->middleware(\App\Http\Middleware\RequireTillOpenedFromTerminal::class)
                ->name('index');
            Route::get('/registers/{register}', [PosRegisterController::class, 'show'])
                ->whereNumber('register')
                ->middleware(\App\Http\Middleware\RequireTillOpenedFromTerminal::class)
                ->name('register');

            // A receipt, opened in its own small window from the till.
            Route::get('/sales/{sale}/receipt', [PosOrdersController::class, 'receipt'])
                ->whereNumber('sale')
                ->name('sales.receipt');

            // Card payments. Not tied to one till: the register posts these to
            // URLs it was handed at boot.
            Route::prefix('stripe')->name('stripe.')->group(function () {
                Route::post('/payment-intents', [PosPaymentsController::class, 'webIntent'])->name('payment-intents');
                Route::get('/connection-token', [PosPaymentsController::class, 'connectionToken'])->name('connection-token');
                Route::post('/terminal/payment-intents', [PosPaymentsController::class, 'terminalIntent'])->name('terminal.payment-intents');
                Route::get('/terminal/payment-intents/{reference}', [PosPaymentsController::class, 'terminalStatus'])
                    ->where('reference', '[A-Za-z0-9_-]+')
                    ->name('terminal.status');
                Route::post('/terminal/cancel-action', [PosPaymentsController::class, 'cancelTerminalAction'])->name('terminal.cancel');
                Route::get('/terminal/register-status', [PosPaymentsController::class, 'registerTerminalStatus'])->name('terminal.register-status');
                Route::get('/terminal/available', [PosPaymentsController::class, 'availableTerminals'])->name('terminal.available');
                // A Bluetooth reader has no pairing code, so the till reports
                // the one it found over Bluetooth rather than an owner typing
                // a code into a settings page.
                Route::post('/terminal/mobile-readers', [PosPaymentsController::class, 'registerMobileReader'])->name('terminal.mobile-readers');
                // What the tablet's handheld is doing, for the Terminals page.
                Route::post('/terminal/reader-state', [PosPaymentsController::class, 'reportReaderState'])->name('terminal.reader-state');
                Route::post('/terminal/take-over', [PosPaymentsController::class, 'takeOverTerminal'])->name('terminal.take-over');
            });

            // The shop: what is on sale and how much of it is left. Until the
            // till landed there was no screen for this anywhere.
            Route::prefix('products')->name('products.')->group(function () {
                Route::get('/', [PosProductsController::class, 'index'])->name('index');
                Route::get('/data', [PosProductsController::class, 'data'])->name('data');
                Route::get('/create', [PosProductsController::class, 'create'])->name('create');
                Route::get('/barcode', [PosProductsController::class, 'findByBarcode'])->name('barcode');
                Route::get('/categories', [PosProductsController::class, 'categories'])->name('categories');
                Route::post('/categories', [PosProductsController::class, 'storeCategory'])->name('categories.store');
                // These actions take the id as an int, so the pattern stops at
                // 18 digits: a longer number is a 404, not a type error.
                Route::post('/categories/{category}', [PosProductsController::class, 'updateCategory'])
                    ->where('category', '[0-9]{1,18}')
                    ->name('categories.update');
                Route::post('/', [PosProductsController::class, 'store'])->name('store');
                Route::get('/{product}/edit', [PosProductsController::class, 'edit'])
                    ->where('product', '[0-9]{1,18}')
                    ->name('edit');
                Route::get('/{product}/image', [PosProductsController::class, 'image'])
                    ->where('product', '[0-9]{1,18}')
                    ->name('image');
                Route::post('/{product}', [PosProductsController::class, 'update'])
                    ->where('product', '[0-9]{1,18}')
                    ->name('update');
                Route::post('/{product}/stock', [PosProductsController::class, 'adjustStock'])
                    ->where('product', '[0-9]{1,18}')
                    ->name('stock');
                Route::post('/{product}/image', [PosProductsController::class, 'uploadImage'])
                    ->where('product', '[0-9]{1,18}')
                    ->name('image.upload');
                Route::post('/{product}/delete', [PosProductsController::class, 'destroy'])
                    ->where('product', '[0-9]{1,18}')
                    ->name('destroy');
            });

            // Setting the tills up.
            Route::prefix('settings')->name('settings.')->group(function () {
                Route::get('/', [PosSettingsController::class, 'index'])->name('index');

                Route::get('/registers', [PosSettingsController::class, 'registers'])->name('registers');
                Route::post('/registers', [PosSettingsController::class, 'storeRegister'])->name('registers.store');
                Route::post('/registers/{register}', [PosSettingsController::class, 'updateRegister'])
                    ->where('register', '[0-9]{1,18}')
                    ->name('registers.update');
                Route::post('/registers/{register}/delete', [PosSettingsController::class, 'destroyRegister'])
                    ->where('register', '[0-9]{1,18}')
                    ->name('registers.destroy');

                Route::get('/receipts', [PosSettingsController::class, 'receipts'])->name('receipts');
                Route::post('/receipts', [PosSettingsController::class, 'updateReceipts'])->name('receipts.update');

                Route::get('/payment-methods', [PosSettingsController::class, 'paymentMethods'])->name('payment-methods');
                Route::post('/payment-methods', [PosSettingsController::class, 'updatePaymentMethods'])->name('payment-methods.update');

                Route::get('/printers', [PosSettingsController::class, 'printers'])->name('printers');
                Route::post('/printers', [PosSettingsController::class, 'storePrinter'])->name('printers.store');
                Route::post('/printers/{printer}', [PosSettingsController::class, 'updatePrinter'])
                    ->where('printer', '[0-9]{1,18}')
                    ->name('printers.update');
                Route::post('/printers/{printer}/delete', [PosSettingsController::class, 'destroyPrinter'])
                    ->where('printer', '[0-9]{1,18}')
                    ->name('printers.destroy');
            });

            // Everything the register itself calls, all of it about one till.
            Route::prefix('register/{register}')
                ->where(['register' => '[0-9]{1,18}'])
                ->name('register.')
                ->group(function () {
                    // A till left open all day rotates its token; this is how
                    // the register picks up the new one after a 419.
                    Route::get('/csrf-token', [PosRegisterController::class, 'csrfToken'])->name('csrf');

                    // Offline: the snapshot it wakes up with, the queue it
                    // flushes, and what changed while it was away.
                    Route::post('/bootstrap', [PosSyncController::class, 'bootstrap'])->name('bootstrap');
                    Route::post('/sync', [PosSyncController::class, 'sync'])->name('sync');
                    Route::get('/pull', [PosSyncController::class, 'pull'])->name('pull');
                    // Polled by an open till so an edited price or plan reaches it.
                    Route::get('/catalog-version', [PosSyncController::class, 'catalogVersion'])->name('catalog-version');

                    // Sales.
                    Route::post('/orders/checkout', [PosOrdersController::class, 'checkout'])->name('orders.checkout');
                    Route::post('/orders/hold', [PosOrdersController::class, 'hold'])->name('orders.hold');
                    Route::get('/orders/hub', [PosOrdersController::class, 'hub'])->name('orders.hub');
                    Route::get('/orders/hub/counts', [PosOrdersController::class, 'hubCounts'])->name('orders.hub.counts');
                    Route::get('/orders/by-customer', [PosOrdersController::class, 'byCustomer'])->name('orders.by-customer');
                    Route::get('/hub/dashboard', [PosOrdersController::class, 'hubDashboard'])->name('hub.dashboard');
                    Route::get('/orders/{sale}', [PosOrdersController::class, 'show'])
                        ->whereNumber('sale')
                        ->name('orders.show');
                    Route::get('/orders/{sale}/activity', [PosOrdersController::class, 'activity'])
                        ->whereNumber('sale')
                        ->name('orders.activity');
                    Route::post('/orders/{sale}/void', [PosOrdersController::class, 'void'])
                        ->whereNumber('sale')
                        ->name('orders.void');
                    Route::post('/orders/{sale}/note', [PosOrdersController::class, 'note'])
                        ->whereNumber('sale')
                        ->name('orders.note');
                    Route::post('/orders/{sale}/clear-held', [PosOrdersController::class, 'clearHeld'])
                        ->whereNumber('sale')
                        ->name('orders.clear-held');
                    Route::post('/orders/{sale}/reprint-receipt', [PosOrdersController::class, 'reprintReceipt'])
                        ->whereNumber('sale')
                        ->name('orders.reprint-receipt');
                    Route::post('/sales/{sale}/reorder', [PosOrdersController::class, 'reorder'])
                        ->whereNumber('sale')
                        ->name('sales.reorder');
                    Route::post('/payments/{payment}/refund', [PosOrdersController::class, 'refundPayment'])
                        ->whereNumber('payment')
                        ->name('payments.refund');

                    // Putting a member on the sale.
                    Route::get('/customers/search', [PosCustomersController::class, 'search'])->name('customers.search');
                    Route::post('/customers/quick-create', [PosCustomersController::class, 'quickCreate'])->name('customers.quick-create');
                    Route::post('/customers/scan-qr', [PosCustomersController::class, 'scanQr'])->name('customers.scan-qr');
                    Route::get('/customers/{customer}/detail', [PosCustomersController::class, 'detail'])
                        ->whereNumber('customer')
                        ->name('customers.detail');
                    Route::post('/customers/{customer}/save-details', [PosCustomersController::class, 'saveDetails'])
                        ->whereNumber('customer')
                        ->name('customers.save-details');

                    // The shift: signing on, the drawer, closing the day.
                    Route::post('/shift/authenticate', [PosOperationsController::class, 'authenticateShift'])->name('shift.authenticate');
                    Route::get('/shift/activity', [PosOperationsController::class, 'shiftActivity'])->name('shift.activity');
                    Route::post('/shift/end-day', [PosOperationsController::class, 'endDay'])->name('shift.end-day');
                    Route::get('/cash-drawer/summary', [PosOperationsController::class, 'cashDrawerSummary'])->name('cash-drawer.summary');
                    Route::post('/cash-drawer/event', [PosOperationsController::class, 'cashDrawerEvent'])->name('cash-drawer.event');
                    Route::get('/reports/z-report', [PosOperationsController::class, 'zReport'])->name('reports.z-report');
                    Route::post('/manager-override', [PosOperationsController::class, 'managerOverride'])->name('manager-override');

                    // Which tab has this till open.
                    Route::post('/session/claim', [PosOperationsController::class, 'claimSession'])->name('session.claim');
                    Route::post('/session/heartbeat', [PosOperationsController::class, 'heartbeatSession'])->name('session.heartbeat');
                    Route::post('/session/takeover', [PosOperationsController::class, 'takeoverSession'])->name('session.takeover');
                    Route::post('/session/release', [PosOperationsController::class, 'releaseSession'])->name('session.release');

                    // What the cashier needs to keep an eye on.
                    Route::get('/operations/summary', [PosOperationsController::class, 'operationsSummary'])->name('operations.summary');
                    Route::get('/today-summary', [PosOperationsController::class, 'todaySummary'])->name('today-summary');
                    Route::get('/stock-alerts', [PosOperationsController::class, 'stockAlerts'])->name('stock-alerts');

                    // Hardware on the counter.
                    Route::get('/devices/status', [PosOperationsController::class, 'deviceStatus'])->name('devices.status');
                    Route::post('/devices/cash-drawer/open', [PosOperationsController::class, 'openCashDrawer'])->name('devices.cash-drawer.open');
                    Route::post('/devices/printer', [PosSettingsController::class, 'registerPrinter'])->name('devices.printer');
                    Route::post('/devices/printer/select', [PosSettingsController::class, 'selectPrinter'])->name('devices.printer.select');
                    Route::post('/devices/printer/test', [PosSettingsController::class, 'testPrinter'])->name('devices.printer.test');
                    Route::post('/devices/printer/{printer}/delete', [PosSettingsController::class, 'unregisterPrinter'])
                        ->where('printer', '[0-9]{1,18}')
                        ->name('devices.printer.delete');
                    Route::get('/print-jobs', [PosSettingsController::class, 'printJobs'])->name('print-jobs');
                    // The till app has no way to ask for these itself, so the
                    // till page takes them and says how each one went.
                    Route::post('/print-jobs/claim', [PosSettingsController::class, 'claimPrintJobs'])->name('print-jobs.claim');
                    Route::post('/print-jobs/{job}/result', [PosSettingsController::class, 'reportPrintJobResult'])
                        ->where('job', '[0-9]{1,18}')
                        ->name('print-jobs.result');
                    Route::post('/print-jobs/{job}/retry', [PosSettingsController::class, 'retryPrintJob'])
                        ->where('job', '[0-9]{1,18}')
                        ->name('print-jobs.retry');
                });
        });

    // Reports
    Route::prefix('reports')
        ->middleware(['can:view-reports', EnsureGymHasCurrentPlan::class, EnsureGymFeatureEnabled::class.':reports'])
        ->name('reports.')
        ->group(function () {
            Route::get('/', [ReportController::class, 'index'])->name('index');
            Route::get('/data', [ReportController::class, 'data'])->name('data');
            Route::post('/schedules', [ReportController::class, 'storeSchedule'])->name('schedules.store');
            Route::put('/schedules/{schedule}/toggle', [ReportController::class, 'toggleSchedule'])->name('schedules.toggle');
            Route::delete('/schedules/{schedule}', [ReportController::class, 'destroySchedule'])->name('schedules.destroy');
            Route::get('/revenue', [ReportController::class, 'revenue'])->name('revenue');
            Route::get('/revenue/data', [ReportController::class, 'revenueData'])->name('revenue.data');
            Route::get('/memberships', [ReportController::class, 'memberships'])->name('memberships');
            Route::get('/memberships/data', [ReportController::class, 'membershipsData'])->name('memberships.data');
            Route::get('/attendance', [ReportController::class, 'attendance'])->name('attendance');
            Route::get('/attendance/data', [ReportController::class, 'attendanceData'])->name('attendance.data');
            Route::get('/classes', [ReportController::class, 'classes'])->name('classes');
            Route::get('/classes/data', [ReportController::class, 'classesData'])->name('classes.data');
            Route::get('/export/{type}', [ReportController::class, 'export'])->name('export');
        });

    // Profile
    Route::prefix('profile')->name('profile.')->group(function () {
        Route::get('/', [SettingsController::class, 'profile'])->name('index');
        Route::put('/', [SettingsController::class, 'updateProfile'])->name('update');
        Route::put('/password', [SettingsController::class, 'updatePassword'])->name('password');
        // The PIN the till asks for to open a shift or approve a refund.
        Route::put('/till-pin', [\App\Http\Controllers\Pos\TillPinController::class, 'update'])->name('till-pin');
    });

    // Settings
    Route::prefix('settings')->name('settings.')->group(function () {
        // The settings pages are for whoever runs the gym (settings.view).
        // Their saves refuse anyone else in the controllers; these guards keep
        // the pages themselves, and what they show, away from other staff.
        // Terminals and staff below keep their own checks.
        Route::get('/', [SettingsController::class, 'index'])->middleware('can:manage-settings-hub')->name('index');
        Route::post('/health-check', [SettingsController::class, 'overviewHealthCheck'])->middleware('can:manage-settings-hub')->name('health-check');
        Route::post('/cache/refresh', [SettingsController::class, 'overviewRefreshCache'])->middleware('can:manage-settings-hub')->name('cache.refresh');
        Route::get('/activity', [SettingsController::class, 'overviewActivity'])->middleware('can:manage-settings-hub')->name('activity');
        Route::get('/gym', [SettingsController::class, 'gym'])->middleware('can:manage-settings-hub')->name('gym');
        Route::put('/gym', [SettingsController::class, 'updateGym'])->name('gym.update');
        Route::post('/gym/reset', [SettingsController::class, 'resetGymDefaults'])->name('gym.reset');
        Route::get('/website', [SettingsController::class, 'website'])->middleware('can:manage-settings-hub')->name('website');
        Route::get('/website/classic', [SettingsController::class, 'websiteClassic'])->middleware('can:manage-settings-hub')->name('website.classic');
        Route::get('/website/preview/{page?}', [SettingsController::class, 'websitePreview'])
            ->middleware('can:manage-settings-hub')
            ->whereIn('page', ['home', 'facilities', 'classes', 'memberships', 'contact'])
            ->name('website.preview');
        Route::get('/website/default-source/{page}', [SettingsController::class, 'websiteDefaultSource'])
            ->middleware('can:manage-settings-hub')
            ->whereIn('page', ['home', 'facilities', 'classes', 'memberships', 'contact'])
            ->name('website.default-source');
        Route::put('/website', [SettingsController::class, 'updateWebsite'])->name('website.update');
        Route::prefix('website/media')->name('website.media.')->group(function () {
            Route::get('/catalog', [WebsiteMediaController::class, 'catalog'])->middleware('can:manage-settings-hub')->name('catalog');
            Route::get('/library', [WebsiteMediaController::class, 'library'])->middleware('can:manage-settings-hub')->name('library');
            Route::post('/stage', [WebsiteMediaController::class, 'stage'])->name('stage');
            Route::delete('/stage/{token}', [WebsiteMediaController::class, 'destroy'])->name('stage.destroy');
        });
        // How the gym takes money from its members. The gym's own subscription
        // to this platform is the /billing page below.
        Route::get('/payments', [BillingPaymentsController::class, 'index'])->middleware('can:manage-settings-hub')->name('payments');
        Route::put('/payments', [BillingPaymentsController::class, 'update'])->name('payments.update');
        Route::get('/payments/summary', [BillingPaymentsController::class, 'summary'])->middleware('can:manage-settings-hub')->name('payments.summary');
        Route::post('/payments/test', [BillingPaymentsController::class, 'test'])->name('payments.test');

        // Terminals, entry hardware and the rules the kiosk enforces.
        Route::get('/access', [AccessController::class, 'index'])->middleware(EnsureGymHasCurrentPlan::class)->name('access');
        Route::put('/access', [AccessController::class, 'update'])->middleware(EnsureGymHasCurrentPlan::class)->name('access.update');
        Route::get('/access/health', [AccessController::class, 'health'])->middleware(EnsureGymHasCurrentPlan::class)->name('access.health');
        Route::post('/access/test', [AccessController::class, 'test'])->middleware(EnsureGymHasCurrentPlan::class)->name('access.test');

        Route::get('/billing', [SettingsController::class, 'billing'])->middleware('can:manage-settings-hub')->name('billing');
        Route::get('/billing/invoices/{invoiceKey}.pdf', [SettingsController::class, 'billingInvoicePdf'])
            ->where('invoiceKey', '[A-Za-z0-9_-]+')
            ->name('billing.invoice');
        Route::post('/billing/checkout', [SubscriptionController::class, 'checkout'])->name('billing.checkout');
        Route::post('/billing/addons/{addonKey}', [PackageAddonController::class, 'enable'])->name('billing.addons.enable');
        Route::patch('/billing/addons/{addonKey}', [PackageAddonController::class, 'update'])->name('billing.addons.update');
        Route::delete('/billing/addons/{addonKey}', [PackageAddonController::class, 'disable'])->name('billing.addons.disable');
        Route::get('/billing/success', [SubscriptionController::class, 'success'])->name('billing.success');
        Route::get('/billing/cancel', [SubscriptionController::class, 'cancel'])->name('billing.cancel');
        Route::get('/billing/portal', [SubscriptionController::class, 'portal'])->name('billing.portal');
        Route::post('/billing/cancel-subscription', [SubscriptionController::class, 'cancelSubscription'])->name('billing.cancel-subscription');
        Route::post('/billing/resume-subscription', [SubscriptionController::class, 'resumeSubscription'])->name('billing.resume-subscription');
        Route::get('/integrations', [SettingsController::class, 'integrations'])->middleware(['can:manage-settings-hub', EnsureGymHasCurrentPlan::class])->name('integrations');
        Route::post('/integrations/mailcow/provision', [SettingsController::class, 'provisionMailcowInbox'])
            ->middleware([EnsureGymHasCurrentPlan::class, EnsureGymOwner::class])
            ->name('integrations.mailcow.provision');
        Route::post('/integrations/mailcow/verify-nameservers', [SettingsController::class, 'verifyMailcowNameservers'])
            ->middleware([EnsureGymHasCurrentPlan::class, EnsureGymOwner::class])
            ->name('integrations.mailcow.verify-nameservers');
        Route::match(['get', 'post'], '/integrations/gocardless/connect', [GoCardlessConnectionController::class, 'start'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.gocardless.connect.start');
        Route::delete('/integrations/gocardless/connect', [GoCardlessConnectionController::class, 'disconnect'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.gocardless.connect.disconnect');
        Route::put('/integrations/gocardless', [SettingsController::class, 'updateGoCardlessIntegration'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.gocardless.update');
        Route::post('/integrations/gocardless/test', [SettingsController::class, 'testGoCardlessIntegration'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.gocardless.test');
        Route::match(['get', 'post'], '/integrations/stripe/connect', [StripeConnectionController::class, 'start'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.stripe.connect.start');
        Route::delete('/integrations/stripe/connect', [StripeConnectionController::class, 'disconnect'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.stripe.connect.disconnect');
        // POST only: this one creates a Stripe account, and a GET would fire
        // on a link prefetch.
        Route::post('/integrations/stripe/account', [StripeAccountOnboardingController::class, 'start'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.stripe.account.start');
        // Stripe sends the owner to these two itself: refresh when the
        // onboarding link it was given has expired, finish when they are done.
        Route::get('/integrations/stripe/account/refresh', [StripeAccountOnboardingController::class, 'refresh'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.stripe.account.refresh');
        Route::get('/integrations/stripe/account/return', [StripeAccountOnboardingController::class, 'finish'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.stripe.account.finish');
        Route::put('/integrations/stripe', [SettingsController::class, 'updateStripeIntegration'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.stripe.update');
        Route::post('/integrations/stripe/test', [SettingsController::class, 'testStripeIntegration'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.stripe.test');
        Route::put('/integrations/paypal', [SettingsController::class, 'updatePayPalIntegration'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.paypal.update');
        Route::post('/integrations/paypal/test', [SettingsController::class, 'testPayPalIntegration'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.paypal.test');
        Route::put('/integrations/google-analytics', [SettingsController::class, 'updateGoogleAnalyticsIntegration'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.google-analytics.update');
        Route::put('/integrations/biometric', [SettingsController::class, 'updateBiometric'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.biometric.update');
        Route::put('/integrations/turnstile-relay', [SettingsController::class, 'updateTurnstileRelaySettings'])->middleware(EnsureGymHasCurrentPlan::class)->name('integrations.turnstile-relay.update');
        Route::get('/staff', [SettingsController::class, 'staff'])->middleware(EnsureGymOwner::class)->name('staff');
        Route::get('/staff/activity', [SettingsController::class, 'staffActivity'])->middleware(EnsureGymOwner::class)->name('staff.activity');
        Route::post('/staff/invite', [SettingsController::class, 'inviteStaff'])->middleware(EnsureGymOwner::class)->name('staff.invite');
        Route::post('/staff/invitations/{staffInvitation}/resend', [SettingsController::class, 'resendStaffInvite'])->middleware(EnsureGymOwner::class)->name('staff.resend');
        Route::delete('/staff/invitations/{staffInvitation}', [SettingsController::class, 'cancelStaffInvite'])->middleware(EnsureGymOwner::class)->name('staff.invitation.cancel');
        Route::put('/staff/{user}', [SettingsController::class, 'updateStaff'])->middleware(EnsureGymOwner::class)->name('staff.update');
        Route::delete('/staff/{user}', [SettingsController::class, 'removeStaff'])->middleware(EnsureGymOwner::class)->name('staff.remove');
        Route::get('/kiosk', [SettingsController::class, 'kiosk'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk');
        Route::put('/kiosk', [SettingsController::class, 'updateKiosk'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.update');
        Route::get('/kiosk/links', [SettingsController::class, 'kioskLinks'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.links.index');
        // Whether each terminal's app is open and showing its options, so the
        // YES/NO on the Terminals page keeps up without a reload.
        Route::get('/kiosk/links/app-activity', [SettingsController::class, 'kioskLinkAppActivity'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.links.app-activity');
        // Compatibility path for older terminal setup pages.
        Route::put('/kiosk/links/turnstile-relay', [SettingsController::class, 'updateTurnstileRelaySettings'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.links.turnstile-relay.update');
        // The PIN that opens a kiosk tablet's hidden admin menu (eight taps, bottom right).
        Route::put('/kiosk/admin-pin', [SettingsController::class, 'updateKioskAdminPin'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.admin-pin.update');
        // One switch for site visitors across sign-in, registration and sign-out terminals.
        Route::put('/kiosk/site-visitors', [SettingsController::class, 'updateKioskSiteVisitors'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.site-visitors.update');
        Route::post('/kiosk/links/{type}/rotate/{tier?}', [SettingsController::class, 'rotateKioskLink'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.links.rotate');
        Route::post('/kiosk/links/{type}/revoke/{tier?}', [SettingsController::class, 'revokeKioskLink'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.links.revoke');
        Route::post('/kiosk/links/{type}/pair/{tier?}', [SettingsController::class, 'pairKioskLink'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.links.pair');
        Route::put('/kiosk/links/{type}/settings/{tier?}', [SettingsController::class, 'updateKioskLinkSettings'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.links.settings.update');
        // Card readers the gym takes payments on. Registered once from the
        // pairing code on the device, then assigned to a terminal above.
        Route::post('/kiosk/card-readers', [SettingsController::class, 'registerCardReader'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.card-readers.store');
        Route::post('/kiosk/card-readers/sync', [SettingsController::class, 'syncCardReaders'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.card-readers.sync');
        // What each handheld is doing, so a pairing or a firmware update can be
        // watched on the Terminals page without reloading it.
        Route::get('/kiosk/card-readers/states', [SettingsController::class, 'cardReaderStates'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.card-readers.states');
        Route::post('/kiosk/card-readers/screen', [SettingsController::class, 'uploadCardReaderScreen'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.card-readers.screen.store');
        Route::delete('/kiosk/card-readers/screen', [SettingsController::class, 'removeCardReaderScreen'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.card-readers.screen.destroy');
        Route::post('/kiosk/card-readers/screen/logo', [SettingsController::class, 'useLogoOnCardReaderScreen'])->middleware(EnsureGymHasCurrentPlan::class)->name('kiosk.card-readers.screen.logo');
        Route::post('/kiosk/card-readers/{cardReader}/reset', [SettingsController::class, 'resetCardReader'])->middleware(EnsureGymHasCurrentPlan::class)->whereNumber('cardReader')->name('kiosk.card-readers.reset');
        Route::post('/kiosk/card-readers/{cardReader}/rename', [SettingsController::class, 'renameCardReader'])->middleware(EnsureGymHasCurrentPlan::class)->whereNumber('cardReader')->name('kiosk.card-readers.rename');
        Route::delete('/kiosk/card-readers/{cardReader}', [SettingsController::class, 'removeCardReader'])->middleware(EnsureGymHasCurrentPlan::class)->whereNumber('cardReader')->name('kiosk.card-readers.destroy');
        Route::get('/notifications', [SettingsController::class, 'notifications'])->middleware(['can:manage-settings-hub', EnsureGymHasCurrentPlan::class])->name('notifications');
        Route::put('/notifications', [SettingsController::class, 'updateNotifications'])->middleware(EnsureGymHasCurrentPlan::class)->name('notifications.update');
        Route::get('/localization', [LocalizationController::class, 'index'])->name('localization');
        Route::put('/localization', [LocalizationController::class, 'update'])->name('localization.update');
        Route::get('/database-cleanup', [SettingsController::class, 'databaseCleanupPage'])->middleware(EnsureGymHasCurrentPlan::class)->name('database-cleanup');
        Route::post('/database-cleanup', [SettingsController::class, 'runDatabaseCleanup'])->middleware(EnsureGymHasCurrentPlan::class)->name('database-cleanup.run');
        Route::post('/database-cleanup/biometric', [SettingsController::class, 'cleanupBiometricEnrollments'])->middleware(EnsureGymHasCurrentPlan::class)->name('database-cleanup.biometric');
        Route::post('/database-cleanup/biometric/reset', [SettingsController::class, 'resetBiometricEnrollments'])->middleware(EnsureGymHasCurrentPlan::class)->name('database-cleanup.biometric.reset');
    });

    // Check-ins (staff view) - TODO: Implement these methods in MemberController
    // Route::prefix('check-ins')->name('check-ins.')->group(function () {
    //     Route::get('/', [MemberController::class, 'checkIns'])->name('index');
    //     Route::get('/live', [MemberController::class, 'liveCheckIns'])->name('live');
    //     Route::post('/{checkIn}/checkout', [MemberController::class, 'checkOut'])->name('checkout');
    // });
});

Route::middleware(['auth', 'auth.ip_block', 'password.change.required', 'throttle:browser-api'])
    ->prefix('api')
    ->group(base_path('routes/browser-api.php'));

// First-party super-admin JSON endpoints used by the React admin dashboard.
//
// Registered in routes/web.php (rather than routes/api.php) so they inherit
// the standard `web` middleware stack (EncryptCookies → StartSession → Auth)
// without the `api` group prepending unrelated middleware that produced an
// inconsistent stack behind the production proxy. The URL prefix is preserved
// as `/api/super-admin/*` to keep the React client unchanged.
Route::middleware(['auth', 'auth.ip_block', 'password.change.required', 'verified', 'can:access-admin-panel', 'cluster.role:admin'])
    ->prefix('api/super-admin')
    ->group(function () {
        Route::get('/dashboard', [SuperAdminDashboardController::class, 'dashboard']);
        Route::get('/dashboard/export', [SuperAdminDashboardController::class, 'export']);
        Route::get('/search', [SuperAdminDashboardController::class, 'search']);
        Route::get('/notifications', [SuperAdminDashboardController::class, 'notifications']);
        Route::post('/notifications/mark-all-read', [SuperAdminDashboardController::class, 'markAllNotificationsRead']);
        Route::get('/admin-nodes', [SuperAdminDashboardController::class, 'adminNodes']);
        Route::get('/top-gyms', [SuperAdminDashboardController::class, 'topGyms']);
        Route::get('/activity', [SuperAdminDashboardController::class, 'activity']);
        Route::get('/users', [AdminUserController::class, 'apiUsers']);
        Route::post('/users', [AdminUserController::class, 'apiStoreUser']);
        Route::get('/users/activity', [AdminUserController::class, 'apiUserActivity']);
        Route::get('/users/export', [AdminUserController::class, 'apiExportUsers']);
        Route::post('/users/bulk-action', [AdminUserController::class, 'apiBulkUserAction']);
        Route::get('/users/{user}', [AdminUserController::class, 'apiShowUser'])
            ->whereNumber('user');
        Route::match(['put', 'patch'], '/users/{user}', [AdminUserController::class, 'apiUpdateUser'])
            ->whereNumber('user');
        Route::delete('/users/{user}', [AdminUserController::class, 'apiDeleteUser'])
            ->whereNumber('user');
        Route::post('/users/{user}/restore', [AdminUserController::class, 'apiRestoreUser'])
            ->whereNumber('user');
        Route::get('/gyms/awaiting-onboarding', [AdminGymController::class, 'apiAwaitingOnboarding']);
        Route::get('/gyms/awaiting-onboarding/export', [AdminGymController::class, 'apiExportAwaitingOnboarding']);
        Route::post('/gyms/onboarding/send-reminder', [AdminGymController::class, 'apiBulkSendOnboardingReminder']);
        Route::post('/gyms/onboarding/resend-domain-instructions', [AdminGymController::class, 'apiBulkResendDomainInstructions']);
        Route::post('/gyms/onboarding/review-billing', [AdminGymController::class, 'apiBulkReviewBilling']);
        Route::post('/gyms/{gym}/onboarding/send-reminder', [AdminGymController::class, 'apiSendOnboardingReminder'])
            ->whereNumber('gym');
        Route::post('/gyms/{gym}/onboarding/mark-reviewed', [AdminGymController::class, 'apiMarkOnboardingReviewed'])
            ->whereNumber('gym');
        Route::post('/gyms/{gym}/onboarding/go-live', [AdminGymController::class, 'apiGoLiveOnboarding'])
            ->whereNumber('gym');
        Route::get('/approvals', [AdminUserController::class, 'apiAwaitingApprovals']);
        Route::get('/approvals/summary', [AdminUserController::class, 'apiAwaitingApprovalSummary']);
        Route::get('/approvals/insights', [AdminUserController::class, 'apiAwaitingApprovalInsights']);
        Route::get('/approvals/export', [AdminUserController::class, 'apiExportAwaitingApprovals']);
        Route::post('/approvals/bulk', [AdminUserController::class, 'apiBulkAwaitingApprovals']);
        Route::get('/approvals/{user}', [AdminUserController::class, 'apiShowAwaitingApproval'])
            ->whereNumber('user');
        Route::post('/approvals/{user}/approve', [AdminUserController::class, 'apiApproveAwaitingApproval'])
            ->whereNumber('user');
        Route::post('/approvals/{user}/reject', [AdminUserController::class, 'apiRejectAwaitingApproval'])
            ->whereNumber('user');
        Route::get('/gyms/options', [AdminUserController::class, 'apiAwaitingApprovalGymOptions']);
        Route::get('/support-centre', [AdminSupportTicketController::class, 'apiIndex']);
        Route::post('/support-centre/tickets', [AdminSupportTicketController::class, 'apiStore']);
        Route::patch('/support-centre/tickets/bulk', [AdminSupportTicketController::class, 'apiBulkUpdate']);
        Route::get('/support-centre/tickets/{supportTicket}', [AdminSupportTicketController::class, 'apiShow'])
            ->whereNumber('supportTicket');
    });

Route::middleware(['auth', 'auth.ip_block', 'password.change.required', 'verified', 'can:access-admin-panel', 'cluster.role:admin'])
    ->prefix('api/admin')
    ->group(function () {
        Route::get('/conversation-folders', [AdminConversationApiController::class, 'folders']);
        Route::post('/conversation-folders', [AdminConversationApiController::class, 'storeFolder']);
        Route::patch('/conversation-folders/{folder}', [AdminConversationApiController::class, 'updateFolder']);
        Route::delete('/conversation-folders/{folder}', [AdminConversationApiController::class, 'destroyFolder']);

        Route::get('/conversations', [AdminConversationApiController::class, 'index']);
        Route::get('/conversations/metrics', [AdminConversationApiController::class, 'metrics']);
        Route::post('/conversations/send', [AdminConversationApiController::class, 'send'])->middleware('throttle:30,1');
        Route::post('/conversations/drafts', [AdminConversationApiController::class, 'draft']);
        Route::get('/conversations/attachments/{attachment}/download', [AdminConversationApiController::class, 'downloadAttachment']);
        Route::get('/conversations/{conversation}', [AdminConversationApiController::class, 'show']);
        Route::patch('/conversations/{conversation}', [AdminConversationApiController::class, 'update']);
        Route::post('/conversations/{conversation}/reply', [AdminConversationApiController::class, 'reply'])->middleware('throttle:60,1');
        Route::post('/conversations/{conversation}/move', [AdminConversationApiController::class, 'move']);
        Route::post('/conversations/{conversation}/read', [AdminConversationApiController::class, 'markRead']);
        Route::post('/conversations/{conversation}/star', [AdminConversationApiController::class, 'star']);
        Route::post('/conversations/{conversation}/block-sender', [AdminConversationApiController::class, 'blockSender']);
        Route::post('/conversations/{conversation}/restore', [AdminConversationApiController::class, 'restore']);
        Route::delete('/conversations/{conversation}', [AdminConversationApiController::class, 'destroy']);
        Route::delete('/conversations/{conversation}/force', [AdminConversationApiController::class, 'forceDestroy']);
    });

Route::middleware([
    'auth',
    'auth.ip_block',
    'password.change.required',
    'verified',
    EnsureGymHasCurrentPlan::class,
    EnsureGymFeatureEnabled::class.':reach',
    EnsureGymOwner::class,
])
    ->prefix('api/reach')
    ->group(function () {
        Route::get('/conversation-folders', [AdminConversationApiController::class, 'folders']);
        Route::post('/conversation-folders', [AdminConversationApiController::class, 'storeFolder']);
        Route::patch('/conversation-folders/{folder}', [AdminConversationApiController::class, 'updateFolder']);
        Route::delete('/conversation-folders/{folder}', [AdminConversationApiController::class, 'destroyFolder']);

        Route::get('/conversations', [AdminConversationApiController::class, 'index']);
        Route::get('/conversations/metrics', [AdminConversationApiController::class, 'metrics']);
        Route::post('/conversations/send', [AdminConversationApiController::class, 'send'])->middleware('throttle:30,1');
        Route::post('/conversations/drafts', [AdminConversationApiController::class, 'draft']);
        Route::get('/conversations/attachments/{attachment}/download', [AdminConversationApiController::class, 'downloadAttachment']);
        Route::get('/conversations/{conversation}', [AdminConversationApiController::class, 'show']);
        Route::patch('/conversations/{conversation}', [AdminConversationApiController::class, 'update']);
        Route::post('/conversations/{conversation}/reply', [AdminConversationApiController::class, 'reply'])->middleware('throttle:60,1');
        Route::post('/conversations/{conversation}/move', [AdminConversationApiController::class, 'move']);
        Route::post('/conversations/{conversation}/read', [AdminConversationApiController::class, 'markRead']);
        Route::post('/conversations/{conversation}/star', [AdminConversationApiController::class, 'star']);
        Route::post('/conversations/{conversation}/block-sender', [AdminConversationApiController::class, 'blockSender']);
        Route::post('/conversations/{conversation}/restore', [AdminConversationApiController::class, 'restore']);
        Route::delete('/conversations/{conversation}', [AdminConversationApiController::class, 'destroy']);
        Route::delete('/conversations/{conversation}/force', [AdminConversationApiController::class, 'forceDestroy']);
    });

// React Super Admin Dashboard route aliases.
//
// The current application is a Laravel shell with React islands rather than a full
// client router. These aliases keep React dashboard links stable under
// `/super-admin/*` while routing users to the existing admin pages where those
// pages already exist.
Route::middleware(['auth', 'auth.ip_block', 'password.change.required', 'verified', 'can:access-admin-panel', 'cluster.role:admin'])
    ->prefix('super-admin')
    ->name('super-admin.')
    ->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('/gyms', fn () => redirect()->route('admin.gyms.index'))->name('gyms.index');
        Route::get('/gyms/create', fn () => redirect()->route('admin.gyms.create'))->name('gyms.create');
        Route::get('/gyms/{gym}', fn (string $gym) => redirect('/admin/gyms/' . $gym))->name('gyms.show');
        Route::get('/gyms/{gym}/edit', fn (string $gym) => redirect('/admin/gyms/' . $gym . '/edit'))->name('gyms.edit');
        Route::get('/gyms/{gym}/impersonate', fn (string $gym) => redirect('/admin/gyms/' . $gym))->name('gyms.impersonate');

        Route::get('/billing', fn () => redirect('/admin/billing/payments' . (request()->getQueryString() ? '?' . request()->getQueryString() : '')))->name('billing.index');
        Route::get('/billing/invoices', fn () => redirect('/admin/billing/payments' . (request()->getQueryString() ? '?' . request()->getQueryString() : '')))->name('billing.invoices');
        Route::get('/billing/payments', fn () => redirect('/admin/billing/payments' . (request()->getQueryString() ? '?' . request()->getQueryString() : '')))->name('billing.payments');
        Route::get('/billing/subscriptions', fn () => redirect()->route('admin.packages.index'))->name('billing.subscriptions');
        Route::get('/packages', fn () => redirect()->route('admin.packages.index'))->name('packages.index');

        Route::get('/reports', fn () => redirect()->route('admin.reports.index'))->name('reports.index');
        Route::get('/reports/members', fn () => redirect('/admin/reports/users' . (request()->getQueryString() ? '?' . request()->getQueryString() : '')))->name('reports.members');
        Route::get('/reports/memberships', fn () => redirect('/admin/reports/gyms' . (request()->getQueryString() ? '?' . request()->getQueryString() : '')))->name('reports.memberships');
        Route::get('/reports/revenue', fn () => redirect()->route('admin.reports.revenue'))->name('reports.revenue');
        Route::get('/reports/churn', fn () => redirect()->route('admin.reports.revenue'))->name('reports.churn');
        Route::get('/reports/top-gyms', fn () => redirect()->route('admin.reports.gyms'))->name('reports.top-gyms');

        Route::get('/shop', fn () => redirect()->route('admin.shop.hardware.index'))->name('shop.index');
        Route::get('/reach', fn () => redirect()->route('admin.reach.campaigns.index'))->name('reach.index');
        Route::get('/reach/announcements/create', fn () => redirect()->route('admin.reach.send-email.index'))->name('reach.announcements.create');
        Route::get('/infrastructure', fn () => redirect()->route('admin.servers.index'))->name('infrastructure.index');
        Route::get('/support', fn () => redirect()->route('admin.support-tickets.index'))->name('support.index');
        Route::get('/support/tickets', fn () => redirect('/admin/support/tickets' . (request()->getQueryString() ? '?' . request()->getQueryString() : '')))->name('support.tickets.index');
        Route::get('/users', fn () => redirect()->route('admin.users.index'))->name('users.index');
        Route::get('/users/create', fn () => redirect()->route('admin.users.index'))->name('users.create');
        Route::get('/users/{user}', fn (string $user) => redirect('/admin/users/' . $user))->name('users.show');
        Route::get('/settings', fn () => redirect()->route('admin.settings.index'))->name('settings.index');
        Route::get('/activity', fn () => redirect('/super-admin/dashboard#activity'))->name('activity.index');
        Route::get('/notifications', fn () => redirect('/super-admin/dashboard#notifications'))->name('notifications.index');
    });

// Software Admin Routes
Route::middleware(['auth', 'auth.ip_block', 'password.change.required', 'verified', 'can:access-admin-panel', 'cluster.role:admin', '2fa.enroll'])->prefix('admin')->name('admin.')->group(function () {
    // Packages Management (Gyms.Software subscription packages)
    Route::prefix('packages')->name('packages.')->group(function () {
        Route::get('/', [AdminGymPackageController::class, 'index'])->name('index');
        Route::get('/create', [AdminGymPackageController::class, 'create'])->name('create');
        Route::post('/', [AdminGymPackageController::class, 'store'])->name('store');
        Route::patch('/status', [AdminGymPackageController::class, 'updateStatus'])->name('status');
        Route::get('/{package}/edit', [AdminGymPackageController::class, 'edit'])->name('edit');
        Route::put('/{package}', [AdminGymPackageController::class, 'update'])->name('update');
        Route::delete('/{package}', [AdminGymPackageController::class, 'destroy'])->name('destroy');
    });

    // Add-ons Management (the package add-on catalogue and its Stripe prices)
    Route::prefix('addons')->name('addons.')->group(function () {
        Route::get('/', [AdminPackageAddonController::class, 'index'])->name('index');
        Route::put('/', [AdminPackageAddonController::class, 'update'])->name('update');
        Route::get('/create', [AdminPackageAddonController::class, 'create'])->name('create');
        Route::post('/', [AdminPackageAddonController::class, 'store'])->name('store');
        Route::get('/{addon}/edit', [AdminPackageAddonController::class, 'edit'])->name('edit');
        Route::put('/{addon}', [AdminPackageAddonController::class, 'updateAddon'])->name('update-addon');
        Route::delete('/{addon}', [AdminPackageAddonController::class, 'destroy'])->name('destroy');
    });
    // Legacy path kept so bookmarked links keep working.
    Route::redirect('/billing/addons/create', '/admin/addons/create');

    // Gyms Management
    Route::prefix('gyms')->name('gyms.')->group(function () {
        Route::get('/', [AdminGymController::class, 'index'])->name('index');
        Route::get('/new', [AdminGymController::class, 'newGyms'])->name('new');
        Route::get('/awaiting-onboarding', [AdminGymController::class, 'awaitingOnboarding'])->name('awaiting-onboarding');
        // Invite gym (the Invite Gym item in the sidebar's GYMS menu).
        Route::get('/invitations/options', [AdminGymInvitationController::class, 'options'])->name('invitations.options');
        Route::post('/invitations', [AdminGymInvitationController::class, 'store'])->name('invitations.store');
        Route::get('/create', [AdminGymController::class, 'create'])->name('create');
        Route::post('/', [AdminGymController::class, 'store'])->name('store');
        Route::post('/purge-soft-deleted', [AdminGymController::class, 'purgeSoftDeleted'])->name('purge-soft-deleted');
        Route::get('/{gym}', [AdminGymController::class, 'show'])->name('show');
        Route::get('/{gym}/onboarding', [AdminGymController::class, 'onboarding'])->name('onboarding');
        Route::post('/{gym}/activate', [AdminGymController::class, 'activate'])->name('activate');
        Route::post('/{gym}/set-active', [AdminGymController::class, 'setActive'])->name('set-active');
        Route::post('/{gym}/send-welcome', [AdminGymController::class, 'sendWelcomeEmail'])->name('send-welcome');
        Route::post('/{gym}/send-signup-form', [AdminGymController::class, 'sendSignupForm'])->name('send-signup-form');
        Route::post('/{gym}/skip-billing', [AdminGymController::class, 'skipBilling'])->name('skip-billing.store');
        Route::delete('/{gym}/skip-billing', [AdminGymController::class, 'stopSkipBilling'])->name('skip-billing.destroy');
        Route::post('/{gym}/mailcow/provision', [AdminGymController::class, 'provisionMailcowReplyInbox'])->name('mailcow.provision');
        Route::get('/{gym}/members/export', [AdminGymController::class, 'exportMembers'])->name('members.export');
        // Every caller signs this route relatively (the admin views emit
        // relative URLs), and plain `signed` validates the absolute URL, so it
        // rejected every magic login with "Invalid signature." Relative
        // validation is also what survives Cloudflare rewriting scheme/host.
        Route::get('/{gym}/magic-login', [AdminGymController::class, 'magicLogin'])
            ->middleware('signed:relative')
            ->name('magic-login');
        // The admin pages stay open longer than the ten minutes a signed link
        // lasts, so the Magic SSO modal asks for its sign-in link here. This
        // one needs only the admin session, and POST puts it behind CSRF.
        Route::post('/{gym}/magic-login', [AdminGymController::class, 'magicLogin'])
            ->name('magic-login.generate');
        Route::post('/{gym}/assign-server', [AdminGymController::class, 'assignServer'])->name('assign-server');
        Route::post('/{gym}/move-tenant', [AdminGymController::class, 'moveTenant'])->name('move-tenant');
        Route::get('/{gym}/migrations/status', [AdminGymController::class, 'tenantMigrationStatus'])->name('migrations.status');
        Route::post('/{gym}/migrations/{migration}/resume', [AdminGymController::class, 'resumeTenantMigration'])->name('migrations.resume');
        Route::post('/{gym}/owner/account-action', [AdminGymController::class, 'ownerAccountAction'])->name('owner.account-action');
        Route::post('/{gym}/biometric-tunnel', [AdminGymController::class, 'createBiometricTunnel'])->name('biometric-tunnel.create');
        Route::delete('/{gym}/biometric-tunnel', [AdminGymController::class, 'deleteBiometricTunnel'])->name('biometric-tunnel.delete');
        Route::post('/{gym}/biometric-engine-key', [AdminGymController::class, 'regenerateBiometricEngineKey'])->name('biometric-engine-key.regenerate');
        Route::get('/{gym}/edit', [AdminGymController::class, 'edit'])->name('edit');
        Route::put('/{gym}', [AdminGymController::class, 'update'])->name('update');
        Route::delete('/{gym}', [AdminGymController::class, 'destroy'])->name('destroy');
    });

    // Users Management
    Route::prefix('users')->name('users.')->group(function () {
        Route::get('/', [AdminUserController::class, 'index'])->name('index');
        Route::get('/awaiting-approval', [AdminUserController::class, 'awaitingApproval'])->name('awaiting-approval');
        Route::post('/awaiting-approval/approve-ready', [AdminUserController::class, 'approveReadyAwaitingApproval'])->name('awaiting-approval.approve-ready');
        Route::post('/{user}/approve', [AdminUserController::class, 'approve'])->name('approve');
        Route::post('/purge-soft-deleted', [AdminUserController::class, 'purgeSoftDeleted'])->name('purge-soft-deleted');
        Route::get('/{user}', [AdminUserController::class, 'show'])->name('show');
        Route::get('/{user}/edit', [AdminUserController::class, 'edit'])->name('edit');
        Route::put('/{user}', [AdminUserController::class, 'update'])->name('update');
        Route::post('/{user}/reset-pin', [AdminUserController::class, 'resetPin'])->name('reset-pin');
        Route::post('/{user}/send-welcome', [AdminUserController::class, 'sendWelcomeEmail'])->name('send-welcome');
        Route::post('/{user}/send-reset-link', [AdminUserController::class, 'sendResetLink'])->name('send-reset-link');
        Route::post('/{user}/photo', [AdminUserController::class, 'updatePhoto'])->name('photo.update');
        Route::post('/{user}/documents', [AdminUserController::class, 'storeDocument'])->name('documents.store');
        Route::get('/{user}/documents/{document}/download', [AdminUserController::class, 'downloadDocument'])->name('documents.download');
        Route::delete('/{user}/documents/{document}', [AdminUserController::class, 'destroyDocument'])->name('documents.destroy');
        Route::post('/{user}/account-action', [AdminUserController::class, 'accountAction'])->name('account-action');

        // Fingerprint enrollment management (admin-only)
        Route::post('/{user}/fingerprint', [AdminUserController::class, 'updateFingerprint'])->name('fingerprint.update');
        Route::delete('/{user}/fingerprint', [AdminUserController::class, 'deleteFingerprint'])->name('fingerprint.delete');

        Route::delete('/{user}', [AdminUserController::class, 'destroy'])->name('destroy');
    });

    // Login Attempts (auth audit trail)
    Route::prefix('login-attempts')->name('login-attempts.')->group(function () {
        Route::get('/', [AdminLoginAttemptController::class, 'index'])->name('index');
        Route::get('/data', [AdminLoginAttemptController::class, 'data'])->name('data');
        Route::get('/export', [AdminLoginAttemptController::class, 'export'])->name('export');
        Route::post('/block-ip', [AdminLoginAttemptController::class, 'blockIp'])->name('block-ip');
        Route::delete('/blocked-ips/{blockedIp}', [AdminLoginAttemptController::class, 'unblockIp'])
            ->whereNumber('blockedIp')
            ->name('unblock-ip');
        Route::post('/whitelist-ip', [AdminLoginAttemptController::class, 'whitelistIp'])->name('whitelist-ip');
        Route::delete('/whitelisted-ips/{whitelistedIp}', [AdminLoginAttemptController::class, 'removeWhitelistIp'])
            ->whereNumber('whitelistedIp')
            ->name('unwhitelist-ip');
        // An int-typed action: no more than 18 digits, so the id always fits.
        Route::get('/{attempt}', [AdminLoginAttemptController::class, 'show'])
            ->where('attempt', '[0-9]{1,18}')
            ->name('show');
    });

    // Mail History (outbound email audit)
    Route::prefix('mail-history')->name('mail-history.')->group(function () {
        Route::get('/', [AdminMailHistoryController::class, 'index'])->name('index');
        Route::get('/data', [AdminMailHistoryController::class, 'data'])->name('data');
        Route::get('/export', [AdminMailHistoryController::class, 'export'])->name('export');
        Route::get('/{log}', [AdminMailHistoryController::class, 'show'])
            ->where('log', '[0-9]{1,18}')
            ->name('show');
        Route::post('/{log}/resend', [AdminMailHistoryController::class, 'resend'])
            ->where('log', '[0-9]{1,18}')
            ->middleware('throttle:30,1')
            ->name('resend');
    });

    // Mail Queue (queued outbound email work)
    Route::prefix('mail-queue')->name('mail-queue.')->group(function () {
        Route::get('/', [AdminMailQueueController::class, 'index'])->name('index');
        Route::get('/data', [AdminMailQueueController::class, 'data'])->name('data');
        Route::post('/run-worker', [AdminMailQueueController::class, 'runWorker'])->name('run-worker');
        Route::post('/jobs/{job}/release', [AdminMailQueueController::class, 'releaseJob'])
            ->where('job', '[0-9]{1,18}')
            ->name('jobs.release');
        Route::delete('/jobs/{job}', [AdminMailQueueController::class, 'deleteJob'])
            ->where('job', '[0-9]{1,18}')
            ->name('jobs.delete');
    });

    // Reports
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/', [AdminSystemReportsController::class, 'index'])->name('index');
        Route::get('/data', [AdminSystemReportsController::class, 'data'])->name('data');
        Route::get('/export', [AdminSystemReportsController::class, 'export'])->name('export');
        Route::get('/gyms', [AdminGymReportsController::class, 'index'])->name('gyms');
        Route::get('/gyms/data', [AdminGymReportsController::class, 'data'])->name('gyms.data');
        Route::get('/gyms/export', [AdminGymReportsController::class, 'export'])->name('gyms.export');

        // Saved "email me this report" schedules.
        Route::prefix('schedules')->name('schedules.')->group(function () {
            Route::get('/', [AdminReportScheduleController::class, 'index'])->name('index');
            Route::post('/', [AdminReportScheduleController::class, 'store'])->name('store');
            Route::put('/{schedule}', [AdminReportScheduleController::class, 'update'])->name('update');
            Route::delete('/{schedule}', [AdminReportScheduleController::class, 'destroy'])->name('destroy');
            Route::post('/{schedule}/send-now', [AdminReportScheduleController::class, 'sendNow'])->name('send-now');
        });
        Route::get('/revenue', [AdminRevenueReportsController::class, 'index'])->name('revenue');
        Route::get('/revenue/data', [AdminRevenueReportsController::class, 'data'])->name('revenue.data');
        Route::get('/revenue/export', [AdminRevenueReportsController::class, 'export'])->name('revenue.export');
        Route::get('/users', [AdminUserReportsController::class, 'index'])->name('users');
        Route::get('/users/data', [AdminUserReportsController::class, 'data'])->name('users.data');
        Route::get('/users/export', [AdminUserReportsController::class, 'export'])->name('users.export');
        Route::get('/servers', [AdminServerReportsController::class, 'index'])->name('servers');
        Route::get('/servers/data', [AdminServerReportsController::class, 'data'])->name('servers.data');
        Route::get('/servers/export', [AdminServerReportsController::class, 'export'])->name('servers.export');

        Route::get('/errors', [AdminErrorReportsController::class, 'index'])->name('errors');
        Route::get('/errors/data', [AdminErrorReportsController::class, 'data'])->name('errors.data');
        Route::get('/errors/file', [AdminErrorReportsController::class, 'file'])->name('errors.file');
        Route::get('/errors/export', [AdminErrorReportsController::class, 'export'])->name('errors.export');
    });

    // Settings
    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [AdminSystemSettingsController::class, 'index'])->name('index');

        // JSON endpoints used by the React System Settings page.
        Route::put('/system', [AdminSystemSettingsController::class, 'updateSystem'])->name('system.update');
        Route::post('/system/maintenance', [AdminSystemSettingsController::class, 'updateMaintenanceMode'])->name('system.maintenance');
        Route::post('/system/cache/clear', [AdminSystemSettingsController::class, 'clearSystemCache'])->name('system.cache.clear');
        Route::post('/system/migrations/run', [AdminSystemSettingsController::class, 'runMigrations'])->name('system.migrations.run');
        Route::get('/system/queue-status', [AdminSystemSettingsController::class, 'queueStatus'])->name('system.queue-status');
        Route::post('/system/health-check', [AdminSystemSettingsController::class, 'healthCheck'])->name('system.health-check');
        Route::get('/system/events', [AdminSystemSettingsController::class, 'events'])->name('system.events');

        // JSON endpoints used by the Maintenance tab of the React System Settings page.
        Route::put('/system/maintenance-settings', [AdminMaintenanceSettingsController::class, 'updateSettings'])->name('system.maintenance-settings.update');
        Route::post('/system/maintenance/preflight', [AdminMaintenanceSettingsController::class, 'runPreflight'])->name('system.maintenance.preflight');
        Route::post('/system/maintenance/backup', [AdminMaintenanceSettingsController::class, 'createBackup'])->name('system.maintenance.backup');
        Route::post('/system/maintenance/queue-pause', [AdminMaintenanceSettingsController::class, 'updateQueuePause'])->name('system.maintenance.queue-pause');
        Route::post('/system/maintenance/test-notice', [AdminMaintenanceSettingsController::class, 'sendTestNotice'])->name('system.maintenance.test-notice');
        Route::post('/system/maintenance/bypass-token/rotate', [AdminMaintenanceSettingsController::class, 'rotateBypassToken'])->name('system.maintenance.bypass-token.rotate');
        Route::post('/system/maintenance/bypass-token/revoke', [AdminMaintenanceSettingsController::class, 'revokeBypassToken'])->name('system.maintenance.bypass-token.revoke');
        Route::post('/system/maintenance/force', [AdminMaintenanceSettingsController::class, 'forceEnter'])->name('system.maintenance.force');
        Route::get('/system/maintenance/preview', [AdminMaintenanceSettingsController::class, 'preview'])->name('system.maintenance.preview');

        // JSON endpoints used by the Localization tab of the React System Settings page.
        Route::put('/localization', [AdminLocalizationSettingsController::class, 'updateSettings'])->name('localization.update');
        Route::post('/localization/languages', [AdminLocalizationSettingsController::class, 'addLanguage'])->name('localization.languages.add');
        Route::put('/localization/languages', [AdminLocalizationSettingsController::class, 'updateLanguage'])->name('localization.languages.update');
        Route::delete('/localization/languages', [AdminLocalizationSettingsController::class, 'deleteLanguage'])->name('localization.languages.delete');
        Route::get('/localization/translations', [AdminLocalizationSettingsController::class, 'translations'])->name('localization.translations');
        Route::put('/localization/translations', [AdminLocalizationSettingsController::class, 'saveTranslations'])->name('localization.translations.save');
        Route::post('/localization/import', [AdminLocalizationSettingsController::class, 'import'])->name('localization.import');
        Route::get('/localization/export', [AdminLocalizationSettingsController::class, 'export'])->name('localization.export');
        Route::post('/localization/sync', [AdminLocalizationSettingsController::class, 'sync'])->name('localization.sync');
        Route::post('/localization/cache/clear', [AdminLocalizationSettingsController::class, 'clearCache'])->name('localization.cache.clear');
        Route::post('/localization/purge-unused', [AdminLocalizationSettingsController::class, 'purgeUnused'])->name('localization.purge-unused');

        // JSON endpoints used by the Email tab of the React System Settings page.
        Route::put('/email', [AdminEmailSettingsController::class, 'updateSettings'])->name('email.update');
        Route::post('/email/test-smtp', [AdminEmailSettingsController::class, 'testSmtp'])->name('email.test-smtp');
        Route::post('/email/check-authentication', [AdminEmailSettingsController::class, 'checkAuthentication'])->name('email.check-authentication');
        Route::get('/email/template', [AdminEmailSettingsController::class, 'templateDetail'])->name('email.template');
        Route::post('/email/outbound', [AdminEmailSettingsController::class, 'updateOutbound'])->name('email.outbound');
        Route::post('/email/logs/clear', [AdminEmailSettingsController::class, 'clearLogs'])->name('email.logs.clear');
        Route::post('/email/reset', [AdminEmailSettingsController::class, 'resetSettings'])->name('email.reset');

        // JSON endpoints used by the SMS tab of the React System Settings page.
        Route::put('/sms', [AdminSmsSettingsController::class, 'updateSettings'])->name('sms.update');
        Route::post('/sms/test-connection', [AdminSmsSettingsController::class, 'testConnection'])->name('sms.test-connection');
        Route::get('/sms/overview', [AdminSmsSettingsController::class, 'overviewMetrics'])->name('sms.overview');
        Route::get('/sms/template', [AdminSmsSettingsController::class, 'templateDetail'])->name('sms.template');
        Route::post('/sms/outbound', [AdminSmsSettingsController::class, 'updateOutbound'])->name('sms.outbound');
        Route::post('/sms/logs/clear', [AdminSmsSettingsController::class, 'clearLogs'])->name('sms.logs.clear');
        Route::post('/sms/templates/delete', [AdminSmsSettingsController::class, 'deleteTemplates'])->name('sms.templates.delete');
        Route::post('/sms/reset', [AdminSmsSettingsController::class, 'resetSettings'])->name('sms.reset');

        // JSON endpoints used by the Billing tab of the React System Settings page.
        Route::put('/billing', [AdminBillingSettingsController::class, 'updateSettings'])->name('billing.update');
        Route::post('/billing/test-connection', [AdminBillingSettingsController::class, 'testConnection'])->name('billing.test-connection');
        Route::get('/billing/overview', [AdminBillingSettingsController::class, 'overviewMetrics'])->name('billing.overview');
        Route::post('/billing/service', [AdminBillingSettingsController::class, 'updateService'])->name('billing.service');
        Route::post('/billing/failures/clear', [AdminBillingSettingsController::class, 'clearFailures'])->name('billing.failures.clear');
        Route::post('/billing/reset', [AdminBillingSettingsController::class, 'resetSettings'])->name('billing.reset');

        // JSON endpoints used by the Security tab of the React System Settings page.
        Route::put('/security', [AdminSecuritySettingsController::class, 'updateSecurity'])->name('security.update');
        Route::post('/security/scan', [AdminSecuritySettingsController::class, 'runScan'])->name('security.scan');
        Route::post('/security/revoke-sessions', [AdminSecuritySettingsController::class, 'revokeSessions'])->name('security.revoke-sessions');
        Route::post('/security/lockdown', [AdminSecuritySettingsController::class, 'updateLockdown'])->name('security.lockdown');
        Route::post('/security/read-only', [AdminSecuritySettingsController::class, 'updateReadOnlyMode'])->name('security.read-only');
        Route::post('/security/clear-remembered-logins', [AdminSecuritySettingsController::class, 'clearRememberedLogins'])->name('security.clear-remembered-logins');
        Route::post('/security/force-password-reset', [AdminSecuritySettingsController::class, 'forcePasswordReset'])->name('security.force-password-reset');
        Route::post('/security/webhook-secret/rotate', [AdminSecuritySettingsController::class, 'rotateWebhookSecret'])->name('security.webhook-secret.rotate');
        Route::put('/security/compliance', [AdminSecuritySettingsController::class, 'updateCompliance'])->name('security.compliance');
        Route::get('/security/audit-export', [AdminSecuritySettingsController::class, 'exportAuditLog'])->name('security.audit-export');
        // JSON endpoints used by the Integrations tab of the React System Settings page.
        Route::get('/integrations-hub/state', [AdminIntegrationSettingsController::class, 'state'])->name('integrations-hub.state');
        Route::post('/integrations-hub/danger/disable-all', [AdminIntegrationSettingsController::class, 'disableAll'])->name('integrations-hub.disable-all');
        Route::post('/integrations-hub/danger/clear-cache', [AdminIntegrationSettingsController::class, 'clearCache'])->name('integrations-hub.clear-cache');
        Route::post('/integrations-hub/danger/revoke-tokens', [AdminIntegrationSettingsController::class, 'revokeTokens'])->name('integrations-hub.revoke-tokens');
        Route::post('/integrations-hub/danger/reset', [AdminIntegrationSettingsController::class, 'reset'])->name('integrations-hub.reset');
        Route::put('/integrations-hub/{integration}', [AdminIntegrationSettingsController::class, 'save'])->name('integrations-hub.save');
        Route::post('/integrations-hub/{integration}/test', [AdminIntegrationSettingsController::class, 'test'])->name('integrations-hub.test');
        Route::post('/integrations-hub/{integration}/toggle', [AdminIntegrationSettingsController::class, 'toggle'])->name('integrations-hub.toggle');
        Route::get('/integrations-hub/{integration}/logs', [AdminIntegrationSettingsController::class, 'logs'])->name('integrations-hub.logs');

        // JSON endpoints used by the Advanced tab of the React System Settings page.
        Route::get('/advanced/state', [AdminAdvancedSettingsController::class, 'state'])->name('advanced.state');
        Route::put('/advanced/runtime', [AdminAdvancedSettingsController::class, 'updateRuntime'])->name('advanced.runtime');
        Route::post('/advanced/flags/{flag}/toggle', [AdminAdvancedSettingsController::class, 'toggleFlag'])->name('advanced.flags.toggle');
        Route::post('/advanced/cache/clear', [AdminAdvancedSettingsController::class, 'clearCaches'])->name('advanced.cache.clear');
        Route::post('/advanced/cache/warm', [AdminAdvancedSettingsController::class, 'warmCaches'])->name('advanced.cache.warm');
        Route::put('/advanced/jobs', [AdminAdvancedSettingsController::class, 'updateJobs'])->name('advanced.jobs');
        Route::post('/advanced/scheduler/run', [AdminAdvancedSettingsController::class, 'runScheduler'])->name('advanced.scheduler.run');
        Route::post('/advanced/workers/restart', [AdminAdvancedSettingsController::class, 'restartWorkers'])->name('advanced.workers.restart');
        Route::get('/advanced/failed-jobs', [AdminAdvancedSettingsController::class, 'failedJobs'])->name('advanced.failed-jobs');
        Route::post('/advanced/failed-jobs/retry', [AdminAdvancedSettingsController::class, 'retryFailedJobs'])->name('advanced.failed-jobs.retry');
        Route::post('/advanced/failed-jobs/delete', [AdminAdvancedSettingsController::class, 'deleteFailedJob'])->name('advanced.failed-jobs.delete');
        Route::put('/advanced/backups', [AdminAdvancedSettingsController::class, 'updateBackups'])->name('advanced.backups');
        Route::get('/advanced/backups/list', [AdminAdvancedSettingsController::class, 'listBackups'])->name('advanced.backups.list');
        Route::post('/advanced/backups/run', [AdminAdvancedSettingsController::class, 'runBackup'])->name('advanced.backups.run');
        Route::post('/advanced/backups/delete', [AdminAdvancedSettingsController::class, 'deleteBackup'])->name('advanced.backups.delete');
        Route::put('/advanced/developer', [AdminAdvancedSettingsController::class, 'updateDeveloper'])->name('advanced.developer');
        Route::put('/advanced/governance', [AdminAdvancedSettingsController::class, 'updateGovernance'])->name('advanced.governance');
        Route::get('/advanced/settings-export', [AdminAdvancedSettingsController::class, 'exportSettings'])->name('advanced.settings-export');
        Route::post('/advanced/import/preview', [AdminAdvancedSettingsController::class, 'importPreview'])->name('advanced.import.preview');
        Route::post('/advanced/import/apply', [AdminAdvancedSettingsController::class, 'importApply'])->name('advanced.import.apply');
        Route::post('/advanced/diagnostics', [AdminAdvancedSettingsController::class, 'runDiagnostics'])->name('advanced.diagnostics');
        Route::get('/advanced/snapshot', [AdminAdvancedSettingsController::class, 'downloadSnapshot'])->name('advanced.snapshot');
        Route::get('/advanced/environment-report', [AdminAdvancedSettingsController::class, 'environmentReport'])->name('advanced.environment-report');
        Route::post('/advanced/danger/reset', [AdminAdvancedSettingsController::class, 'dangerReset'])->name('advanced.danger.reset');
        Route::post('/advanced/danger/disable-flags', [AdminAdvancedSettingsController::class, 'dangerDisableFlags'])->name('advanced.danger.disable-flags');
        Route::post('/advanced/danger/purge-failed', [AdminAdvancedSettingsController::class, 'dangerPurgeFailed'])->name('advanced.danger.purge-failed');
        Route::post('/advanced/danger/safe-mode', [AdminAdvancedSettingsController::class, 'dangerSafeMode'])->name('advanced.danger.safe-mode');

        Route::get('/integrations', [AdminSettingsController::class, 'integrations'])->name('integrations');
        Route::put('/integrations/turnstile', [AdminSettingsController::class, 'updateTurnstile'])->name('integrations.turnstile.update');
        Route::put('/integrations/cloudflare-saas', [AdminSettingsController::class, 'updateCloudflareSaas'])->name('integrations.cloudflare-saas.update');
        Route::put('/integrations/launch-automation', [AdminSettingsController::class, 'updateLaunchAutomation'])->name('integrations.launch-automation.update');
        Route::put('/integrations/stripe', [AdminSettingsController::class, 'updateStripeIntegration'])->name('integrations.stripe.update');
        Route::put('/integrations/mailcast', [AdminSettingsController::class, 'updateMailcast'])->name('integrations.mailcast.update');
        Route::put('/integrations/google-analytics', [AdminSettingsController::class, 'updateGoogleAnalytics'])->name('integrations.google-analytics.update');
        Route::put('/integrations/mailcow-inbound', [AdminSettingsController::class, 'updateMailcowInbound'])->name('integrations.mailcow-inbound.update');
        Route::match(['post', 'put'], '/integrations/mailcow-inbound/recheck-dns', [AdminSettingsController::class, 'recheckMailcowInboundDns'])->name('integrations.mailcow-inbound.dns.recheck');
        Route::match(['post', 'put'], '/integrations/mailcow-platform/provision', [AdminSettingsController::class, 'provisionMailcowPlatform'])->name('integrations.mailcow-platform.provision');
        Route::put('/integrations/mail-outbound', [AdminSettingsController::class, 'updateMailOutbound'])->name('integrations.mail-outbound.update');
        Route::match(['post', 'put'], '/integrations/mail-outbound/provision', [AdminSettingsController::class, 'provisionMailcowOutbound'])->name('integrations.mail-outbound.provision');
        Route::put('/integrations/twilio', [AdminSettingsController::class, 'updateTwilio'])->name('integrations.twilio.update');
        Route::match(['post', 'put'], '/integrations/twilio/test', [AdminSettingsController::class, 'testTwilio'])->name('integrations.twilio.test');
        Route::match(['post', 'put'], '/test-integration/{integration}', [AdminSettingsController::class, 'testIntegration'])
            ->name('test-integration');
        Route::post('/purge-soft-deletes', [AdminSettingsController::class, 'purgeSoftDeletedRows'])->name('purge-soft-deletes');
    });

    // Billing (Stripe)
    Route::prefix('billing')->name('billing.')->group(function () {
        // The old billing settings form is retired: Stripe keys live in
        // Settings → Billing and add-on prices in Admin → Addons.
        Route::get('/', fn () => redirect()->route('admin.billing.payments'))->name('index');
        Route::get('/payments', [AdminBillingController::class, 'payments'])->name('payments');
        Route::get('/payments/export', [AdminBillingController::class, 'exportPayments'])->name('payments.export');
        Route::post('/payments/retry-failures', [AdminBillingController::class, 'retryFailedPayments'])->name('payments.retry-failures');
        Route::get('/stripe-connect', [AdminBillingController::class, 'stripeConnect'])->name('stripe-connect');
        Route::get('/stripe-connect/data', [AdminBillingController::class, 'stripeConnectData'])->name('stripe-connect.data');
        Route::put('/stripe-connect', [AdminBillingController::class, 'updateStripeConnect'])->name('stripe-connect.update');
        Route::put('/stripe-connect/application-fee', [AdminBillingController::class, 'updateStripeApplicationFee'])->name('stripe-connect.application-fee.update');
        Route::post('/stripe-connect/test', [AdminBillingController::class, 'testStripeConnect'])->name('stripe-connect.test');
        Route::post('/stripe-connect/disconnect-gym', [AdminBillingController::class, 'disconnectGymStripeConnect'])->name('stripe-connect.disconnect-gym');
        Route::post('/stripe-connect/reset-stale', [AdminBillingController::class, 'resetStaleStripeConnect'])->name('stripe-connect.reset-stale');
        Route::post('/stripe-connect/send-reconnect-email', [AdminBillingController::class, 'sendStripeReconnectEmail'])->name('stripe-connect.reconnect-email');
        Route::get('/gocardless', [AdminBillingController::class, 'gocardless'])->name('gocardless');
        Route::get('/gocardless/data', [AdminBillingController::class, 'gocardlessData'])->name('gocardless.data');
        Route::get('/gocardless/webhooks', [AdminBillingController::class, 'gocardlessWebhooks'])->name('gocardless.webhooks');
        Route::put('/gocardless', [AdminBillingController::class, 'updateGoCardless'])->name('gocardless.update');
        Route::post('/gocardless/test', [AdminBillingController::class, 'testGoCardless'])->name('gocardless.test');
        Route::post('/gocardless/outbound-payments', [AdminBillingController::class, 'createGoCardlessOutboundPayment'])->name('gocardless.outbound.create');
        Route::post('/gocardless/outbound-payments/approve', [AdminBillingController::class, 'approveGoCardlessOutboundPayment'])->name('gocardless.outbound.approve');
        Route::post('/gocardless/outbound-payments/cancel', [AdminBillingController::class, 'cancelGoCardlessOutboundPayment'])->name('gocardless.outbound.cancel');
        Route::post('/gocardless/disconnect-gym', [AdminBillingController::class, 'disconnectGymGoCardless'])->name('gocardless.disconnect-gym');
    });

    // Shop
    Route::prefix('shop')->name('shop.')->group(function () {
        Route::prefix('hardware')->name('hardware.')->group(function () {
            Route::get('/', [AdminShopHardwareController::class, 'index'])->name('index');
            Route::post('/categories', [AdminShopHardwareController::class, 'storeCategory'])->name('categories.store');
            Route::put('/categories/{shopCategory}', [AdminShopHardwareController::class, 'updateCategory'])->name('categories.update');
            Route::delete('/categories/{shopCategory}', [AdminShopHardwareController::class, 'destroyCategory'])->name('categories.destroy');
            Route::post('/products', [AdminShopHardwareController::class, 'storeProduct'])->name('products.store');
            Route::put('/products/{shopProduct}', [AdminShopHardwareController::class, 'updateProduct'])->name('products.update');
            Route::get('/products/{shopProduct}/description', [AdminShopHardwareController::class, 'editProductDescription'])->name('products.description.edit');
            Route::put('/products/{shopProduct}/description', [AdminShopHardwareController::class, 'updateProductDescription'])->name('products.description.update');
            Route::delete('/products/{shopProduct}', [AdminShopHardwareController::class, 'destroyProduct'])->name('products.destroy');
        });
        Route::get('/orders', [AdminShopOrderController::class, 'index'])->name('orders.index');
        Route::put('/orders/{shopOrder}', [AdminShopOrderController::class, 'update'])->name('orders.update');
    });

    // Android kiosk app builds gyms download from their Downloads page.
    Route::prefix('kiosk-app')->name('kiosk-app.')->group(function () {
        Route::get('/', [AdminKioskAppReleaseController::class, 'index'])->name('index');
        Route::post('/', [AdminKioskAppReleaseController::class, 'store'])->name('store');
        Route::put('/download-password', [AdminKioskAppReleaseController::class, 'updateDownloadPassword'])->name('download-password');
        Route::get('/{release}/download', [AdminKioskAppReleaseController::class, 'download'])->name('download');
        Route::post('/{release}/publish', [AdminKioskAppReleaseController::class, 'publish'])->name('publish');
        Route::delete('/{release}', [AdminKioskAppReleaseController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('email-packages')->name('email-packages.')->group(function () {
        Route::get('/', [AdminEmailPackageController::class, 'index'])->name('index');
        Route::get('/data', [AdminEmailPackageController::class, 'data'])->name('data');
        Route::get('/state', [AdminEmailPackageController::class, 'state'])->name('state');
        Route::get('/chart', [AdminEmailPackageController::class, 'chart'])->name('chart');
        Route::get('/export', [AdminEmailPackageController::class, 'export'])->name('export');
        Route::get('/gym-search', [AdminEmailPackageController::class, 'gymSearch'])->name('gym-search');
        Route::post('/', [AdminEmailPackageController::class, 'store'])->name('store');
        Route::post('/test-email', [AdminEmailPackageController::class, 'testEmail'])->name('test-email');
        Route::put('/{package}', [AdminEmailPackageController::class, 'update'])->name('update');
        Route::delete('/{package}', [AdminEmailPackageController::class, 'destroy'])->name('destroy');
        Route::post('/{package}/duplicate', [AdminEmailPackageController::class, 'duplicate'])->name('duplicate');
        Route::post('/{package}/status', [AdminEmailPackageController::class, 'updateStatus'])->name('status');
        Route::post('/{package}/default', [AdminEmailPackageController::class, 'makeDefault'])->name('default');
        Route::get('/{package}/assignments', [AdminEmailPackageController::class, 'assignments'])->name('assignments');
        Route::post('/{package}/assign', [AdminEmailPackageController::class, 'assign'])->name('assign');
        Route::delete('/assignments/{assignment}', [AdminEmailPackageController::class, 'cancelAssignment'])->name('assignments.cancel');
    });

    Route::prefix('sms-packages')->name('sms-packages.')->group(function () {
        Route::get('/', [AdminSmsPackagesController::class, 'index'])->name('index');

        // JSON + CSV endpoints used by the React SMS Packages page.
        Route::get('/data', [AdminSmsPackagesController::class, 'data'])->name('data');
        Route::get('/state', [AdminSmsPackagesController::class, 'state'])->name('state');
        Route::get('/export', [AdminSmsPackagesController::class, 'export'])->name('export');
        Route::post('/products', [AdminSmsPackagesController::class, 'productsStore'])->name('products.store');
        Route::put('/products/{product}', [AdminSmsPackagesController::class, 'productsUpdate'])->name('products.update');
        Route::post('/products/{product}/status', [AdminSmsPackagesController::class, 'productsStatus'])->name('products.status');
        Route::delete('/products/{product}', [AdminSmsPackagesController::class, 'productsDestroy'])->name('products.destroy');

        Route::get('/alpha-sender-countries', [AdminSmsPackagesController::class, 'alphaSenderCountries'])->name('alpha-sender.countries');
        Route::get('/alpha-sender-registrations', [AdminSmsPackagesController::class, 'alphaSenderRegistrations'])->name('alpha-sender.registrations');
        Route::patch('/alpha-sender-registrations/{registration}', [AdminSmsPackagesController::class, 'updateAlphaSenderRegistration'])->name('alpha-sender.registrations.update');
        Route::get('/number-charges', [AdminSmsPackagesController::class, 'chargesIndex'])->name('charges.index');
        Route::post('/number-charges', [AdminSmsPackagesController::class, 'chargesStore'])->name('charges.store');
        Route::patch('/number-charges/{config}', [AdminSmsPackagesController::class, 'chargesUpdate'])->name('charges.update');
        Route::get('/destination-rates', [AdminSmsPackagesController::class, 'ratesIndex'])->name('rates.index');
        Route::patch('/destination-rates/{rate}', [AdminSmsPackagesController::class, 'ratesUpdate'])->name('rates.update');
        Route::get('/provisioning-issues', [AdminSmsPackagesController::class, 'provisioning'])->name('provisioning');
        Route::post('/gyms/{gym}/retry-provision', [AdminSmsPackagesController::class, 'retryProvision'])->name('retry');
        Route::post('/gyms/{gym}/cancel-provision', [AdminSmsPackagesController::class, 'cancelProvision'])->name('cancel');
    });

    // Server Node Management (Cluster)
    Route::prefix('servers')->name('servers.')->group(function () {
        Route::get('/', [AdminServerController::class, 'index'])->name('index');
        Route::get('/data', [AdminServerController::class, 'data'])->name('data');
        Route::post('/register-current', [AdminServerController::class, 'registerCurrent'])->name('register-current');
        Route::get('/launch', [AdminServerLaunchController::class, 'create'])->name('launch.create');
        Route::post('/launch', [AdminServerLaunchController::class, 'store'])->name('launch.store');
        Route::get('/launches', [AdminServerLaunchController::class, 'index'])->name('launches.index');
        Route::get('/launches/data', [AdminServerLaunchController::class, 'data'])->name('launches.data');
        Route::get('/launches/export', [AdminServerLaunchController::class, 'export'])->name('launches.export');
        Route::get('/launches/{launch}', [AdminServerLaunchController::class, 'show'])->whereNumber('launch')->name('launches.show');
        Route::get('/launches/{launch}/status', [AdminServerLaunchController::class, 'status'])->name('launches.status');
        Route::post('/launches/{launch}/retry', [AdminServerLaunchController::class, 'retry'])->name('launches.retry');
        Route::post('/launches/{launch}/cleanup', [AdminServerLaunchController::class, 'cleanup'])->name('launches.cleanup');
        Route::get('/create', [AdminServerController::class, 'create'])->name('create');
        Route::post('/', [AdminServerController::class, 'store'])->name('store');
        Route::get('/{server}', [AdminServerController::class, 'show'])->name('show');
        Route::get('/{server}/data', [AdminServerController::class, 'showData'])->name('show-data');
        Route::get('/{server}/edit', [AdminServerController::class, 'edit'])->name('edit');
        Route::put('/{server}', [AdminServerController::class, 'update'])->name('update');
        Route::delete('/{server}', [AdminServerController::class, 'destroy'])->name('destroy');
        Route::post('/{server}/rotate-token', [AdminServerController::class, 'rotateToken'])->name('rotate-token');
        Route::post('/{server}/verify-config', [AdminServerController::class, 'verifyClusterConfig'])->name('verify-config');
        Route::post('/{server}/fetch-stats', [AdminServerController::class, 'fetchStats'])->name('fetch-stats');
        Route::post('/{server}/fetch-gym-stats', [AdminServerController::class, 'fetchGymStats'])->name('fetch-gym-stats');
        Route::post('/assign-tenant', [AdminServerController::class, 'assignTenant'])->name('assign-tenant');
    });

    // Cluster sync queue visibility.
    Route::prefix('cluster-sync-jobs')->name('cluster-sync-jobs.')->group(function () {
        Route::get('/', [AdminClusterSyncJobController::class, 'index'])->name('index');
        Route::get('/data', [AdminClusterSyncJobController::class, 'data'])->name('data');
        Route::post('/{job}/retry', [AdminClusterSyncJobController::class, 'retry'])
            ->whereNumber('job')
            ->name('retry');
    });

    // Support Tickets (super admin queue)
    Route::prefix('support/tickets')->name('support-tickets.')->group(function () {
        Route::get('/', [AdminSupportTicketController::class, 'index'])->name('index');
        Route::get('/{supportTicket}', [AdminSupportTicketController::class, 'show'])
            ->whereNumber('supportTicket')
            ->name('show');
        Route::post('/{supportTicket}/reply', [AdminSupportTicketController::class, 'reply'])
            ->whereNumber('supportTicket')
            ->name('reply');
        Route::patch('/{supportTicket}/status', [AdminSupportTicketController::class, 'updateStatus'])
            ->whereNumber('supportTicket')
            ->name('update-status');
    });

    // Enquiries (messages from the public gyms.software contact form).
    // /data, /export and /bulk come first so /{enquiry} does not swallow them.
    Route::prefix('enquiries')->name('enquiries.')->group(function () {
        Route::get('/', [AdminEnquiryController::class, 'index'])->name('index');
        Route::get('/data', [AdminEnquiryController::class, 'data'])->name('data');
        Route::get('/export', [AdminEnquiryController::class, 'export'])->name('export');
        Route::post('/bulk', [AdminEnquiryController::class, 'bulk'])->name('bulk');
        Route::get('/{enquiry}', [AdminEnquiryController::class, 'show'])
            ->whereNumber('enquiry')
            ->name('show');
        Route::post('/{enquiry}/reply', [AdminEnquiryController::class, 'reply'])
            ->whereNumber('enquiry')
            ->name('reply');
        Route::patch('/{enquiry}', [AdminEnquiryController::class, 'update'])
            ->whereNumber('enquiry')
            ->name('update');
    });

    // Admin Reach (platform-level communications to gym owners)
    Route::prefix('reach')->name('reach.')->group(function () {
        // Self-hosted email editor API (Vue editor island on the template edit page)
        Route::prefix('editor')->name('editor.')->group(function () {
            Route::get('/workspace', [AdminReachEditorController::class, 'workspace'])->name('workspace');
            Route::get('/merge-tags', [AdminReachEditorController::class, 'mergeTags'])->name('merge-tags');
            Route::get('/saved-rows', [AdminReachEditorController::class, 'savedRows'])->name('saved-rows');
            Route::post('/templates', [AdminReachEditorController::class, 'store'])->name('templates.store');
            Route::post('/templates/import-html', [AdminReachEditorController::class, 'importHtml'])->name('templates.import-html');
            Route::get('/templates/{uuid}', [AdminReachEditorController::class, 'show'])->name('templates.show');
            Route::put('/templates/{uuid}', [AdminReachEditorController::class, 'update'])->name('templates.update');
            Route::post('/templates/{uuid}/export-html', [AdminReachEditorController::class, 'exportHtml'])->name('templates.export-html');
            Route::post('/templates/{uuid}/send-test', [AdminReachEditorController::class, 'sendTest'])->name('templates.send-test');
            Route::post('/render', [AdminReachEditorController::class, 'render'])->name('render');
            Route::post('/previews/dark', [AdminReachEditorController::class, 'darkPreview'])->name('previews.dark');
            Route::post('/audit', [AdminReachEditorController::class, 'audit'])->name('audit');
        });

        // Templates
        Route::prefix('templates')->name('templates.')->group(function () {
            Route::get('/', [AdminReachTemplateController::class, 'index'])->name('index');
            Route::get('/create', [AdminReachTemplateController::class, 'create'])->name('create');
            Route::post('/', [AdminReachTemplateController::class, 'store'])->name('store');
            Route::post('/install-starters', [AdminReachTemplateController::class, 'installStarters'])->name('install-starters');
            Route::post('/update-starters', [AdminReachTemplateController::class, 'updateStarters'])->name('update-starters');
            Route::get('/{template:uuid}/edit', [AdminReachTemplateController::class, 'edit'])->name('edit');
            Route::get('/{template:uuid}/preview', [AdminReachTemplateController::class, 'preview'])->name('preview');
            Route::put('/{template:uuid}', [AdminReachTemplateController::class, 'update'])->name('update');
            Route::post('/{template:uuid}/send-test', [AdminReachTemplateController::class, 'sendTest'])->name('send-test');
        });

        // Campaigns
        Route::prefix('campaigns')->name('campaigns.')->group(function () {
            Route::get('/', [AdminReachCampaignController::class, 'index'])->name('index');
            Route::get('/data', [AdminReachCampaignController::class, 'data'])->name('data');
            Route::get('/create', [AdminReachCampaignController::class, 'create'])->name('create');
            Route::post('/', [AdminReachCampaignController::class, 'store'])->name('store');
            Route::get('/{campaign:uuid}/edit', [AdminReachCampaignController::class, 'edit'])->name('edit');
            Route::put('/{campaign:uuid}', [AdminReachCampaignController::class, 'update'])->name('update');
            Route::post('/{campaign:uuid}/queue', [AdminReachCampaignController::class, 'queue'])->name('queue');
            Route::delete('/{campaign:uuid}', [AdminReachCampaignController::class, 'destroy'])->name('destroy');
        });

        // Automations / Future channels
        Route::prefix('automations')->name('automations.')->group(function () {
            Route::get('/', [AdminReachAutomationController::class, 'index'])->name('index');
            Route::get('/data', [AdminReachAutomationController::class, 'data'])->name('data');
            Route::get('/create', [AdminReachAutomationController::class, 'create'])->name('create');
            Route::post('/', [AdminReachAutomationController::class, 'store'])->name('store');
            Route::get('/activity', [AdminReachAutomationController::class, 'activity'])->name('activity');
            Route::get('/activity/data', [AdminReachAutomationController::class, 'activityData'])->name('activity.data');
            Route::get('/{automation}/edit', [AdminReachAutomationController::class, 'edit'])->whereNumber('automation')->name('edit');
            Route::put('/{automation}', [AdminReachAutomationController::class, 'update'])->whereNumber('automation')->name('update');
            Route::patch('/{automation}/toggle', [AdminReachAutomationController::class, 'toggle'])->whereNumber('automation')->name('toggle');
            Route::patch('/{automation}/template', [AdminReachAutomationController::class, 'updateTemplate'])->whereNumber('automation')->name('template');
            Route::post('/{automation}/duplicate', [AdminReachAutomationController::class, 'duplicate'])->whereNumber('automation')->name('duplicate');
            Route::get('/{automation}/analytics', [AdminReachAutomationController::class, 'analytics'])->whereNumber('automation')->name('analytics');
            Route::delete('/{automation}', [AdminReachAutomationController::class, 'destroy'])->whereNumber('automation')->name('destroy');
        });
        Route::get('/push', [AdminReachPushNotificationController::class, 'index'])->name('push.index');
        Route::get('/conversations', [AdminReachConversationController::class, 'index'])->name('conversations.index');
        Route::get('/conversations/{conversation:uuid}', [AdminReachConversationController::class, 'show'])->name('conversations.show');
        Route::post('/conversations/{conversation:uuid}/reply', [AdminReachConversationController::class, 'reply'])->name('conversations.reply');
        Route::get('/conversations/attachments/{attachment}', [AdminReachConversationController::class, 'downloadAttachment'])->name('conversations.attachments.download');

        // Send SMS (direct compose to platform users)
        Route::prefix('sms')->name('sms.')->group(function () {
            Route::get('/', [AdminReachSmsController::class, 'index'])->name('index');
            Route::get('/users/search', [AdminReachSmsController::class, 'search'])->name('search');
            Route::post('/', [AdminReachSmsController::class, 'send'])->name('send');
        });

        // Send Email (direct compose to platform users)
        Route::prefix('send-email')->name('send-email.')->group(function () {
            Route::get('/', [AdminReachSendEmailController::class, 'index'])->name('index');
            Route::get('/users/search', [AdminReachSendEmailController::class, 'search'])->name('search');
            Route::post('/', [AdminReachSendEmailController::class, 'send'])->name('send');
        });
    });
});

// Stripe webhooks (no auth, verified via signature)
Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle'])->name('webhooks.stripe');
// Account changes arrive as v2 events, which have their own signing secret.
Route::post('/webhooks/stripe/account-events', [StripeAccountEventController::class, 'handle'])->name('webhooks.stripe.account-events');
Route::post('/webhooks/twilio/inbound', [TwilioWebhookController::class, 'inbound'])->name('webhooks.twilio.inbound');
Route::post('/webhooks/twilio/status', [TwilioWebhookController::class, 'status'])->name('webhooks.twilio.status');

// Include auth routes
require __DIR__.'/auth.php';
