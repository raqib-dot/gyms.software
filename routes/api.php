<?php

use App\Http\Controllers\Api\FeedbackApiController;
use App\Http\Controllers\Api\KioskAppReleaseUploadController;
use App\Http\Controllers\Api\KioskAdminPinController;
use App\Http\Controllers\Api\KioskAppUpdateController;
use App\Http\Controllers\Api\KioskPairingController;
use App\Http\Controllers\Api\MailcowInboundWebhookController;
use App\Http\Controllers\Api\MembershipPlanApiController;
use App\Http\Controllers\Api\Offline\OfflineHubController;
use App\Http\Controllers\Api\Offline\OfflineSyncController;
use App\Http\Controllers\KioskController;
use App\Http\Middleware\ValidateMailcowInboundWebhook;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Kiosk pairing (platform/admin node only): a not-yet-configured kiosk asks for a
// three-word key and polls until a gym links it from its Terminals page.
Route::prefix('kiosk/pairing')
    ->middleware(['cluster.role:admin'])
    ->group(function () {
        Route::post('/', [KioskPairingController::class, 'start'])->middleware('throttle:20,1');
        // Each kiosk polls every 3 s (20/min); allow several to pair at once behind one gym IP.
        Route::get('/{code}', [KioskPairingController::class, 'poll'])->middleware('throttle:180,1');
    });

// Build machine → admin node: publish a freshly compiled kiosk APK.
// Authenticated by the shared KIOSK_APP_PUBLISH_TOKEN, not a user session.
Route::post('kiosk-app/releases', [KioskAppReleaseUploadController::class, 'store'])
    ->middleware(['cluster.role:admin', 'throttle:20,1'])
    ->name('api.kiosk-app.releases.store');

// Installed kiosk app → its own gym's address: is there a newer build, and the
// APK itself. Authenticated by the licence secret the tablet was linked with
// (X-Kiosk-Secret), so it runs on every node and relays from the admin node.
Route::prefix('kiosk-app/update')->name('api.kiosk-app.update.')->group(function () {
    // A tablet checks a few times a day; this only has to absorb a gym's worth
    // of them restarting at once behind one address.
    Route::get('/', [KioskAppUpdateController::class, 'check'])
        ->middleware('throttle:60,1')
        ->name('check');
    Route::get('/{release}/download', [KioskAppUpdateController::class, 'download'])
        ->whereUuid('release')
        ->middleware('throttle:20,1')
        ->name('download');
});

// Installed kiosk app → its own gym's address: is this the gym's kiosk admin
// PIN? Asked from the tablet's hidden admin menu before it signs itself out.
// Wrong PINs are also counted per tablet in the controller.
Route::post('kiosk-app/admin-pin', [KioskAdminPinController::class, 'verify'])
    ->middleware('throttle:20,1')
    ->name('api.kiosk-app.admin-pin');

// Kiosk API (token + secret required)
Route::prefix('kiosk')->group(function () {
    Route::middleware('kiosk.secret')->prefix('{token}')->group(function () {
        // Check-in endpoints
        Route::post('/check-in/pin', [KioskController::class, 'checkInByPin']);
        Route::post('/check-in/fingerprint', [KioskController::class, 'checkInByFingerprint']);
        Route::post('/check-in/qr', [KioskController::class, 'checkInByQrCode']);
        Route::post('/check-in/rfid', [KioskController::class, 'checkInByRfid']);
        Route::post('/check-in/{checkIn}/webcam-capture', [KioskController::class, 'addWebcamCaptureToCheckIn']);
        Route::post('/check-in/member-profile-photo', [KioskController::class, 'captureMissingMemberProfilePhoto']);
        // A member who signed in (or signed up) without a fingerprint is asked
        // for one; the token in their sign-in response is what allows it.
        Route::post('/fingerprint-enrolment/precheck', [KioskController::class, 'kioskFingerprintEnrolmentPrecheck'])
            ->middleware('throttle:60,1');
        Route::post('/fingerprint-enrolment', [KioskController::class, 'kioskFingerprintEnrolment'])
            ->middleware('throttle:20,1');
        Route::post('/check-in/renewal/payment-session', [KioskController::class, 'createCheckInRenewalPaymentSession']);
        Route::post('/check-in/renewal/complete', [KioskController::class, 'completeCheckInRenewalPayment']);
        Route::post('/check-in/renewal/pay-at-reception', [KioskController::class, 'checkInRenewalPayAtReception']);
        Route::post('/check-in/renewal-preference', [KioskController::class, 'updateCheckInRenewalPreference']);

        // Check-out endpoints
        Route::post('/check-out/pin', [KioskController::class, 'checkOutByPin']);
        Route::post('/check-out/fingerprint', [KioskController::class, 'checkOutByFingerprint']);
        Route::post('/check-out/qr', [KioskController::class, 'checkOutByQrCode']);
        Route::post('/check-out/rfid', [KioskController::class, 'checkOutByRfid']);
        Route::get('/check-out/visitors', [KioskController::class, 'checkOutVisitors']);
        Route::post('/check-out/guest', [KioskController::class, 'guestCheckOut']);
        Route::post('/check-in/guest', [KioskController::class, 'guestCheckIn']);

        // Class booking (kiosk)
        Route::post('/classes/book/pin', [KioskController::class, 'bookClassByPin']);
        Route::post('/classes/book/fingerprint', [KioskController::class, 'bookClassByFingerprint']);
        Route::post('/classes/book/qr', [KioskController::class, 'bookClassByQrCode']);

        // POS terminal (kiosk)
        Route::get('/pos/search-member', [KioskController::class, 'posSearchMember']);
        Route::get('/pos/customer/{userId}', [KioskController::class, 'posCustomerContext']);
        Route::get('/pos/barcode', [KioskController::class, 'posFindByBarcode']);
        Route::get('/pos/pending-recalls', [KioskController::class, 'posPendingRecalls']);
        Route::get('/pos/renewal-context/{membershipId}', [KioskController::class, 'posRenewalContext']);
        Route::post('/pos/transactions', [KioskController::class, 'posStoreTransaction']);

        // Card reader (Stripe Terminal). The kiosk starts a payment, then polls
        // the reference it gets back until the member has tapped.
        Route::post('/card-reader/payments', [KioskController::class, 'startCardReaderPayment']);
        Route::get('/card-reader/payments/{reference}', [KioskController::class, 'cardReaderPaymentStatus']);
        Route::post('/card-reader/payments/{reference}/cancel', [KioskController::class, 'cancelCardReaderPayment']);
        // A Bluetooth reader is collected on by the tablet's own Terminal SDK,
        // which needs a Stripe token the kiosk page fetches for it, and has no
        // pairing code — so the tablet reports the reader it connected to.
        Route::get('/card-reader/connection-token', [KioskController::class, 'cardReaderConnectionToken']);
        Route::post('/card-reader/mobile-readers', [KioskController::class, 'registerKioskMobileReader']);
        Route::post('/card-reader/reader-state', [KioskController::class, 'reportKioskReaderState']);

        // Member registration
        Route::post('/register/member/email-check', [KioskController::class, 'memberRegistrationEmailCheck']);
        Route::post('/register/member/fingerprint-precheck', [KioskController::class, 'memberRegistrationFingerprintPrecheck']);
        // The member proves the address by tapping a link in the email; the
        // kiosk asks the status endpoint whether that has happened yet.
        Route::post('/register/member/email-verification', [KioskController::class, 'sendMemberRegistrationEmailLink']);
        Route::get('/register/member/email-verification', [KioskController::class, 'memberRegistrationEmailVerificationStatus']);
        Route::post('/register/member/payment-session', [KioskController::class, 'createMemberRegistrationPaymentSession']);
        Route::post('/register/member', [KioskController::class, 'memberRegistration']);

        // Member photos (for kiosk UI)
        Route::get('/members/{member}/photo', [KioskController::class, 'memberPhoto']);

        // Occupancy
        Route::get('/occupancy', [KioskController::class, 'getOccupancy']);

        // The app is open and showing its options (Terminals page YES/NO).
        Route::post('/heartbeat', [KioskController::class, 'heartbeat']);

        // Feedback submission
        Route::post('/feedback', [FeedbackApiController::class, 'submitKioskFeedbackToken']);
    });
});

/*
|--------------------------------------------------------------------------
| Offline hubs
|--------------------------------------------------------------------------
|
| The PC in a gym that keeps the kiosks running when the line drops. It pulls
| the gym down, serves the tablets over the LAN, and pushes the day back up.
|
| Only the hub talks to us; the tablets never do. Design and the reasoning
| behind that: docs/KIOSK_OFFLINE_MODE.md
|
*/
Route::prefix('offline')->name('api.offline.')->group(function (): void {
    // The one call a hub makes before it has anything to authenticate with.
    // The activation code is what stands in for credentials, so it is
    // throttled: it is three words, and three words are guessable given long
    // enough.
    Route::post('hubs/activate', [OfflineHubController::class, 'activate'])
        ->middleware('throttle:10,1')
        ->name('hubs.activate');

    Route::middleware('offline.hub')->group(function (): void {
        Route::post('hubs/heartbeat', [OfflineHubController::class, 'heartbeat'])->name('hubs.heartbeat');
        Route::get('sync/pull', [OfflineSyncController::class, 'pull'])->name('sync.pull');
        Route::post('sync/push', [OfflineSyncController::class, 'push'])->name('sync.push');
    });
});

// Public membership plans (for member registration/purchase)
Route::get('/public/membership-plans', [MembershipPlanApiController::class, 'publicPlans'])
    ->middleware('throttle:60,1');

// First-party super-admin JSON endpoints are registered in routes/web.php under
// the `/api/super-admin` prefix so they inherit the same session-backed `web`
// middleware stack as the admin pages themselves. Mounting them inside the
// `api` group was causing EncryptCookies/StartSession to interact incorrectly
// behind the production proxy, which produced unauthenticated requests despite
// a valid session cookie.

// Webhook endpoints
Route::prefix('webhooks')->group(function () {
    Route::post('/gocardless', [\App\Http\Controllers\Webhooks\GoCardlessWebhookController::class, 'handle'])
        ->name('webhooks.gocardless');
    Route::post('/tide', [\App\Http\Controllers\Webhooks\TideWebhookController::class, 'handle']);
});

Route::prefix('internal/mailcow')
    ->middleware(ValidateMailcowInboundWebhook::class)
    ->group(function () {
        Route::post('/inbound', [MailcowInboundWebhookController::class, 'store']);
    });
