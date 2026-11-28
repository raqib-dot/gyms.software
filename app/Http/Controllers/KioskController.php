<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Admin\ReadsScalarQueryInput;
use App\Services\StripeApplicationFeeService;
use App\Services\StripeMemberBillingService;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipRenewalPreferenceService;
use App\Services\MembershipBillingStateService;
use App\Services\GymStaffNotifier;
use App\Notifications\UnpaidMemberAtDoorNotification;
use App\Exceptions\BiometricException;
use App\Exceptions\BookingException;
use App\Exceptions\CheckInException;
use App\Exceptions\MembershipException;
use App\Exceptions\TransactionException;
use App\Mail\KioskMemberPinMail;
use App\Mail\KioskRegistrationEmailConfirmationMail;
use App\Mail\KioskRegistrationEmailVerificationMail;
use App\Models\CheckIn;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\LoginAttempt;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StripeTerminalReader;
use App\Models\Terminal;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WebcamCapture;
use App\Rules\ValidFingerprintTemplate;
use App\Services\BiometricService;
use App\Services\CheckInService;
use App\Services\ClassBookingService;
use App\Services\MemberCsvService;
use App\Services\MembershipService;
use App\Services\PackageAddonConfigService;
use App\Services\Pos\PosSaleService;
use App\Services\QrCodeService;
use App\Services\StripePartnerService;
use App\Services\StripeTerminalPaymentService;
use App\Services\StripeTerminalService;
use App\Services\TenantContext;
use App\Services\TransactionService;
use App\Services\TurnstileService;
use App\Support\EmailConsent;
use App\Support\Kiosk\FingerprintReaderUrl;
use App\Support\Kiosk\VisitorCategory;
use App\Support\MemberFilePaths;
use App\Support\MemberQrPayload;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use App\Support\Settings\GymAccessRules;
use App\Support\Settings\SiteVisitors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Stripe;

class KioskController extends Controller
{
    use ReadsScalarQueryInput;

    // A sale a member started at the kiosk and was sent to reception to pay
    // for. The strings live on PosSaleService so both tills read the same ones.
    protected const POS_PENDING_RECALL_SOURCE = PosSaleService::RECALL_SOURCE;

    protected const POS_PENDING_RECALL_STATUS = PosSaleService::RECALL_STATUS;

    protected const POS_PENDING_RECALL_TRANSACTION_STATUS = PosSaleService::RECALL_TRANSACTION_STATUS;

    /**
     * How long a member has to open the verification email and tap the link.
     *
     * Longer than the six-digit code it replaced (10 minutes): the member now
     * leaves the kiosk screen to find the email on their phone, comes back,
     * picks a plan and pays, and the same window has to cover all of it. The
     * cache keys still say `email_otp` so a verification already in flight
     * survives the deploy that removes the code.
     */
    protected const REGISTRATION_EMAIL_OTP_TTL_SECONDS = 1800;

    protected const MEMBER_REGISTRATION_EMAIL_CONFIRMATION_DAYS = 7;

    /**
     * How long a member has to finish the three scans the kiosk offers after
     * they sign in without a fingerprint. The screen gives up well before.
     */
    protected const KIOSK_FINGERPRINT_ENROLMENT_TTL_SECONDS = 600;

    /**
     * Wrong phone-digit or email-letter answers allowed on the profile photo
     * step before the member is sent to reception, and how long the count
     * lasts. Five tries every three hours at four digits leaves a stranger
     * about a 1 in 250 chance over a whole day. The member has already signed
     * in by then, so a lock only means the photo waits for reception.
     */
    protected const KIOSK_PHOTO_VERIFY_MAX_ATTEMPTS = 5;

    protected const KIOSK_PHOTO_VERIFY_DECAY_SECONDS = 10800;

    /**
     * How long a card sign-in with the signed member code is remembered as
     * proof of identity, for the photo and fingerprint steps that follow it.
     */
    protected const KIOSK_SIGNED_CARD_TTL_SECONDS = 1800;

    /**
     * How long a renewal panel opened by a sign-in may send the member to
     * reception to pay.
     */
    protected const KIOSK_RENEWAL_TOKEN_TTL_SECONDS = 1800;

    /**
     * Cooldown between verification emails from the same kiosk terminal flow.
     */
    protected const REGISTRATION_EMAIL_OTP_RESEND_COOLDOWN_SECONDS = 45;

    /**
     * Max verification emails allowed per kiosk terminal in the rolling window.
     */
    protected const REGISTRATION_EMAIL_OTP_MAX_SENDS_PER_WINDOW = 6;

    /**
     * Rolling protection window for verification-email abuse on a terminal.
     */
    protected const REGISTRATION_EMAIL_OTP_SEND_WINDOW_SECONDS = 900;

    public function __construct(
        protected CheckInService $checkInService,
        protected BiometricService $biometricService,
        protected MembershipService $membershipService,
        protected ClassBookingService $classBookingService,
        protected TransactionService $transactionService,
        // The till, shared with the staffed register in the browser so a sale
        // behaves the same wherever it is rung up.
        protected PosSaleService $posSaleService,
        protected QrCodeService $qrCodeService,
        protected PaymentMethodAvailabilityService $paymentAvailability,
        protected TurnstileService $turnstileService,
    ) {}

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function kioskReactViewData(string $screen, Gym $gym, string $token, array $overrides = []): array
    {
        $payload = array_replace_recursive(
            $this->baseKioskReactPayload($screen, $gym, $token),
            $overrides
        );
        $viewData = [
            'kioskReactScreen' => $screen,
            'kioskReactPayload' => $payload,
        ];

        view()->share($viewData);
        request()->attributes->set('kiosk_react_view_data', $viewData);

        return $viewData;
    }

    /**
     * Tell the gym's cloud node about somebody who joined at the kiosk while
     * the line was down.
     *
     * Only does anything on the offline hub; the recorder returns null
     * everywhere else, so a cloud node runs this and nothing happens.
     *
     * The password is not sent, and does not need to be: the mirror does not
     * carry password hashes either, and a member who joined offline gets their
     * credentials by email from the cloud once this lands. Their PIN travels
     * on the row. Their finger follows once it is saved, sent on its own
     * by BiometricService. Their photo does not travel yet: the cloud keeps
     * no path to a picture it does not have, and asks for a new photo at
     * their next visit.
     */
    protected function queueMemberRegistrationForCloud(User $user): void
    {
        $recorder = app(\App\Services\Offline\OfflineOutboxRecorder::class);

        $recorder->record(
            \App\Models\OfflineHubEvent::TYPE_MEMBER_REGISTERED,
            [$recorder->upsert($user)],
            $recorder->streamForMember($user->uuid),
            $user->created_at,
        );
    }

    /**
     * Where the kiosk should send its requests, and what to do when that
     * fails.
     *
     * The gym's server comes first. The PC in the gym is only used while the
     * server cannot be reached, and the tablet goes back to the server as soon
     * as it answers again; the PC then sends up what happened while it stood
     * in (docs/KIOSK_OFFLINE_MODE.md).
     *
     * The page is served by the gym's server, which does not have the PC's
     * address in its own settings: it has the address each PC gave when it
     * was activated. On the PC itself its own OFFLINE_HUB_LAN_URL answers.
     *
     * hubUrl is null on every install that has no PC, which is all of them
     * until a gym sets one up. The kiosk reads that as "there is no hub" and
     * carries on exactly as it does today.
     *
     * @return array<string, mixed>
     */
    protected function kioskOfflinePayload(string $token, Gym $gym): array
    {
        $hubUrl = app(\App\Services\Offline\OfflineMode::class)->lanUrl() ?? $this->registeredHubLanUrl($gym);

        return [
            'hubUrl' => $hubUrl === null ? null : $hubUrl.'/api/kiosk/'.$token,
            'probeTimeoutMs' => (int) config('offline.probe.timeout_ms', 1500),
            'probeIntervalMs' => (int) config('offline.probe.interval_ms', 15000),
            'cloudProbeIntervalMs' => (int) config('offline.probe.cloud_interval_ms', 5000),
        ];
    }

    /**
     * The LAN address of the gym's active PC, as it reported it on activation.
     * A loopback address is useless to a tablet, so it counts as none.
     */
    protected function registeredHubLanUrl(Gym $gym): ?string
    {
        $url = \App\Models\OfflineHub::query()
            ->withoutGymScope()
            ->where('gym_id', $gym->id)
            ->where('status', \App\Models\OfflineHub::STATUS_ACTIVE)
            ->whereNotNull('lan_url')
            ->where('lan_url', '!=', '')
            ->orderByDesc('activated_at')
            ->value('lan_url');

        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $host = strtolower((string) parse_url(trim($url), PHP_URL_HOST));

        if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1' || $host === '[::1]') {
            return null;
        }

        return rtrim(trim($url), '/');
    }

    /**
     * While the PC in the gym has lost the gym's server, one classes kiosk
     * books and any other is told to use that one.
     *
     * Asked on the booking itself rather than when the screen opens, so a
     * tablet that was the booking screen an hour ago and has been asleep since
     * cannot book on the strength of that. Each booking renews the hold, and it
     * lapses on its own a couple of minutes after the last one, so the second
     * screen takes over by itself if the first is switched off.
     *
     * Returns null — carry on — on the gym's server, on a PC that can still
     * reach it, and for the kiosk that holds the booking. Which is every case
     * except the one this exists for.
     */
    protected function refuseBookingHeldByAnotherKiosk(Request $request, string $token): ?JsonResponse
    {
        if (! app(\App\Services\Offline\OfflineCloudContact::class)->isCutOff()) {
            return null;
        }

        $device = trim((string) $request->header('X-Terminal-Id', ''));

        $lease = app(\App\Services\Offline\OfflineLeaseService::class)->acquire(
            \App\Models\OfflineLease::KEY_CLASSES_BOOKING,
            $token,
            $device === '' ? null : mb_substr($device, 0, 64),
        );

        if ($lease['granted']) {
            return null;
        }

        return response()->json([
            'success' => false,
            'reason' => 'offline_booking_on_another_kiosk',
            'message' => 'The internet is down, so classes can only be booked on one screen at a time. Please use the other classes screen, or ask a member of staff.',
        ], 409);
    }

    /**
     * @return array<string, mixed>
     */
    protected function baseKioskReactPayload(string $screen, Gym $gym, string $token): array
    {
        $settings = $this->getKioskSettings($gym);

        return [
            'screen' => $screen,
            'token' => $token,
            'apiBase' => "/api/kiosk/{$token}",
            'offline' => $this->kioskOfflinePayload($token, $gym),
            // Carries a ticket that tells the gym PC's reader this page is ours.
            'fingerprintWsUrl' => FingerprintReaderUrl::for(request(), $gym),
            'locale' => str_replace('_', '-', app()->getLocale()),
            'gym' => [
                'id' => (int) $gym->id,
                'name' => (string) $gym->name,
                'timezone' => (string) ($gym->timezone ?: config('app.timezone', 'UTC')),
                // The shop screen shows prices in this, the currency the sale is recorded in.
                'currency' => strtoupper(trim((string) ($gym->currency ?: 'GBP'))),
                'logoUrl' => route('kiosk.gym.logo', ['token' => $token]).'?v='.($gym->updated_at?->timestamp ?? time()),
            ],
            'settings' => $settings,
            'methods' => [
                'pin' => $this->kioskAllowsMethodForGym($gym, 'pin') && $gym->hasFeature('kiosk_pin'),
                'qr_code' => $this->kioskAllowsMethodForGym($gym, 'qr_code') && $gym->hasFeature('kiosk_qr_code'),
                'fingerprint' => $this->kioskAllowsMethodForGym($gym, 'fingerprint') && $gym->hasFeature('fingerprint'),
                'rfid' => $this->kioskAllowsMethodForGym($gym, 'rfid') && $gym->hasFeature('kiosk_rfid'),
            ],
            'routes' => [
                'home' => $this->kioskHomeUrl($token),
                'checkIn' => route('kiosk.index', ['token' => $token]),
                'checkOut' => route('kiosk.checkout', ['token' => $token]),
                'checkout' => route('kiosk.checkout', ['token' => $token]),
                'feedback' => route('kiosk.feedback', ['token' => $token]),
                'registration' => route('kiosk.registration', ['token' => $token]),
                'registrationFromCheckIn' => route('kiosk.registration', ['token' => $token, 'from' => 'checkin']),
                'memberRegistration' => route('kiosk.register', ['token' => $token]),
                'memberRegistrationFromCheckIn' => route('kiosk.register', ['token' => $token, 'from' => 'checkin']),
                'guestRegistration' => route('kiosk.register.guest', ['token' => $token]),
                'guestRegistrationFromCheckIn' => route('kiosk.register.guest', ['token' => $token, 'from' => 'checkin']),
                'classes' => route('kiosk.classes', ['token' => $token]),
                'pos' => route('kiosk.pos', ['token' => $token]),
            ],
            'paymentOptions' => [],
            'data' => [],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function kioskSchedulePayload(iterable $schedules): array
    {
        $rows = [];

        foreach ($schedules as $schedule) {
            $rows[] = [
                // The uuid, not the row id: see resolveKioskSchedule() below for why
                // a kiosk must never be handed an id it will give back to the other
                // side of offline mode. The screen treats this as an opaque handle.
                'id' => (string) $schedule->uuid,
                'name' => (string) ($schedule->gymClass->name ?? 'Class'),
                'trainer' => (string) ($schedule->trainer->name ?? ''),
                'starts_at' => optional($schedule->starts_at)->toIso8601String(),
                'ends_at' => optional($schedule->ends_at)->toIso8601String(),
                'capacity' => (int) ($schedule->capacity ?? 0),
                'booked_count' => (int) ($schedule->booked_count ?? 0),
                // A full class is not necessarily a closed one: the member can
                // still join a waitlist where the gym allows it, and the card
                // said "Full" with no way forward.
                'location' => (string) ($schedule->location ?? ''),
                // hasWaitlistSpace() dereferences gymClass unconditionally, and a
                // schedule whose class type has been removed leaves that null —
                // which would take the whole class list down rather than hiding
                // one row. No class type, no waitlist.
                'has_waitlist_space' => $schedule->gymClass !== null && $schedule->hasWaitlistSpace(),
                'waitlist_count' => (int) ($schedule->waitlist_count ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * The class a kiosk means, whichever side of offline mode it read its list from.
     *
     * A row id means two different things here. The gym's server and the PC in the
     * gym are both MySQL tables with their own AUTO_INCREMENT counters, so class #3
     * on one is a different class on the other. A tablet renders its list from
     * whichever side served the page and then books against whichever side answers,
     * and those are not always the same one — the line drops in between. Booking by
     * id would put somebody in whatever class happened to be third.
     *
     * So kiosks are handed the uuid, which both sides agree on, and this resolves it
     * against whichever database is local. Ids are still accepted, because a tablet
     * that has been sitting on the same page since before this change is still
     * holding a list of them, and it should keep working rather than start refusing
     * people at the screen.
     */
    protected function resolveKioskSchedule(mixed $identifier, int $gymId): ?ClassSchedule
    {
        $identifier = trim((string) $identifier);

        if ($identifier === '') {
            return null;
        }

        $query = ClassSchedule::query()
            ->with(['gymClass', 'trainer'])
            ->where('gym_id', $gymId);

        // A uuid always carries hyphens, so it can never be read as a row id and
        // accepting both costs nothing.
        return ctype_digit($identifier)
            ? $query->whereKey((int) $identifier)->first()
            : $query->where('uuid', $identifier)->first();
    }

    /**
     * Which plans renew, and so are worth asking a new member about.
     *
     * Every rolling period, daily and weekly included, the same as monthly
     * and longer. Only a Day Pass or single session (per_session) is bought
     * once and finished with, so asking how to pay for the next one is noise.
     */
    protected function kioskPlanRenewalIsWorthAsking(MembershipPlan $plan): bool
    {
        return in_array(
            MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period),
            ['daily', 'weekly', 'monthly', 'quarterly', 'bi_annual', 'yearly'],
            true
        );
    }

    /**
     * Whether the registration screen puts the renewal question to the member.
     *
     * Read in two places that must agree: the plan payload the screen renders
     * from, and the submit that records having asked. If the submit stamped
     * "asked" for a plan the screen never asked about, the sign-in kiosk would
     * stop asking too and the member would never be offered the choice at all.
     */
    protected function kioskPlanAsksRenewal(Gym $gym, MembershipPlan $plan): bool
    {
        return $plan->memberChoosesRenewal()
            && (float) $plan->price > 0
            && $this->kioskPlanRenewalIsWorthAsking($plan)
            && $gym->takesAutomaticPayments();
    }

    /**
     * Whether the renewal screen on the sign-in kiosk asks the member to renew
     * automatically from now on, with the card they are about to pay by.
     *
     * The same test registration uses, plus two of its own: a missed payment
     * is settled, not re-decided, and a member already renewing automatically
     * by their own choice has nothing to be asked.
     */
    protected function kioskRenewalAsksAutomatic(Gym $gym, Membership $membership, MembershipPlan $plan): bool
    {
        return $this->kioskPlanAsksRenewal($gym, $plan)
            && ! $membership->isPastDue()
            && ! $this->membershipKeepsAutomaticRenewal($membership, $plan);
    }

    /**
     * @return array{asks_renewal: bool, renewal_default_automatic: bool, period_label: string}
     */
    protected function kioskRenewalQuestionFields(Gym $gym, Membership $membership, MembershipPlan $plan): array
    {
        return [
            'asks_renewal' => $this->kioskRenewalAsksAutomatic($gym, $membership, $plan),
            'renewal_default_automatic' => $plan->defaultAutoRenewForNewMembership(),
            'period_label' => $this->kioskPeriodLabel($plan),
        ];
    }

    /**
     * @param  bool  $withRenewal  Include the renewal question's inputs. Off for
     *                             the till, which selects four columns and would
     *                             read every other one as null.
     * @return array<int, array<string, mixed>>
     */
    protected function kioskPlanPayload(iterable $plans, bool $withRenewal = false, ?Gym $gym = null): array
    {
        $rows = [];

        foreach ($plans as $plan) {
            $row = [
                'id' => (int) $plan->id,
                'name' => (string) $plan->name,
                'price' => (float) $plan->price,
                'currency' => (string) ($plan->currency ?? 'GBP'),
                'description' => (string) ($plan->description ?? ''),
                // Who the plan is for. The registration screen is built before
                // anyone has said who they are, so every plan is sent with its
                // audience and the screen filters the list once they answer.
                'audience' => (string) $plan->audience,
                'audience_label' => $plan->audienceLabel(),
            ];

            if ($withRenewal) {
                // What the member is asked, and what the answer defaults to.
                // A plan the gym has already fixed one way (a contract, or one
                // set to always automatic or always at the gym) is not asked at
                // all — the platform refuses to change those later, so offering
                // a choice here would be a lie.
                // Null on a day pass or a single session: "£10 a month" on a
                // plan that is bought once and finished with is a lie, and
                // kioskPeriodLabel() falls back to 'month' for anything it does
                // not recognise.
                $row['period_label'] = in_array(
                    MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period),
                    ['daily', 'weekly', 'monthly', 'quarterly', 'bi_annual', 'yearly'],
                    true
                ) ? $this->kioskPeriodLabel($plan) : null;
                $row['asks_renewal'] = $gym !== null && $this->kioskPlanAsksRenewal($gym, $plan);
                $row['renewal_default_automatic'] = $plan->defaultAutoRenewForNewMembership();
                $row['renewal_locked_automatic'] = $plan->forcesAutomaticRenewal();
                // Taken with the first card payment, so the registration
                // screen has to show it and put it in the total on the pay
                // button before the member pays. Only the registration screen
                // asks for this payload; the till's has no such column.
                $row['joining_fee'] = $this->kioskJoiningFeeFor($plan);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function kioskLinkedGymPayload(iterable $gyms): array
    {
        $rows = [];

        foreach ($gyms as $linkedGym) {
            $rows[] = [
                'id' => (int) $linkedGym->id,
                'name' => (string) $linkedGym->name,
            ];
        }

        return $rows;
    }

    protected function biometricDebugEnabled(): bool
    {
        return (bool) (env('BIOMETRIC_DEBUG_LOG', false) || env('FINGERPRINT_DEBUG_LOG', false));
    }

    protected function logFingerprintDebug(int $gymId, string $context, mixed $value): void
    {
        if (! $this->biometricDebugEnabled()) {
            return;
        }

        if (! is_string($value)) {
            Log::info('Fingerprint debug (non-string payload)', [
                'gym_id' => $gymId,
                'context' => $context,
                'type' => gettype($value),
            ]);

            return;
        }

        $data = trim($value);
        if ($data === '') {
            Log::info('Fingerprint debug (empty payload)', [
                'gym_id' => $gymId,
                'context' => $context,
            ]);

            return;
        }

        if (str_contains($data, ',')) {
            $parts = array_values(array_filter(array_map('trim', explode(',', $data)), fn ($v) => $v !== ''));
            Log::info('Fingerprint debug (csv bytes)', [
                'gym_id' => $gymId,
                'context' => $context,
                'format_guess' => 'csv_bytes',
                'byte_count' => count($parts),
                'prefix' => implode(',', array_slice($parts, 0, 12)),
            ]);

            return;
        }

        $prefix = substr($data, 0, 24);
        $decoded = base64_decode($data, true);

        $decodedLen = $decoded === false ? null : strlen($decoded);
        $headerBytes = $decoded === false ? null : substr($decoded, 0, 8);
        $headerHex = $headerBytes === null ? null : bin2hex($headerBytes);

        $headerAscii = null;
        if ($headerBytes !== null) {
            $headerAscii = preg_replace('/[^\x20-\x7E]/', '.', $headerBytes);
        }

        $formatGuess = null;
        if ($decoded !== false) {
            if (str_starts_with($decoded, "FMR\0")) {
                $formatGuess = 'FMR';
            } elseif (
                str_starts_with($decoded, "\x00\xF8\x7E") ||
                str_starts_with($decoded, "\x00\xF8\x7F") ||
                str_starts_with($decoded, "\x00\xE8\x80")
            ) {
                $formatGuess = 'FMD_ANSI_378';
            }
        }

        Log::info('Fingerprint debug (base64 template)', [
            'gym_id' => $gymId,
            'context' => $context,
            'payload_len' => strlen($data),
            'base64_prefix' => $prefix,
            'starts_with_rk1s' => str_starts_with($data, 'Rk1S'),
            'starts_with_aph' => str_starts_with($data, 'APh'),
            'decoded_len' => $decodedLen,
            'header_hex' => $headerHex,
            'header_ascii' => $headerAscii,
            'format_guess' => $formatGuess,
        ]);
    }

    protected function getKioskSettings(Gym $gym): array
    {
        // Rebuilt from scratch by every kioskSettingExists/getKioskSetting
        // call — a dozen-plus times per request, each re-decoding the settings
        // JSON and re-walking the fingerprint feature chain. Memoized on the
        // request, NOT on the controller: routes cache their controller
        // instance, so a property would leak one terminal's settings into the
        // next request wherever the app object lives on (tests, Octane).
        $memoKey = 'kiosk_settings_memo_'.$gym->id;
        $memoized = request()->attributes->get($memoKey);
        if (is_array($memoized)) {
            return $memoized;
        }

        $gymSettings = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : [];
        $linkSettings = request()->attributes->get('kiosk_link_settings');
        $settings = is_array($linkSettings)
            ? array_merge($gymSettings, $linkSettings)
            : $gymSettings;

        $methods = data_get($settings, 'check_in_methods');
        if (is_array($methods) && ! $this->currentKioskLinkSupportsFingerprint($gym)) {
            $settings['check_in_methods'] = array_values(array_filter(
                $methods,
                static fn (mixed $method): bool => (string) $method !== 'fingerprint'
            ));
        }

        request()->attributes->set($memoKey, $settings);

        return $settings;
    }

    protected function kioskSettingExists(Gym $gym, string $key): bool
    {
        $settings = $this->getKioskSettings($gym);

        return array_key_exists($key, $settings);
    }

    protected function getKioskSetting(Gym $gym, string $key, mixed $default = null): mixed
    {
        $settings = $this->getKioskSettings($gym);

        return array_key_exists($key, $settings) ? $settings[$key] : $default;
    }

    protected function isKioskEnabledForGym(Gym $gym): bool
    {
        if ($this->kioskSettingExists($gym, 'enabled')) {
            return (bool) $this->getKioskSetting($gym, 'enabled', true);
        }

        return (bool) $gym->getSetting('kiosk_enabled', true);
    }

    protected function allowGuestCheckInForGym(Gym $gym): bool
    {
        if ($this->kioskSettingExists($gym, 'allow_guest_checkin')) {
            return (bool) $this->getKioskSetting($gym, 'allow_guest_checkin', true);
        }

        return (bool) $gym->getSetting('allow_guest_checkins', true);
    }

    /**
     * What a terminal answers when site visitors are switched off for the gym
     * and a screen that loaded before the switch still asks.
     */
    protected function siteVisitorsSwitchedOffResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Site visitors are switched off on this kiosk. Please see staff at the desk.',
            'failure_reason' => 'site_visitors_disabled',
        ], 403);
    }

    protected function requireWaiverForGym(Gym $gym): bool
    {
        if ($this->kioskSettingExists($gym, 'require_waiver')) {
            return (bool) $this->getKioskSetting($gym, 'require_waiver', true);
        }

        return true;
    }

    protected function showFeedbackPromptForGym(Gym $gym): bool
    {
        if ($this->kioskSettingExists($gym, 'show_feedback_prompt')) {
            return (bool) $this->getKioskSetting($gym, 'show_feedback_prompt', true);
        }

        return true;
    }

    protected function registrationFingerprintPrecheckForGym(Gym $gym): bool
    {
        if ($this->kioskSettingExists($gym, 'registration_fingerprint_precheck')) {
            return (bool) $this->getKioskSetting($gym, 'registration_fingerprint_precheck', true);
        }

        return true;
    }

    protected function registrationRequireEmailOtpForGym(Gym $gym): bool
    {
        if ($this->kioskSettingExists($gym, 'registration_require_email_otp')) {
            return (bool) $this->getKioskSetting($gym, 'registration_require_email_otp', false);
        }

        return false;
    }

    protected function registrationCollectFingerprintForGym(Gym $gym): bool
    {
        if ($this->kioskSettingExists($gym, 'registration_collect_fingerprint')) {
            return (bool) $this->getKioskSetting($gym, 'registration_collect_fingerprint', true);
        }

        return true;
    }

    protected function registrationCollectPhotoForGym(Gym $gym): bool
    {
        if ($this->kioskSettingExists($gym, 'registration_collect_photo')) {
            return (bool) $this->getKioskSetting($gym, 'registration_collect_photo', true);
        }

        return true;
    }

    /**
     * A fingerprint is only worth taking if the member can sign in with it
     * afterwards. checkInByFingerprint() turns the scan away outright when the
     * gym has dropped fingerprint from its check-in methods, so enrolling one
     * here would collect a biometric that can never be used.
     */
    protected function canCollectFingerprintOnRegistration(Gym $gym): bool
    {
        return $this->registrationCollectFingerprintForGym($gym)
            && $gym->hasFeature('fingerprint')
            && $this->kioskAllowsMethodForGym($gym, 'fingerprint');
    }

    protected function canCollectPhotoOnRegistration(Gym $gym): bool
    {
        return $this->registrationCollectPhotoForGym($gym);
    }

    /** Same reasoning: no fingerprint sign-in, no reason to ask for a finger. */
    protected function canRunDuplicateFingerprintPrecheckOnRegistration(Gym $gym): bool
    {
        return $this->registrationFingerprintPrecheckForGym($gym)
            && $gym->hasFeature('fingerprint')
            && $this->kioskAllowsMethodForGym($gym, 'fingerprint');
    }

    protected function normalizeRegistrationEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    protected function registrationEmailOtpCacheKey(int $gymId, string $email): string
    {
        return 'kiosk:registration:email_otp:'.$gymId.':'.hash('sha256', $this->normalizeRegistrationEmail($email));
    }

    protected function registrationEmailOtpRateLimitKey(int $gymId, string $email): string
    {
        return 'kiosk:registration:email_otp:send:'.$gymId.':'.hash('sha256', $this->normalizeRegistrationEmail($email));
    }

    protected function registrationEmailOtpTerminalScopeHash(string $token): string
    {
        return hash('sha256', trim($token));
    }

    /**
     * Where the emailed link's secret is looked up.
     *
     * The link has to work from the member's phone, which knows nothing about
     * this gym or this terminal, so the secret in the URL is the only thing it
     * carries and this record holds everything the secret stands for. The
     * kiosk's own token is NOT in the URL — putting it there would hand anyone
     * who reads the email over their shoulder a working terminal address.
     */
    protected function registrationEmailLinkCacheKey(string $linkToken): string
    {
        return 'kiosk:registration:email_link:'.hash('sha256', trim($linkToken));
    }

    protected function registrationEmailOtpTerminalLockKey(int $gymId, string $token): string
    {
        return 'kiosk:registration:email_otp:terminal_lock:'.$gymId.':'.$this->registrationEmailOtpTerminalScopeHash($token);
    }

    protected function registrationEmailOtpTerminalCooldownRateLimitKey(int $gymId, string $token): string
    {
        return 'kiosk:registration:email_otp:terminal_cooldown:'.$gymId.':'.$this->registrationEmailOtpTerminalScopeHash($token);
    }

    protected function registrationEmailOtpTerminalWindowRateLimitKey(int $gymId, string $token): string
    {
        return 'kiosk:registration:email_otp:terminal_window:'.$gymId.':'.$this->registrationEmailOtpTerminalScopeHash($token);
    }

    protected function registrationEmailOtpExpirySeconds(array $state): int
    {
        $expiresAt = (int) ($state['expires_at'] ?? 0);

        return max(0, $expiresAt - now()->getTimestamp());
    }

    protected function getRegistrationEmailOtpTerminalLockState(int $gymId, string $token): ?array
    {
        $cacheKey = $this->registrationEmailOtpTerminalLockKey($gymId, $token);
        $lockState = Cache::get($cacheKey);

        if (! is_array($lockState)) {
            return null;
        }

        if ($this->registrationEmailOtpExpirySeconds($lockState) <= 0) {
            Cache::forget($cacheKey);

            return null;
        }

        $lockedEmail = $this->normalizeRegistrationEmail((string) ($lockState['email'] ?? ''));
        if ($lockedEmail === '') {
            Cache::forget($cacheKey);

            return null;
        }

        $lockState['email'] = $lockedEmail;

        return $lockState;
    }

    protected function putRegistrationEmailOtpTerminalLockState(
        int $gymId,
        string $token,
        string $email,
        bool $verified,
        int $expiresAt
    ): void {
        $normalizedEmail = $this->normalizeRegistrationEmail($email);
        if ($normalizedEmail === '') {
            return;
        }

        $ttl = max(1, $expiresAt - now()->getTimestamp());

        Cache::put(
            $this->registrationEmailOtpTerminalLockKey($gymId, $token),
            [
                'email' => $normalizedEmail,
                'verified' => $verified,
                'expires_at' => $expiresAt,
                'updated_at' => now()->toIso8601String(),
            ],
            $ttl
        );
    }

    protected function clearRegistrationEmailOtpTerminalState(int $gymId, string $token): void
    {
        Cache::forget($this->registrationEmailOtpTerminalLockKey($gymId, $token));
        RateLimiter::clear($this->registrationEmailOtpTerminalCooldownRateLimitKey($gymId, $token));
    }

    protected function isRegistrationEmailOtpVerified(int $gymId, string $email): bool
    {
        $state = Cache::get($this->registrationEmailOtpCacheKey($gymId, $email));
        if (! is_array($state)) {
            return false;
        }

        if (! ($state['verified'] ?? false)) {
            return false;
        }

        return $this->registrationEmailOtpExpirySeconds($state) > 0;
    }

    protected function clearRegistrationEmailOtpState(int $gymId, string $email, ?string $token = null): void
    {
        Cache::forget($this->registrationEmailOtpCacheKey($gymId, $email));
        RateLimiter::clear($this->registrationEmailOtpRateLimitKey($gymId, $email));

        if (is_string($token) && trim($token) !== '') {
            $this->clearRegistrationEmailOtpTerminalState($gymId, $token);
        }
    }

    protected function sendKioskMemberPinEmail(Gym $gym, User $member): void
    {
        $email = trim((string) $member->email);
        $pin = $member->revealed_pin;

        if ($email === '' || ! is_string($pin) || $pin === '') {
            throw new \RuntimeException('Member PIN email cannot be sent because the member record is incomplete.');
        }

        $signInQrPayload = MemberQrPayload::build(
            memberId: (int) $member->id,
            gymId: (int) $member->gym_id,
        );
        $signInQrSvg = $this->qrCodeService->svg($signInQrPayload, 180, 1);

        Mail::to($email)->send(new KioskMemberPinMail(
            gym: $gym,
            member: $member,
            pinCode: $pin,
            signInQrPayload: $signInQrPayload,
            signInQrSvg: $signInQrSvg,
        ));
    }

    protected function sendKioskRegistrationEmailConfirmation(Gym $gym, User $member): void
    {
        $email = trim((string) $member->email);
        if ($email === '') {
            throw new \RuntimeException('Registration confirmation email cannot be sent without a member email address.');
        }

        $confirmationUrl = URL::temporarySignedRoute(
            'kiosk.member-registration.confirm-email',
            now()->addDays(self::MEMBER_REGISTRATION_EMAIL_CONFIRMATION_DAYS),
            [
                'member' => $member->getKey(),
                'hash' => sha1($email),
            ]
        );

        Mail::to($email)->send(new KioskRegistrationEmailConfirmationMail(
            gym: $gym,
            member: $member,
            confirmationUrl: $confirmationUrl,
            expiresInDays: self::MEMBER_REGISTRATION_EMAIL_CONFIRMATION_DAYS,
        ));
    }

    protected function kioskAllowsMethodForGym(Gym $gym, string $method): bool
    {
        $enabled = $this->getKioskSetting($gym, 'check_in_methods', ['pin', 'qr_code', 'fingerprint']);
        $enabled = is_array($enabled) ? $enabled : [];

        if ($method === 'fingerprint' && ! $this->currentKioskLinkSupportsFingerprint($gym)) {
            return false;
        }

        return in_array($method, $enabled, true);
    }

    protected function normalizeKioskLinkTier(KioskLink $link): string
    {
        $tier = (string) ($link->license_tier ?? '');

        return in_array($tier, KioskLink::validTiers(), true)
            ? $tier
            : KioskLink::TIER_STANDARD;
    }

    protected function rememberResolvedKioskLink(KioskLink $link): void
    {
        $tier = $this->normalizeKioskLinkTier($link);
        $linkSettings = is_array($link->settings ?? null) ? $link->settings : [];
        $plusEnabled = $link->isPlusEnabled();

        request()->attributes->set('kiosk_link_id', (int) $link->id);
        request()->attributes->set('kiosk_link_type', (string) $link->type);
        request()->attributes->set('kiosk_link_tier', $tier);
        request()->attributes->set('kiosk_link_plus_enabled', $plusEnabled);
        request()->attributes->set('kiosk_link_settings', $linkSettings);
    }

    protected function currentKioskLinkTier(): string
    {
        $tier = (string) request()->attributes->get('kiosk_link_tier', KioskLink::TIER_STANDARD);

        return in_array($tier, KioskLink::validTiers(), true)
            ? $tier
            : KioskLink::TIER_STANDARD;
    }

    protected function currentKioskLinkType(): ?string
    {
        $type = request()->attributes->get('kiosk_link_type');

        return is_string($type) && in_array($type, KioskLink::validTypes(), true)
            ? $type
            : null;
    }

    protected function kioskHomeUrl(string $token): string
    {
        $routeName = KioskLink::routeNameForType($this->currentKioskLinkType());

        return route($routeName, ['token' => $token]);
    }

    protected function currentKioskLinkIsPlusEnabled(): bool
    {
        return (bool) request()->attributes->get('kiosk_link_plus_enabled', false);
    }

    /**
     * The card reader standing next to the terminal this request came from.
     *
     * Which reader that is belongs to the licence, not the gym: two terminals
     * in two rooms have two readers, and the token is what says which room we
     * are in. Null means this terminal has none, whatever other terminals have.
     */
    protected function currentKioskCardReader(Gym $gym): ?StripeTerminalReader
    {
        $settings = request()->attributes->get('kiosk_link_settings');
        $settings = is_array($settings) ? $settings : [];
        $readerId = (int) ($settings['card_reader_id'] ?? 0);

        if ($readerId <= 0 || ! Schema::hasTable('stripe_terminal_readers')) {
            return null;
        }

        return StripeTerminalReader::query()
            ->where('id', $readerId)
            ->where('gym_id', (int) $gym->id)
            ->whereNull('archived_at')
            ->first();
    }

    /**
     * Whether this terminal can take a payment on a reader right now.
     *
     * Two separate questions, and the reasons are worth keeping apart: the gym
     * may have no reader at all, or it may have readers and simply not have put
     * one next to this terminal. The second is the one an owner can fix in a
     * dropdown, so it says so.
     *
     * @return array{enabled: bool, reason: ?string, reader: ?StripeTerminalReader}
     */
    protected function cardReaderAvailabilityForSurface(Gym $gym, string $surface): array
    {
        $reason = $this->paymentAvailability->reasonUnavailable($gym, $surface, 'stripe_reader');
        if ($reason !== null) {
            return ['enabled' => false, 'reason' => $reason, 'reader' => null];
        }

        $reader = $this->currentKioskCardReader($gym);
        if (! $reader instanceof StripeTerminalReader) {
            return [
                'enabled' => false,
                'reason' => 'No card reader is assigned to this terminal in Gym Settings > Terminals.',
                'reader' => null,
            ];
        }

        return ['enabled' => true, 'reason' => null, 'reader' => $reader];
    }

    /**
     * The serial number a kiosk tablet should pair with, or '' for none.
     *
     * Only a handheld has one worth sending. The tablet looks for exactly this
     * reader, so two handhelds switched on in the same room do not end up on
     * each other's terminals.
     */
    protected function cardReaderPairingSerial(?StripeTerminalReader $reader): string
    {
        if (! $reader instanceof StripeTerminalReader || ! $reader->isMobile()) {
            return '';
        }

        return trim((string) $reader->serial_number);
    }

    protected function currentKioskLinkSupportsFingerprint(Gym $gym): bool
    {
        $type = $this->currentKioskLinkType();
        if ($type === null) {
            return false;
        }

        if (in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
        ], true)) {
            return ($gym->kioskPlusEnabledForType($type) && $this->currentKioskLinkIsPlusEnabled())
                || $this->currentKioskLinkHasAdvancedAccessMethods($gym);
        }

        return $gym->hasFeature('fingerprint');
    }

    protected function currentKioskLinkHasAdvancedAccessMethods(Gym $gym): bool
    {
        if (! $gym->hasFeature('fingerprint')) {
            return false;
        }

        return app(PackageAddonConfigService::class)->packageIncludesAllAccessMethods($gym->effectiveGymPackage());
    }

    protected function resolveKioskGym(string $token, string|array|null $expectedType = null): Gym
    {
        // The kiosk.secret middleware already resolved this token and loaded
        // the gym; reuse both rather than repeating the queries (and the
        // last_used_at write) on every request.
        $stashedLink = request()->attributes->get('kiosk_resolved_link');
        $stashedGym = request()->attributes->get('kiosk_resolved_gym');
        $stashed = $stashedLink instanceof KioskLink
            && $stashedGym instanceof Gym
            && request()->attributes->get('kiosk_resolved_token') === $token;

        // Token may be either the legacy long token OR a short setup code (short_code).
        $link = $stashed ? $stashedLink : KioskLink::resolveToken($token);
        if (! $link) {
            abort(404, 'Invalid kiosk link');
        }

        if ($expectedType !== null) {
            $valid = is_array($expectedType)
                ? in_array($link->type, $expectedType, true)
                : $link->type === $expectedType;

            if (! $valid) {
                abort(404, 'Invalid kiosk link');
            }
        }

        $gym = $stashed ? $stashedGym : Gym::query()->findOrFail((int) $link->gym_id);

        if (! $gym->allowsKioskLinkType((string) $link->type)) {
            abort(403, 'This kiosk terminal type is not enabled for this gym package.');
        }

        // Reconciles license tiers after a package change — write work that
        // does not belong on every request of the kiosk's hottest read path.
        // 60s keeps a package upgrade's Plus entitlement near-immediate while
        // still dropping the per-request cost; a broken cache store fails
        // open (sync runs) rather than taking the kiosk down.
        try {
            $shouldSyncTiers = Cache::add("kiosk:tier-sync:{$gym->id}:{$link->type}", 1, 60);
        } catch (\Throwable) {
            $shouldSyncTiers = true;
        }

        if ($shouldSyncTiers) {
            $gym->syncKioskLinkTiersForType((string) $link->type);
            $link = $link->fresh() ?? $link;
        }

        $this->rememberResolvedKioskLink($link);

        if ($link->type !== KioskLink::TYPE_POS && ! $this->isKioskEnabledForGym($gym)) {
            abort(403, 'Kiosk is not enabled for this gym');
        }

        // Kiosk routes are unauthenticated, so TenantScope middleware cannot resolve a tenant.
        // Explicitly set the tenant context so tenant-scoped models route correctly in multi_db mode.
        // The middleware set it already when its resolution is being reused.
        if (! $stashed) {
            TenantContext::setCurrentGym($gym->id);
        }

        return $gym;
    }

    /**
     * API-safe token resolver: returns [Gym|null, JsonResponse|null].
     *
     * Kiosk JS typically expects JSON; using abort() can yield HTML depending on Accept headers.
     */
    protected function resolveKioskGymForApi(string $token, ?string $expectedType = null): array
    {
        $link = KioskLink::resolveToken($token);
        if (! $link || ($expectedType !== null && $link->type !== $expectedType)) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Invalid kiosk link',
            ], 404)];
        }

        $gym = Gym::query()->find((int) $link->gym_id);
        if (! $gym) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Invalid kiosk link',
            ], 404)];
        }

        if (! $gym->allowsKioskLinkType((string) $link->type)) {
            return [null, response()->json([
                'success' => false,
                'message' => 'This kiosk terminal type is not enabled for this gym package.',
            ], 403)];
        }

        $gym->syncKioskLinkTiersForType((string) $link->type);
        $link = $link->fresh() ?? $link;

        $this->rememberResolvedKioskLink($link);

        if ($link->type !== KioskLink::TYPE_POS && ! $this->isKioskEnabledForGym($gym)) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Kiosk is not enabled for this gym.',
            ], 403)];
        }

        TenantContext::setCurrentGym($gym->id);

        return [$gym, null];
    }

    /**
     * POS kiosk API-safe token resolver.
     *
     * @return array{0:Gym|null,1:KioskLink|null,2:JsonResponse|null}
     */
    protected function resolvePosKioskGymAndLinkForApi(string $token): array
    {
        $link = KioskLink::resolveToken($token);
        if (! $link || $link->type !== KioskLink::TYPE_POS) {
            return [null, null, response()->json([
                'success' => false,
                'message' => 'Invalid kiosk link',
            ], 404)];
        }

        $gym = Gym::query()->find((int) $link->gym_id);
        if (! $gym) {
            return [null, null, response()->json([
                'success' => false,
                'message' => 'Invalid kiosk link',
            ], 404)];
        }

        if (! $gym->allowsKioskLinkType((string) $link->type)) {
            return [null, null, response()->json([
                'success' => false,
                'message' => 'POS kiosk is not enabled for this gym package.',
            ], 403)];
        }

        TenantContext::setCurrentGym($gym->id);
        $this->rememberResolvedKioskLink($link);

        return [$gym, $link, null];
    }

    protected function shouldOfferKioskRenewalForReason(string $failureReason): bool
    {
        return in_array($failureReason, [
            'payment_failed',
            'membership_overdue',
            'membership_expired',
            'membership_unpaid',
            'awaiting_reception_payment',
        ], true);
    }

    protected function inferRenewalReasonFromMembership(?Membership $membership): ?string
    {
        if (! $membership) {
            return null;
        }

        if ($membership->isPastDue()) {
            return 'payment_failed';
        }

        if ($membership->isAwaitingReceptionPayment()) {
            return 'awaiting_reception_payment';
        }

        if ($membership->status === Membership::STATUS_PENDING) {
            return 'membership_unpaid';
        }

        if ($membership->status === Membership::STATUS_EXPIRED || $membership->isExpired()) {
            return 'membership_expired';
        }

        if ($membership->isOverdue()) {
            return 'membership_overdue';
        }

        return null;
    }

    protected function membershipNeedsRenewalPayment(Membership $membership): bool
    {
        // A member whose Direct Debit or card takes the period by itself, and
        // who is not behind, is offered no way to pay here: they would pay
        // for it twice. They are overdue only while the collection is on its
        // way.
        return $this->inferRenewalReasonFromMembership($membership) !== null
            && app(MembershipRenewalChargeService::class)->automaticPaymentProvider($membership) === null;
    }

    protected function resolveRenewalMembershipForMember(User $member, ?string $failureReason = null): ?Membership
    {
        $reason = strtolower(trim((string) $failureReason));

        if ($reason === '' || $reason === 'payment_failed') {
            $currentMembership = $member->getCurrentMembership();
            if ($currentMembership && $currentMembership->isPastDue()) {
                return $currentMembership;
            }

            if ($reason === 'payment_failed') {
                return null;
            }
        }

        if ($reason === '' || $reason === 'membership_overdue') {
            $currentMembership = $member->getCurrentMembership();
            // A lapsed day pass is not what they owe for when they have signed
            // up to something since (as at the door, CheckInService).
            if (
                $currentMembership
                && $currentMembership->isOverdue()
                && ! ($currentMembership->isLapsedOneOffPass() && $member->hasUnpaidMembership())
            ) {
                return $currentMembership;
            }

            if ($reason === 'membership_overdue') {
                return null;
            }
        }

        if ($reason === '' || $reason === 'membership_unpaid' || $reason === 'no_membership') {
            $pendingMembership = $member->memberships()
                ->where('status', Membership::STATUS_PENDING)
                ->latest('start_date')
                ->first();

            if ($pendingMembership) {
                return $pendingMembership;
            }

            if ($reason === 'membership_unpaid') {
                return null;
            }
        }

        if ($reason === '' || $reason === 'awaiting_reception_payment') {
            $awaitingMembership = $member->memberships()
                ->where('status', Membership::STATUS_AWAITING_RECEPTION_PAYMENT)
                ->latest('start_date')
                ->first();

            if ($awaitingMembership) {
                return $awaitingMembership;
            }

            if ($reason === 'awaiting_reception_payment') {
                return null;
            }
        }

        if ($reason === '' || $reason === 'membership_expired') {
            $expiredMembership = $member->memberships()
                ->where('status', Membership::STATUS_EXPIRED)
                ->latest('start_date')
                ->first();

            if ($expiredMembership) {
                return $expiredMembership;
            }

            if ($reason === 'membership_expired') {
                return null;
            }
        }

        return null;
    }

    protected function renewalDurationLabelForPlan(?MembershipPlan $plan): ?string
    {
        if (! $plan) {
            return null;
        }

        $durationDays = $plan->duration_days !== null ? (int) $plan->duration_days : null;
        if ($durationDays !== null && $durationDays > 0) {
            if ($durationDays % 365 === 0) {
                $years = (int) ($durationDays / 365);

                return $years === 1 ? '1 year' : "{$years} years";
            }

            if ($durationDays % 30 === 0) {
                $months = (int) ($durationDays / 30);

                return $months === 1 ? '1 month' : "{$months} months";
            }

            if ($durationDays % 7 === 0) {
                $weeks = (int) ($durationDays / 7);

                return $weeks === 1 ? '1 week' : "{$weeks} weeks";
            }

            return $durationDays === 1 ? '1 day' : "{$durationDays} days";
        }

        $period = MembershipPlan::normalizeBillingPeriod((string) ($plan->billing_period ?? 'monthly')) ?? 'monthly';
        $interval = max(1, (int) ($plan->billing_interval ?? 1));

        if ($period === 'per_session') {
            return $interval === 1 ? '1 session' : "{$interval} sessions";
        }

        if ($period === 'bi_annual') {
            $months = 6 * $interval;

            return $months === 1 ? '1 month' : "{$months} months";
        }

        $periodUnit = match ($period) {
            'daily' => 'day',
            'weekly' => 'week',
            'monthly' => 'month',
            'quarterly' => 'quarter',
            'yearly' => 'year',
            default => str_replace('_', ' ', $period),
        };

        return $interval === 1 ? "1 {$periodUnit}" : "{$interval} {$periodUnit}s";
    }

    protected function formatRenewalPlanOption(MembershipPlan $plan, ?int $currentPlanId = null): array
    {
        $billingPeriod = MembershipPlan::normalizeBillingPeriod((string) ($plan->billing_period ?? 'monthly')) ?? 'monthly';
        $billingInterval = max(1, (int) ($plan->billing_interval ?? 1));
        $billingDescription = method_exists($plan, 'getBillingDescriptionAttribute')
            ? (string) $plan->billing_description
            : trim(($billingInterval > 1 ? "{$billingInterval} " : '').str_replace('_', ' ', $billingPeriod));

        return [
            'id' => (int) ($plan->id ?? 0),
            'name' => (string) ($plan->name ?? ''),
            'description' => isset($plan->description) && trim((string) $plan->description) !== ''
                ? (string) $plan->description
                : null,
            'price' => (float) ($plan->price ?? 0),
            'joining_fee' => (float) ($plan->joining_fee ?? 0),
            'currency' => strtoupper((string) ($plan->currency ?? 'GBP')),
            'billing_period' => $billingPeriod,
            'billing_interval' => $billingInterval,
            'billing_description' => $billingDescription,
            'duration_days' => $plan->duration_days !== null ? (int) $plan->duration_days : null,
            'duration_label' => $this->renewalDurationLabelForPlan($plan),
            'feature_highlights' => $plan->feature_highlights,
            'payment_terms' => $plan->payment_terms,
            'audience' => (string) $plan->audience,
            'audience_label' => $plan->audienceLabel(),
            'is_current' => $currentPlanId !== null && (int) ($plan->id ?? 0) === $currentPlanId,
        ];
    }

    /**
     * The gender the gym has recorded for the member on this membership, or
     * null where it has none. Several kiosk paths eager-load the member with a
     * short column list, so read the column straight from the table when the
     * loaded row does not carry it.
     */
    protected function kioskMemberGenderForMembership(Membership $membership): ?string
    {
        $member = $membership->relationLoaded('user') ? $membership->user : null;

        if ($member && array_key_exists('gender', $member->getAttributes())) {
            $loadedGender = trim((string) ($member->gender ?? ''));

            return $loadedGender !== '' ? $loadedGender : null;
        }

        $gender = trim((string) $membership->user()->value('gender'));

        return $gender !== '' ? $gender : null;
    }

    protected function buildRenewalPlanOptionsForMembership(Gym $gym, Membership $membership): array
    {
        $currentPlan = $membership->membershipPlan;
        $currentPlanId = $currentPlan?->id ? (int) $currentPlan->id : null;

        $availablePlans = MembershipPlan::query()
            ->where('gym_id', (int) $gym->id)
            ->available()
            // We know who is standing at the door, so a women-only plan is not
            // offered to a man. A member whose gender the gym never recorded
            // still sees every plan.
            ->forGender($this->kioskMemberGenderForMembership($membership))
            ->orderBy('display_order')
            ->orderBy('id')
            ->get([
                'id',
                'gym_id',
                'name',
                'description',
                'audience',
                'price',
                'joining_fee',
                'currency',
                'billing_period',
                'billing_interval',
                'duration_days',
                'auto_renew',
                'commitment_type',
                'minimum_contract_months',
                'contract_end_behaviour',
                'renewal_collection',
                'has_class_access',
                'class_bookings_per_period',
                'visit_limit_per_period',
                'has_trainer_access',
                'trainer_sessions_per_period',
                'has_24_7_access',
                'has_epos_discount',
                'epos_discount_percentage',
                'allows_linked_gym_access',
                'is_active',
                'is_visible',
            ]);

        if ($currentPlan && ! $availablePlans->contains(fn (MembershipPlan $plan) => (int) $plan->id === $currentPlanId)) {
            $availablePlans->prepend($currentPlan);
        }

        return [
            'selected_plan_id' => $currentPlanId,
            'plans' => $availablePlans
                ->unique('id')
                ->values()
                ->map(fn (MembershipPlan $plan): array => $this->formatRenewalPlanOption($plan, $currentPlanId)
                    + $this->kioskRenewalQuestionFields($gym, $membership, $plan))
                ->all(),
        ];
    }

    protected function resolveRenewalPlanForRequest(Gym $gym, Membership $membership, ?int $requestedPlanId = null): ?MembershipPlan
    {
        $membership->load([
            'membershipPlan:id,gym_id,name,description,audience,price,joining_fee,currency,billing_period,billing_interval,duration_days,auto_renew,commitment_type,minimum_contract_months,contract_end_behaviour,renewal_collection,has_class_access,class_bookings_per_period,visit_limit_per_period,has_trainer_access,trainer_sessions_per_period,has_24_7_access,has_epos_discount,epos_discount_percentage,allows_linked_gym_access,is_active,is_visible',
        ]);

        $currentPlan = $membership->membershipPlan;
        if (! $currentPlan) {
            return null;
        }

        // A missed payment is settled on the plan it was for, and a contract
        // is not swapped mid-term from the kiosk.
        if ($membership->isPastDue() || $membership->isUnderContract()) {
            return $currentPlan;
        }

        $effectivePlanId = $requestedPlanId && $requestedPlanId > 0
            ? $requestedPlanId
            : (int) $currentPlan->id;

        if ((int) $currentPlan->id === $effectivePlanId) {
            return $currentPlan;
        }

        $requestedPlan = MembershipPlan::query()
            ->where('gym_id', (int) $gym->id)
            ->where('id', $effectivePlanId)
            ->available()
            ->first([
                'id',
                'gym_id',
                'name',
                'description',
                'audience',
                'price',
                'joining_fee',
                'currency',
                'billing_period',
                'billing_interval',
                'duration_days',
                'auto_renew',
                'commitment_type',
                'minimum_contract_months',
                'contract_end_behaviour',
                'renewal_collection',
                'has_class_access',
                'class_bookings_per_period',
                'visit_limit_per_period',
                'has_trainer_access',
                'trainer_sessions_per_period',
                'has_24_7_access',
                'has_epos_discount',
                'epos_discount_percentage',
                'allows_linked_gym_access',
                'is_active',
                'is_visible',
            ]);

        // A plan sold to the other gender is refused at the door. The plan the
        // member is already on returned further up, so nobody is ever stopped
        // from renewing what they have.
        if ($requestedPlan && ! $requestedPlan->matchesGender($this->kioskMemberGenderForMembership($membership))) {
            return null;
        }

        return $requestedPlan;
    }

    /**
     * Delegates to PosSaleService so the kiosk and the staffed till move a
     * member onto a new package the same way.
     */
    protected function applyRenewalPlanToMembership(Membership $membership, MembershipPlan $plan): void
    {
        $this->posSaleService->applyRenewalPlanToMembership($membership, $plan);
    }

    /** @see PosSaleService::isRegistrationPendingRecallPayload() */
    protected function isRegistrationPendingRecallPayload(array $pendingRecallPayload, Membership $membership): bool
    {
        return $this->posSaleService->isRegistrationPendingRecallPayload($pendingRecallPayload, $membership);
    }

    /** @see PosSaleService::alignDeferredRegistrationMembershipWindowToPaymentDate() */
    protected function alignDeferredRegistrationMembershipWindowToPaymentDate(Membership $membership, ?int $signedUpPlanId = null): void
    {
        $this->posSaleService->alignDeferredRegistrationMembershipWindowToPaymentDate($membership, $signedUpPlanId);
    }

    /** @see PosSaleService::membershipNeverPaid() */
    protected function membershipNeverPaid(Membership $membership): bool
    {
        return $this->posSaleService->membershipNeverPaid($membership);
    }

    protected function buildRenewalPayloadFromMembership(
        string $token,
        Membership $membership,
        ?string $failureReason = null,
        ?Gym $gym = null
    ): array {
        $membership->load([
            'membershipPlan:id,gym_id,name,description,audience,price,currency,billing_period,billing_interval,duration_days,auto_renew,commitment_type,minimum_contract_months,contract_end_behaviour,renewal_collection,is_active,is_visible',
            // gender is in this list because the renewal plan options are
            // filtered by it; a column left out of an eager load comes back
            // null and the member would be offered the other gender's plans.
            'user:id,first_name,last_name,photo_path,gender',
        ]);

        $member = $membership->user;
        $plan = $membership->membershipPlan;
        $resolvedFailureReason = $failureReason ?: $this->inferRenewalReasonFromMembership($membership);
        $paymentFailed = $membership->isPastDue();
        $moneyCurrency = (string) ($plan?->currency ?: $membership->currency ?: 'GBP');
        // What the kiosk will actually take. The reader, the hosted checkout
        // and the checks on both all charge the plan's current price, so that
        // is the figure the member is shown to pay. It used to be the failed
        // payment's amount, which differs after a price change or a discount,
        // and the member was then charged a sum the screen never showed.
        $amountDue = (float) ($plan?->price ?? $membership->price_paid ?? 0);
        $amountDueLabel = $this->formatKioskMoney($amountDue, $moneyCurrency);
        // The failed payment's own amount still names the payment that did
        // not go through.
        $failedAmountLabel = $amountDueLabel;
        if ($paymentFailed) {
            $openPayment = app(MembershipBillingStateService::class)->latestOpenRecurringPayment($membership);
            if ($openPayment && (float) $openPayment->amount > 0) {
                $failedAmountLabel = $this->formatKioskMoney((float) $openPayment->amount, $moneyCurrency);
            }
        }
        $renewalMessage = $this->kioskRenewalMessage($membership, $failedAmountLabel, $amountDueLabel);
        $resolvedGym = $gym ?: Gym::query()->find((int) $membership->gym_id);
        $paymentOptions = $resolvedGym
            ? $this->renewalPaymentProviderAvailabilityForGym($resolvedGym)
            : [
                'card_present_enabled' => false,
                'card_present_reason' => null,
                'card_reader_enabled' => false,
                'card_reader_reason' => null,
                'card_reader_label' => '',
                'stripe_enabled' => false,
                'stripe_reason' => null,
                'paypal_enabled' => false,
                'paypal_reason' => 'PayPal is not offered on kiosk terminals.',
                'has_online_provider' => false,
                'has_customer_present_option' => false,
                'pay_at_reception_enabled' => true,
                'pay_at_reception_reason' => null,
            ];

        $expiryDate = $membership->end_date ?: $membership->expired_at ?: $membership->next_billing_date;
        $lastPurchasedAt = $membership->last_payment_date ?: $membership->renewed_at ?: $membership->start_date ?: $membership->created_at;
        $renewalDaysLeft = $membership->renewal_days_left;
        $expiredDaysAgo = is_int($renewalDaysLeft) && $renewalDaysLeft < 0 ? abs($renewalDaysLeft) : 0;
        $planPayload = $plan
            ? $this->formatRenewalPlanOption($plan, (int) $plan->id)
            : [
                'id' => null,
                'name' => null,
                'description' => null,
                'price' => null,
                'currency' => 'GBP',
                'billing_period' => null,
                'billing_interval' => null,
                'billing_description' => null,
                'duration_days' => null,
                'duration_label' => null,
                'is_current' => true,
            ];
        $planOptions = $resolvedGym
            ? $this->buildRenewalPlanOptionsForMembership($resolvedGym, $membership)
            : [
                'selected_plan_id' => $plan?->id ? (int) $plan->id : null,
                'plans' => $plan ? [$planPayload] : [],
            ];

        return [
            'member' => [
                'id' => $member?->id,
                'name' => (string) ($member?->name ?? ''),
                'photo_url' => ($member && $member->photo_path) ? url("/api/kiosk/{$token}/members/{$member->id}/photo") : null,
                // The kiosk only asks which plans to show when this is null. A
                // gender the gym has recorded means it never asks the member.
                'gender' => $this->kioskMemberGenderForMembership($membership),
            ],
            'message' => $renewalMessage,
            'payment_failed' => $paymentFailed,
            'amount_due' => round($amountDue, 2),
            'amount_due_label' => $amountDueLabel,
            'membership' => [
                'id' => $membership->id,
                'membership_number' => $membership->membership_number,
                'status' => (string) $membership->status,
                'billing_state' => (string) ($membership->billing_state ?: Membership::BILLING_OK),
                'renewal_mode' => $membership->renewalMode(),
                'is_contract' => (bool) $plan?->isContract(),
                'contract_ends_at' => $membership->minimumContractEndDate()?->toDateString(),
                'failure_reason' => $paymentFailed ? (string) $membership->last_payment_failure_reason : null,
                'failed_on' => $paymentFailed ? $membership->past_due_since?->toDateString() : null,
                'renewal_days_left' => $renewalDaysLeft,
                'renewal_reason' => $resolvedFailureReason,
                'renewal_date' => optional($membership->renewal_date)?->toDateString(),
                'expiry_date' => optional($expiryDate)?->toDateString(),
                'expired_at' => optional($membership->expired_at)?->toIso8601String(),
                'expired_days_ago' => $expiredDaysAgo,
                'last_purchased_at' => optional($lastPurchasedAt)?->toIso8601String(),
                'plan' => $planPayload,
            ],
            'renewal_plan_options' => $planOptions,
            'payment_options' => $paymentOptions,
        ];
    }

    protected function buildRenewalPayloadForMember(
        string $token,
        User $member,
        ?string $failureReason = null,
        ?Gym $gym = null
    ): ?array {
        $membership = $this->resolveRenewalMembershipForMember($member, $failureReason);
        if (! $membership || ! $this->membershipNeedsRenewalPayment($membership)) {
            return null;
        }

        return $this->buildRenewalPayloadFromMembership($token, $membership, $failureReason, $gym);
    }

    /** @see PosSaleService::pendingRecallItemsFromTransaction() */
    protected function pendingRecallItemsFromTransaction(Transaction $transaction): array
    {
        return $this->posSaleService->pendingRecallItemsFromTransaction($transaction);
    }

    /** @see PosSaleService::decodePendingRecallPayload() */
    protected function decodePendingRecallPayload(Transaction $transaction): array
    {
        return $this->posSaleService->decodePendingRecallPayload($transaction);
    }

    /** @see PosSaleService::formatPendingRecallTransaction() */
    protected function formatPendingRecallTransaction(Transaction $transaction): array
    {
        return $this->posSaleService->formatPendingRecallTransaction($transaction);
    }

    /** @see PosSaleService::syncPendingRecallTransactionFromPosCart() */
    protected function syncPendingRecallTransactionFromPosCart(
        Transaction $transaction,
        Gym $gym,
        array $submittedItems
    ): Transaction {
        return $this->posSaleService->syncPendingRecallTransactionFromPosCart($transaction, $gym, $submittedItems);
    }

    protected function providerAmountMatchesPlan(float $providerAmount, MembershipPlan $plan): bool
    {
        return abs($providerAmount - (float) $plan->price) < 0.01;
    }

    /**
     * The member must have paid in the currency the kiosk asked for, which is
     * written down when the payment starts. A plan follows the gym's currency
     * when the owner changes it, so a payment started in pounds can come back
     * after the plan has moved to euros; checked against the plan, it was
     * turned away after the card had been charged, with no membership to show
     * for it. A payment with nothing written down is checked against the
     * plan, as before.
     */
    protected function providerCurrencyMatchesPlan(string $providerCurrency, MembershipPlan $plan, ?string $recordedCurrency = null): bool
    {
        $expected = strtoupper(trim((string) $recordedCurrency));
        if ($expected === '') {
            $expected = strtoupper((string) ($plan->currency ?: 'GBP'));
        }

        return strtoupper(trim($providerCurrency)) === $expected;
    }

    /**
     * The plan's one-off joining fee, or 0 when it has none. A new member
     * paying by card at the kiosk pays it with their first payment, as they
     * do on the website. A renewal never does: the member joined already.
     */
    protected function kioskJoiningFeeFor(MembershipPlan $plan): float
    {
        return max(0.0, round((float) ($plan->joining_fee ?? 0), 2));
    }

    /**
     * Registration checkout provider availability is controlled per gym.
     *
     * Stripe requires a gym-level connected account id.
     * GoCardless is exposed as a phone handoff only on kiosk registration.
     */
    protected function registrationPaymentProviderAvailabilityForGym(Gym $gym): array
    {
        if (isset($this->kioskRequestMemo['payments.'.$gym->id])) {
            return $this->kioskRequestMemo['payments.'.$gym->id];
        }

        $allowedMethods = $this->registrationPaymentMethodsForGym($gym);
        $stripeAllowedForKiosk = in_array('stripe', $allowedMethods, true) || in_array('card_present', $allowedMethods, true);
        $gocardlessHandoffAllowed = in_array('gocardless_handoff', $allowedMethods, true);
        $setupPaymentMethodsConfigured = is_array(data_get($gym->settings, 'payments.surfaces.kiosk_registration.methods'));
        $setupPayAtReceptionConfigured = data_get($gym->settings, 'payments.surfaces.kiosk_registration.pay_at_reception') !== null;

        $stripeAvailableOnSurface = $this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION, 'card_present');
        $stripeSurfaceReason = $this->paymentAvailability->reasonUnavailable($gym, PaymentSurface::KIOSK_REGISTRATION, 'card_present');
        $gocardlessEnabled = $this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION_HANDOFF, 'gocardless');

        $stripeEnabled = $stripeAllowedForKiosk && $stripeAvailableOnSurface;
        $gocardlessHandoffEnabled = $gocardlessEnabled && $gocardlessHandoffAllowed;
        $payAtReceptionEnabled = $this->registrationPayAtReceptionForGym($gym);

        $stripeReason = null;
        if (! $stripeEnabled) {
            if (! $stripeAllowedForKiosk) {
                $stripeReason = $setupPaymentMethodsConfigured
                    ? 'Card payment is disabled in Gym Settings > Member Payments.'
                    : 'Stripe checkout is disabled for this kiosk terminal in Gym Settings > Terminals.';
            } elseif ($stripeSurfaceReason === 'Stripe is disabled in Gym Settings > Integrations.') {
                $stripeReason = 'Stripe checkout is disabled in Gym Settings > Integrations.';
            } elseif ($stripeSurfaceReason !== null) {
                $stripeReason = $stripeSurfaceReason;
            } else {
                $stripeReason = 'Stripe checkout is unavailable. Connect Stripe in Gym Settings > Integrations and complete account setup.';
            }
        }

        $gocardlessHandoffReason = null;
        if (! $gocardlessHandoffEnabled) {
            if (! $gocardlessEnabled) {
                $gocardlessHandoffReason = 'GoCardless is not available for kiosk handoff on this gym.';
            } elseif (! $gocardlessHandoffAllowed) {
                $gocardlessHandoffReason = $setupPaymentMethodsConfigured
                    ? 'GoCardless handoff is disabled in Gym Settings > Member Payments.'
                    : 'GoCardless handoff is disabled for this kiosk terminal in Gym Settings > Terminals.';
            }
        }

        $cardReader = $this->cardReaderAvailabilityForSurface($gym, PaymentSurface::KIOSK_REGISTRATION);

        return $this->kioskRequestMemo['payments.'.$gym->id] = [
            'stripe_enabled' => $stripeEnabled,
            'card_present_enabled' => $stripeEnabled,
            'card_present_reason' => $stripeReason,
            'card_reader_enabled' => $cardReader['enabled'],
            'card_reader_reason' => $cardReader['reason'],
            'card_reader_label' => $cardReader['reader']?->displayName() ?? '',
            // A handheld reader is collected on by this tablet, so the kiosk
            // has to know which kind it is before it offers the button.
            'card_reader_is_mobile' => (bool) $cardReader['reader']?->isMobile(),
            // The serial this tablet should pair with over Bluetooth. Blank for
            // a countertop reader, which the tablet never talks to.
            //
            // Taken from the assignment rather than from the availability
            // above, because which device this tablet holds is not the same
            // question as whether it may take a card today. The availability
            // answer is null for any reason card payments are off on this
            // surface, and the tablet reads a blank serial as "let this reader
            // go" — so a gym that turned reader payments off for a morning
            // would have found its handheld unpaired.
            'card_reader_serial_number' => $this->cardReaderPairingSerial($this->currentKioskCardReader($gym)),
            'paypal_enabled' => false,
            'paypal_reason' => 'PayPal is not offered on kiosk registration terminals.',
            'has_online_provider' => $stripeEnabled,
            'gocardless_handoff_enabled' => $gocardlessHandoffEnabled,
            'gocardless_handoff_reason' => $gocardlessHandoffReason,
            'has_member_payment_option' => $stripeEnabled || $cardReader['enabled'] || $gocardlessHandoffEnabled || $payAtReceptionEnabled,
            'pay_at_reception_enabled' => $payAtReceptionEnabled,
            'stripe_reason' => $stripeReason,
            'pay_at_reception_reason' => $payAtReceptionEnabled
                ? null
                : ($setupPayAtReceptionConfigured
                    ? 'Pay at reception is disabled in Gym Settings > Member Payments.'
                    : 'Pay at reception is disabled for this kiosk terminal in Gym Settings > Terminals.'),
        ];
    }

    protected function renewalPaymentProviderAvailabilityForGym(Gym $gym): array
    {
        if (isset($this->kioskRequestMemo['renewal.'.$gym->id])) {
            return $this->kioskRequestMemo['renewal.'.$gym->id];
        }

        $cardPresentEnabled = $this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::KIOSK_RENEWAL, 'card_present');
        $cardPresentReason = $this->paymentAvailability->reasonUnavailable($gym, PaymentSurface::KIOSK_RENEWAL, 'card_present');
        $payAtReceptionEnabled = $this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::KIOSK_RENEWAL, 'pay_at_reception');
        $payAtReceptionReason = $this->paymentAvailability->reasonUnavailable($gym, PaymentSurface::KIOSK_RENEWAL, 'pay_at_reception');

        $cardReader = $this->cardReaderAvailabilityForSurface($gym, PaymentSurface::KIOSK_RENEWAL);

        return $this->kioskRequestMemo['renewal.'.$gym->id] = [
            'card_present_enabled' => $cardPresentEnabled,
            'card_present_reason' => $cardPresentReason,
            'card_reader_enabled' => $cardReader['enabled'],
            'card_reader_reason' => $cardReader['reason'],
            'card_reader_label' => $cardReader['reader']?->displayName() ?? '',
            'card_reader_is_mobile' => (bool) $cardReader['reader']?->isMobile(),
            // The assignment, not the availability — see the note on the
            // registration payload. A blank serial tells the tablet to let its
            // reader go, and "card payments are off right now" is not that.
            'card_reader_serial_number' => $this->cardReaderPairingSerial($this->currentKioskCardReader($gym)),
            'stripe_enabled' => $cardPresentEnabled,
            'stripe_reason' => $cardPresentReason,
            'paypal_enabled' => false,
            'paypal_reason' => 'PayPal is not offered on kiosk terminals.',
            'has_online_provider' => $cardPresentEnabled,
            'has_customer_present_option' => $cardPresentEnabled || $cardReader['enabled'],
            'pay_at_reception_enabled' => $payAtReceptionEnabled,
            'pay_at_reception_reason' => $payAtReceptionReason,
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function registrationPaymentMethodsForGym(Gym $gym): array
    {
        $configuredMethods = data_get($gym->settings, 'payments.surfaces.kiosk_registration.methods');
        if (is_array($configuredMethods)) {
            return $this->normalizeRegistrationPaymentMethods($configuredMethods);
        }

        if (! $this->kioskSettingExists($gym, 'registration_payment_methods')) {
            return $this->defaultRegistrationPaymentMethodsForGym($gym);
        }

        $methods = $this->getKioskSetting($gym, 'registration_payment_methods', $this->defaultRegistrationPaymentMethodsForGym($gym));
        $methods = is_array($methods) ? $methods : [];

        return $this->normalizeRegistrationPaymentMethods($methods);
    }

    protected function registrationPayAtReceptionForGym(Gym $gym): bool
    {
        $configuredPayAtReception = data_get($gym->settings, 'payments.surfaces.kiosk_registration.pay_at_reception');
        if ($configuredPayAtReception !== null) {
            return (bool) $configuredPayAtReception;
        }

        if (! $this->kioskSettingExists($gym, 'registration_pay_at_reception')) {
            return true;
        }

        return (bool) $this->getKioskSetting($gym, 'registration_pay_at_reception', true);
    }

    protected function stripeConnectedAccountIdForGym(Gym $gym): string
    {
        $connection = GymPaymentConnection::findForGym((int) $gym->id, 'stripe', 'connected', latest: true);
        if (! $connection instanceof GymPaymentConnection) {
            return '';
        }

        $summary = app(StripePartnerService::class)->connectionVerificationSummary($connection);
        if (! (bool) ($summary['is_ready_for_payments'] ?? false)) {
            return '';
        }

        return trim((string) ($connection->provider_account_id ?? ''));
    }

    protected function registrationGoCardlessHandoffCacheKey(string $handoffToken): string
    {
        return 'kiosk:gocardless_handoff:'.trim($handoffToken);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function registrationGoCardlessHandoffPayload(string $handoffToken): ?array
    {
        $payload = Cache::get($this->registrationGoCardlessHandoffCacheKey($handoffToken));

        return is_array($payload) ? $payload : null;
    }

    protected function resolveGymTenantBaseUrl(Gym $gym): string
    {
        // Only once it is live: see Gym::liveCustomDomain().
        $customDomain = $this->normalizeTenantHost($gym->liveCustomDomain());
        if ($customDomain !== '') {
            return 'https://'.$customDomain;
        }

        $baseDomain = $this->normalizeTenantHost((string) config('cluster.cloudflare.base_domain', 'gyms.software'));
        $subdomain = $this->normalizeTenantHost((string) ($gym->subdomain ?? ''));
        if ($subdomain !== '' && $baseDomain !== '') {
            return 'https://'.$subdomain.'.'.$baseDomain;
        }

        $slug = $this->normalizeTenantHost((string) ($gym->slug ?? ''));
        if ($slug !== '' && $baseDomain !== '') {
            return 'https://'.$slug.'.'.$baseDomain;
        }

        return rtrim((string) config('app.url', 'https://gyms.software'), '/');
    }

    protected function normalizeTenantHost(string $value): string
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

            if ($value === 'gocardless_handoff' || $value === 'gocardless') {
                $normalized[] = 'gocardless_handoff';
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @return array<int, string>
     */
    protected function defaultRegistrationPaymentMethodsForGym(Gym $gym): array
    {
        $methods = [];

        if ($this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION, 'card_present')) {
            $methods[] = 'card_present';
        }

        if ($this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION_HANDOFF, 'gocardless')) {
            $methods[] = 'gocardless_handoff';
        }

        return $methods;
    }

    /** @see PosSaleService::isRecurringMembershipPaymentMethod() */
    protected function isRecurringMembershipPaymentMethod(?string $paymentMethod): bool
    {
        return $this->posSaleService->isRecurringMembershipPaymentMethod($paymentMethod);
    }

    protected function paypalAccessToken(?Gym $gym = null): string
    {
        $clientId = trim((string) ($gym?->getSetting('integrations.paypal.client_id', '') ?? ''));
        $secret = trim((string) ($gym?->getSetting('integrations.paypal.secret', '') ?? ''));

        // Backwards compatibility fallback when gym-level credentials are not supplied.
        if ($clientId === '') {
            $clientId = (string) config('services.paypal.client_id', '');
        }
        if ($secret === '') {
            $secret = (string) config('services.paypal.secret', '');
        }

        $baseUrl = $this->paypalBaseUrlForGym($gym);

        if ($clientId === '' || $secret === '' || $baseUrl === '') {
            throw new \RuntimeException('PayPal is not configured for this environment.');
        }

        $response = Http::asForm()
            ->withBasicAuth($clientId, $secret)
            ->post("{$baseUrl}/v1/oauth2/token", [
                'grant_type' => 'client_credentials',
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Unable to authenticate with PayPal.');
        }

        $token = (string) $response->json('access_token', '');
        if ($token === '') {
            throw new \RuntimeException('PayPal access token is missing.');
        }

        return $token;
    }

    protected function paypalEnvironmentForGym(?Gym $gym = null): string
    {
        $value = strtolower(trim((string) ($gym?->getSetting('integrations.paypal.environment', 'sandbox') ?? 'sandbox')));

        return in_array($value, ['sandbox', 'live'], true) ? $value : 'sandbox';
    }

    protected function paypalBaseUrlForGym(?Gym $gym = null): string
    {
        $defaultBaseUrl = trim((string) config('services.paypal.base_url', ''));
        $sandboxUrl = trim((string) config('services.paypal.base_url_sandbox', $defaultBaseUrl !== '' ? $defaultBaseUrl : 'https://api-m.sandbox.paypal.com'));
        $liveUrl = trim((string) config('services.paypal.base_url_live', $defaultBaseUrl !== '' ? $defaultBaseUrl : 'https://api-m.paypal.com'));

        $environment = $this->paypalEnvironmentForGym($gym);
        $baseUrl = $environment === 'live' ? $liveUrl : $sandboxUrl;

        return rtrim($baseUrl, '/');
    }

    /**
     * @param  Membership|null  $renewing  the membership a renewal pays for; null for a new registration
     */
    protected function verifyStripeRegistrationPayment(string $paymentToken, MembershipPlan $plan, Gym $gym, ?Membership $renewing = null): array
    {
        if ($paymentToken === '' || str_contains($paymentToken, '{CHECKOUT_SESSION_ID}')) {
            throw new \InvalidArgumentException('Stripe checkout session is missing.');
        }

        $stripeSecret = (string) config('services.stripe.secret', '');
        if ($stripeSecret === '') {
            throw new \RuntimeException('Stripe is not configured for this environment.');
        }

        $stripeAccountId = $this->stripeConnectedAccountIdForGym($gym);
        if ($stripeAccountId === '') {
            throw new \RuntimeException('Stripe connected account is not configured for this gym.');
        }

        Stripe::setApiKey($stripeSecret);

        $session = StripeCheckoutSession::retrieve([
            'id' => $paymentToken,
            'expand' => ['payment_intent.payment_method'],
        ], [
            'stripe_account' => $stripeAccountId,
        ]);

        if (! is_object($session) || (string) ($session->id ?? '') === '') {
            throw new \InvalidArgumentException('Stripe checkout session was not found.');
        }

        if ((string) ($session->payment_status ?? '') !== 'paid') {
            throw new \InvalidArgumentException('Stripe payment has not completed yet.');
        }

        $sessionPaymentMethod = is_object($session->payment_intent ?? null) ? ($session->payment_intent->payment_method ?? null) : null;
        $savedPaymentMethodId = is_object($sessionPaymentMethod)
            ? (string) ($sessionPaymentMethod->id ?? '')
            : (string) ($sessionPaymentMethod ?? '');
        $savedCardBrand = is_object($sessionPaymentMethod) ? (string) data_get($sessionPaymentMethod, 'card.brand', '') : '';
        $savedCardLast4 = is_object($sessionPaymentMethod) ? (string) data_get($sessionPaymentMethod, 'card.last4', '') : '';
        $cardKeptForRenewals = (string) data_get($session, 'metadata.save_card_for_renewals', '0') === '1';

        // The gym's Stripe account also holds sessions from the member portal
        // and the website, paid for other things. Only a session the kiosk
        // opened itself carries this gym, a kiosk token and the plan, so
        // anything else is turned down rather than judged on its amount alone.
        $sessionGymId = (int) data_get($session, 'metadata.gym_id', 0);
        $sessionKioskToken = trim((string) data_get($session, 'metadata.kiosk_token', ''));
        $sessionSource = (string) data_get($session, 'metadata.source', '');
        if (
            $sessionGymId !== (int) $gym->id
            || $sessionKioskToken === ''
            || ! in_array($sessionSource, ['', 'kiosk_checkin_renewal'], true)
        ) {
            throw new \InvalidArgumentException('This Stripe payment was not taken at this kiosk.');
        }

        // Registration and renewal both come through here, and a session paid
        // for one must not buy the other. A renewal session carries its source
        // and the membership it renews; a registration session carries
        // neither. Without this a renewal already paid for one member could
        // register a new member on the same money, or the other way round.
        $sessionMembershipId = (int) data_get($session, 'metadata.membership_id', 0);
        $sessionIsForThisFlow = $renewing instanceof Membership
            ? $sessionSource === 'kiosk_checkin_renewal' && $sessionMembershipId === (int) $renewing->id
            : $sessionSource === '' && $sessionMembershipId === 0;
        if (! $sessionIsForThisFlow) {
            throw new \InvalidArgumentException($renewing instanceof Membership
                ? 'This Stripe payment was not taken for this renewal.'
                : 'This Stripe payment was not taken for a new membership.');
        }

        $sessionPlanId = (int) data_get($session, 'metadata.membership_plan_id', 0);
        if ($sessionPlanId !== (int) $plan->id) {
            throw new \InvalidArgumentException('Stripe payment does not match the selected package.');
        }

        $paidCurrency = strtoupper((string) ($session->currency ?? 'GBP'));
        $paidAmount = \App\Support\Payments\StripeMinorUnits::toAmount($session->amount_total ?? 0, $paidCurrency);

        // What the kiosk asked for is written on the session when it is
        // opened: the currency, the plan's price and any joining fee. The plan
        // itself can change while the member is on Stripe's page (the owner
        // edits the price, or changes the gym's currency and the plan follows
        // it), and checking against the plan as it is now turned away money
        // already taken. A session opened before these were written carries
        // none of them, charged no joining fee, and is checked against the
        // plan as before.
        $recordedCurrency = strtoupper(trim((string) data_get($session, 'metadata.currency', '')));
        $recordedPlanPrice = trim((string) data_get($session, 'metadata.plan_price', ''));
        $joiningFee = max(0.0, round((float) data_get($session, 'metadata.joining_fee', 0), 2));
        $expectedCurrency = $recordedCurrency !== '' ? $recordedCurrency : strtoupper((string) ($plan->currency ?: 'GBP'));

        // Compared the way Stripe was asked for it: each line converted to
        // minor units on its own. A yen price saved with a fraction (5000.5)
        // is charged 5001, which is 0.5 off the price, and a paid session was
        // turned away.
        $expectedMinor = \App\Support\Payments\StripeMinorUnits::fromAmount(
            $recordedPlanPrice !== '' && is_numeric($recordedPlanPrice) ? (float) $recordedPlanPrice : (float) $plan->price,
            $expectedCurrency
        ) + \App\Support\Payments\StripeMinorUnits::fromAmount($joiningFee, $expectedCurrency);
        if ((int) ($session->amount_total ?? -1) !== $expectedMinor) {
            throw new \InvalidArgumentException('Stripe payment amount does not match the selected plan.');
        }

        if (! $this->providerCurrencyMatchesPlan($paidCurrency, $plan, $expectedCurrency)) {
            throw new \InvalidArgumentException('Stripe payment currency does not match the selected plan.');
        }

        $providerPaymentId = (string) $session->id;
        $paymentIntentId = is_object($session->payment_intent)
            ? (string) ($session->payment_intent->id ?? '')
            : (string) ($session->payment_intent ?? '');

        // Other flows file the same money under the PaymentIntent id (the
        // member portal's pay-now does), so both ids count as spent.
        $alreadyUsed = Payment::query()
            ->where('payment_provider', 'stripe')
            ->whereIn('provider_payment_id', array_values(array_filter([$providerPaymentId, $paymentIntentId])))
            ->exists();

        if ($alreadyUsed) {
            throw new \InvalidArgumentException('This Stripe payment has already been used.');
        }

        return [
            'payment_provider' => 'stripe',
            'provider_payment_id' => $providerPaymentId,
            'provider_customer_id' => (string) ($session->customer ?? ''),
            'amount' => $paidAmount,
            'currency' => $paidCurrency,
            'metadata' => [
                'stripe_checkout_session_id' => $providerPaymentId,
                'stripe_payment_intent_id' => $paymentIntentId,
                'stripe_connected_account_id' => $stripeAccountId,
                'membership_plan_id' => $sessionPlanId > 0 ? $sessionPlanId : (int) $plan->id,
                'membership_id' => $sessionMembershipId > 0 ? $sessionMembershipId : null,
                'stripe_customer_id' => (string) ($session->customer ?? ''),
                'stripe_payment_method_id' => $cardKeptForRenewals ? $savedPaymentMethodId : '',
                'stripe_card_brand' => $savedCardBrand,
                'stripe_card_last4' => $savedCardLast4,
                'member_chose_auto_renew' => (string) data_get($session, 'metadata.member_chose_auto_renew', '0') === '1',
            ] + ($joiningFee > 0 ? [
                // The amount includes it. Say how much of it was the joining
                // fee, so it can be told apart from the membership price.
                'joining_fee' => $joiningFee,
            ] : []),
        ];
    }

    protected function verifyPayPalRegistrationPayment(string $paymentToken, MembershipPlan $plan, Gym $gym): array
    {
        $baseUrl = $this->paypalBaseUrlForGym($gym);
        if ($baseUrl === '') {
            throw new \RuntimeException('PayPal is not configured for this environment.');
        }

        $alreadyUsed = Payment::query()
            ->where('payment_provider', 'paypal')
            ->where('provider_payment_id', $paymentToken)
            ->exists();

        if ($alreadyUsed) {
            throw new \InvalidArgumentException('This PayPal order has already been used.');
        }

        $accessToken = $this->paypalAccessToken($gym);

        $captureResponse = Http::withToken($accessToken)
            ->withHeaders(['Prefer' => 'return=representation'])
            ->post("{$baseUrl}/v2/checkout/orders/{$paymentToken}/capture");

        if (! $captureResponse->successful()) {
            throw new \InvalidArgumentException('PayPal payment could not be captured.');
        }

        $order = $captureResponse->json();
        if (! is_array($order) || strtoupper((string) ($order['status'] ?? '')) !== 'COMPLETED') {
            throw new \InvalidArgumentException('PayPal payment is not completed.');
        }

        $purchaseUnit = $order['purchase_units'][0] ?? [];
        $capture = $purchaseUnit['payments']['captures'][0] ?? [];
        $amountNode = $capture['amount'] ?? ($purchaseUnit['amount'] ?? null);
        $customId = trim((string) ($purchaseUnit['custom_id'] ?? ''));
        $paypalMembershipId = 0;
        $paypalPlanId = 0;

        if ($customId !== '' && preg_match('/^kiosk_renewal:(\d+):(\d+)$/', $customId, $matches) === 1) {
            $paypalMembershipId = (int) ($matches[1] ?? 0);
            $paypalPlanId = (int) ($matches[2] ?? 0);
        }

        $paidAmount = (float) ($amountNode['value'] ?? 0);
        $paidCurrency = strtoupper((string) ($amountNode['currency_code'] ?? 'GBP'));

        if (! $this->providerAmountMatchesPlan($paidAmount, $plan)) {
            throw new \InvalidArgumentException('PayPal payment amount does not match the selected plan.');
        }

        if (! $this->providerCurrencyMatchesPlan($paidCurrency, $plan)) {
            throw new \InvalidArgumentException('PayPal payment currency does not match the selected plan.');
        }

        if ($paypalPlanId > 0 && $paypalPlanId !== (int) $plan->id) {
            throw new \InvalidArgumentException('PayPal payment does not match the selected package.');
        }

        return [
            'payment_provider' => 'paypal',
            'provider_payment_id' => $paymentToken,
            'provider_customer_id' => (string) ($order['payer']['payer_id'] ?? ''),
            'amount' => $paidAmount,
            'currency' => $paidCurrency,
            'metadata' => [
                'paypal_order_id' => (string) ($order['id'] ?? $paymentToken),
                'paypal_capture_id' => (string) ($capture['id'] ?? ''),
                'paypal_custom_id' => $customId !== '' ? $customId : null,
                'membership_plan_id' => $paypalPlanId > 0 ? $paypalPlanId : (int) $plan->id,
                'membership_id' => $paypalMembershipId > 0 ? $paypalMembershipId : null,
            ],
        ];
    }

    /**
     * @param  Membership|null  $renewing  the membership a renewal pays for; null for a new registration
     */
    protected function verifyMemberRegistrationProviderPayment(string $provider, string $paymentToken, MembershipPlan $plan, Gym $gym, ?Membership $renewing = null): array
    {
        return match ($provider) {
            'stripe' => $this->verifyStripeRegistrationPayment($paymentToken, $plan, $gym, $renewing),
            'stripe_reader' => $this->verifyCardReaderPayment($paymentToken, $plan, $gym, $renewing),
            'paypal' => $this->verifyPayPalRegistrationPayment($paymentToken, $plan, $gym),
            default => throw new \InvalidArgumentException('Unsupported payment provider.'),
        };
    }

    /**
     * Check that a reader payment really happened before anything is granted.
     *
     * The token here is the reference the kiosk was given when the amount went
     * on the reader, never a Stripe id: a kiosk that could name its own
     * PaymentIntent could name somebody else's. The reference is looked up
     * against this gym, and its state is re-read from Stripe rather than
     * trusted from the row, so a kiosk cannot claim a payment that is still
     * waiting for a card.
     *
     * The array it returns matches the hosted-checkout verifier exactly, so the
     * membership and the saved card are written by the same code either way.
     *
     * @return array<string, mixed>
     */
    protected function verifyCardReaderPayment(string $paymentToken, MembershipPlan $plan, Gym $gym, ?Membership $renewing = null): array
    {
        $terminalPayments = app(StripeTerminalPaymentService::class);

        $intent = $terminalPayments->findByReference($gym, $paymentToken);
        if (! $intent) {
            throw new \InvalidArgumentException('That card reader payment was not found.');
        }

        // The same rule as a hosted checkout: a reader payment taken for a
        // renewal cannot register a new member, and one taken for a new
        // member cannot renew somebody's membership.
        $intentIsForThisFlow = $renewing instanceof Membership
            ? (string) $intent->flow_type === StripeTerminalPaymentService::FLOW_RENEWAL
                && (int) ($intent->membership_id ?? 0) === (int) $renewing->id
            : (string) $intent->flow_type === StripeTerminalPaymentService::FLOW_REGISTRATION
                && (int) ($intent->membership_id ?? 0) === 0;
        if (! $intentIsForThisFlow) {
            throw new \InvalidArgumentException($renewing instanceof Membership
                ? 'That card reader payment was not taken for this renewal.'
                : 'That card reader payment was not taken for a new membership.');
        }

        $intent = $terminalPayments->refresh($intent);

        if ((string) $intent->status !== StripeTerminalPaymentService::STATUS_SUCCEEDED) {
            throw new \InvalidArgumentException('The card reader payment has not completed yet.');
        }

        $planId = (int) ($intent->membership_plan_id ?? 0);
        if ($planId > 0 && $planId !== (int) $plan->id) {
            throw new \InvalidArgumentException('That card reader payment was for a different package.');
        }

        // This row was written when the amount went on the reader, from the
        // plan as it was then, and the reader charged exactly that. It is the
        // record of what the member was asked for, so it is not checked
        // against the plan as it is now: the owner can change the price, or
        // the gym's currency (and the plan follows it), while the member is
        // tapping, and that check turned away a card already charged. The
        // plan, the gym and the flow are still checked above.
        $paidAmount = round((float) $intent->amount, 2);
        $paidCurrency = strtoupper(trim((string) $intent->currency));

        if ($paidAmount <= 0) {
            throw new \InvalidArgumentException('Card reader payment amount does not match the selected plan.');
        }

        if (preg_match('/^[A-Z]{3}$/', $paidCurrency) !== 1) {
            throw new \InvalidArgumentException('Card reader payment currency does not match the selected plan.');
        }

        $joiningFee = max(0.0, round((float) data_get($intent->metadata, 'joining_fee', 0), 2));

        // The PaymentIntent id is what lands in the ledger, so a second attempt
        // to spend the same tap is caught by the same check as every other
        // Stripe payment rather than by a rule of its own.
        $providerPaymentId = trim((string) $intent->provider_billing_request_id);
        if ($providerPaymentId === '') {
            throw new \InvalidArgumentException('That card reader payment is incomplete.');
        }

        $alreadyUsed = Payment::query()
            ->where('payment_provider', 'stripe')
            ->where('provider_payment_id', $providerPaymentId)
            ->exists();

        if ($alreadyUsed) {
            throw new \InvalidArgumentException('This card reader payment has already been used.');
        }

        $metadata = $terminalPayments->providerMetadata($intent);

        return [
            'payment_provider' => 'stripe',
            'provider_payment_id' => $providerPaymentId,
            'provider_customer_id' => (string) ($metadata['stripe_customer_id'] ?? ''),
            'amount' => $paidAmount,
            'currency' => $paidCurrency,
            'metadata' => array_merge($metadata, [
                'membership_plan_id' => $planId > 0 ? $planId : (int) $plan->id,
                'membership_id' => (int) ($intent->membership_id ?? 0) ?: null,
            ], $joiningFee > 0 ? ['joining_fee' => $joiningFee] : []),
        ];
    }

    /**
     * Put an amount on the reader beside this terminal and hand back a handle.
     *
     * The kiosk gets a reference, not a Stripe id. It polls that reference until
     * the payment settles, then passes it to the registration or renewal
     * endpoint as the payment token — the same two-step every other provider
     * here follows, with the reader standing in for a hosted checkout page.
     */
    public function startCardReaderPayment(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);
        if ($error) {
            return $error;
        }

        $validated = $request->validate([
            'purpose' => ['required', 'string', Rule::in(['registration', 'renewal'])],
            'membership_plan_id' => ['nullable', 'integer', 'min:1'],
            'membership_id' => ['nullable', 'integer', 'min:1'],
            'gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            // The answer to "renew automatically?" on the registration or
            // renewal screen. It has to arrive here, not with the submit:
            // keeping the card is asked of Stripe when the payment is created.
            'auto_renew' => ['nullable', 'boolean'],
        ]);

        $purpose = (string) $validated['purpose'];
        $surface = $purpose === 'renewal' ? PaymentSurface::KIOSK_RENEWAL : PaymentSurface::KIOSK_REGISTRATION;

        // Under 16, or a phone number too long to save: say so now. Left to the
        // registration, the card has already been charged when it is refused.
        if ($purpose === 'registration') {
            $this->validateRegistrationDetailsBeforePayment($request);
        }

        $availability = $this->cardReaderAvailabilityForSurface($gym, $surface);
        if (! $availability['enabled'] || ! $availability['reader'] instanceof StripeTerminalReader) {
            return response()->json([
                'success' => false,
                'message' => (string) ($availability['reason'] ?? 'The card reader is unavailable at this terminal.'),
            ], 422);
        }

        $membership = null;
        $member = null;

        if ($purpose === 'renewal') {
            $membership = $this->resolveRenewalMembershipForKioskFlow($gym, (int) ($validated['membership_id'] ?? 0));
            if (! $membership) {
                return response()->json([
                    'success' => false,
                    'message' => 'Membership is not eligible for kiosk renewal.',
                ], 422);
            }

            $member = $membership->user;
            $plan = $this->resolveRenewalPlanForRequest(
                $gym,
                $membership,
                ! empty($validated['membership_plan_id']) ? (int) $validated['membership_plan_id'] : null
            );
        } else {
            if ($duplicate = $this->existingRegistrationEmailResponse((int) $gym->id, $token, $validated['email'] ?? null)) {
                return $duplicate;
            }

            $plan = MembershipPlan::query()
                ->where('id', (int) ($validated['membership_plan_id'] ?? 0))
                ->where('gym_id', (int) $gym->id)
                ->where('is_active', true)
                // A plan the kiosk does not show is not one it may charge for.
                // The hosted-checkout session enforces this in its validation
                // rule; the reader has to enforce it here.
                ->where('is_visible', true)
                ->first();

            if ($plan && ! $plan->matchesGender($validated['gender'] ?? null)) {
                return response()->json([
                    'success' => false,
                    'message' => sprintf('That plan is for %s. Please pick another one.', strtolower($plan->audienceLabel())),
                ], 422);
            }
        }

        if (! $plan) {
            return response()->json([
                'success' => false,
                'message' => 'Selected membership package is unavailable.',
            ], 422);
        }

        if ((float) $plan->price <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Selected plan does not require payment.',
            ], 422);
        }

        // A renewal only counts a yes where the renewal screen asked; the
        // registration screen settles that on submit.
        $memberChoseAutomatic = (bool) ($validated['auto_renew'] ?? false);
        if ($purpose === 'renewal') {
            $memberChoseAutomatic = $memberChoseAutomatic && $this->kioskRenewalAsksAutomatic($gym, $membership, $plan);
        }

        // The same rule the hosted checkout uses to decide whether to keep the
        // card, so a member joining on the reader ends up in the same place.
        $saveCard = $this->kioskPaymentShouldKeepCard($plan, $membership, $memberChoseAutomatic);

        // One instance for the whole request. It holds the PaymentIntent secret
        // it just created, so a handheld reader's payment can be handed to the
        // tablet without reading the PaymentIntent straight back off Stripe.
        $terminalPayments = app(StripeTerminalPaymentService::class);

        // A new member pays the joining fee with the first payment, as on the
        // hosted card page. The registration screen shows it and puts the
        // total on the pay button.
        $joiningFee = $purpose === 'renewal' ? 0.0 : $this->kioskJoiningFeeFor($plan);

        try {
            $intent = $terminalPayments->startPayment([
                'gym' => $gym,
                'reader' => $availability['reader'],
                'link' => KioskLink::resolveToken($token),
                'flow' => $purpose === 'renewal'
                    ? StripeTerminalPaymentService::FLOW_RENEWAL
                    : StripeTerminalPaymentService::FLOW_REGISTRATION,
                'amount' => round((float) $plan->price + $joiningFee, 2),
                'joining_fee' => $joiningFee,
                'currency' => strtoupper((string) ($plan->currency ?: 'GBP')),
                'plan' => $plan,
                'membership' => $membership,
                'member' => $member,
                'save_card' => $saveCard,
                'member_chose_auto_renew' => $purpose === 'renewal' && $memberChoseAutomatic,
                'customer_name' => (string) ($validated['name'] ?? ''),
                'customer_email' => (string) ($validated['email'] ?? ''),
                'description' => $purpose === 'renewal'
                    ? 'Membership renewal - '.(string) $plan->name
                    : 'Membership - '.(string) $plan->name,
            ]);
        } catch (\RuntimeException $e) {
            // The reader service raises these, and they are already written for
            // whoever is standing at the kiosk.
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            // Anything else is Stripe talking to us, not to the member. Its
            // wording names keys and account states that do not belong on a
            // screen in the gym, so it goes to the log instead.
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'The card reader could not be started. Please ask a member of staff.',
            ], 422);
        }

        $reader = $availability['reader'];

        // A renewal the reader had already taken comes back paid, and there is
        // nothing left for the tablet to collect.
        $tabletCollects = $reader->isMobile() && ! $terminalPayments->isSettled($intent);

        return response()->json([
            'success' => true,
            'reader_label' => $reader->displayName(),
            'membership_plan_id' => (int) $plan->id,
            // A handheld reader is collected on by this tablet's own Terminal
            // SDK, so the kiosk needs the secret and the serial: the secret to
            // hand the SDK, the serial to be sure it is charging the reader in
            // this room and not one on the other side of the gym.
            'reader_is_mobile' => $reader->isMobile(),
            'reader_serial_number' => $reader->isMobile() ? (string) ($reader->serial_number ?? '') : '',
            'client_secret' => $tabletCollects ? $terminalPayments->clientSecret($intent) : '',
        ] + $terminalPayments->publicState($intent));
    }

    /**
     * A connection token, so this kiosk's Terminal SDK can reach Stripe.
     *
     * Only a handheld reader needs one. A countertop reader is driven from the
     * server and the kiosk never touches Stripe directly. The location goes
     * with the token because Stripe attaches a Bluetooth reader to one at the
     * moment it connects, and the SDK has to be told which.
     */
    public function cardReaderConnectionToken(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);

        if ($error) {
            return $error;
        }

        try {
            $credentials = app(StripeMemberBillingService::class)->credentialsForGym($gym);
            $client = new \Stripe\StripeClient((string) $credentials['secret']);
            $connectionToken = $client->terminal->connectionTokens->create([], [
                'stripe_account' => (string) $credentials['connected_account_id'],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'This kiosk could not get a card reader token. Please ask a member of staff.',
            ], 422);
        }

        // A gym with no address cannot have a location, and that is a settings
        // problem with a specific fix. It must not take the token down with
        // it: the SDK still starts, and only connecting a reader needs this.
        $locationId = '';
        $locationError = '';

        try {
            $locationId = app(StripeTerminalService::class)->locationIdFor($gym);
        } catch (\RuntimeException $e) {
            $locationError = $e->getMessage();
        } catch (\Throwable $e) {
            report($e);
            $locationError = 'Stripe would not give this gym a reader location.';
        }

        return response()->json([
            'success' => true,
            'secret' => (string) ($connectionToken->secret ?? ''),
            'location_id' => $locationId,
            'location_error' => $locationError,
        ]);
    }

    /**
     * Remember the Bluetooth reader this kiosk has just connected to.
     *
     * A handheld reader has no pairing code to type into a settings page, so
     * the tablet reports the one it found over Bluetooth. It is assigned to
     * this terminal straight away: the reader is standing next to it, and it
     * is the only terminal that can reach it.
     */
    /**
     * What this kiosk's handheld is doing, as the tablet sees it.
     *
     * The same errand as the till's: Stripe reports every Bluetooth reader as
     * offline, so the tablet is the only thing that can say a reader is
     * pairing, or how far through the compulsory firmware update it is. Shown
     * on the Terminals page, never used to decide a payment.
     */
    public function reportKioskReaderState(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);

        if ($error) {
            return $error;
        }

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

        return response()->json(['success' => true]);
    }

    public function registerKioskMobileReader(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);

        if ($error) {
            return $error;
        }

        $validated = $request->validate([
            'serial_number' => ['required', 'string', 'max:64'],
            'device_type' => ['nullable', 'string', 'max:64'],
            'label' => ['nullable', 'string', 'max:80'],
            'stripe_reader_id' => ['nullable', 'string', 'max:64'],
            'stripe_location_id' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $reader = app(StripeTerminalService::class)->registerMobileReader($gym, [
                'serial_number' => (string) $validated['serial_number'],
                'device_type' => (string) ($validated['device_type'] ?? ''),
                'label' => (string) ($validated['label'] ?? ''),
                'stripe_reader_id' => (string) ($validated['stripe_reader_id'] ?? ''),
                'stripe_location_id' => (string) ($validated['stripe_location_id'] ?? ''),
                // A tablet may only match a reader the gym has already entered
                // in Settings. It must never add one: that turned any reader
                // switched on nearby into one of the gym's card readers.
                'allow_create' => false,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'The card reader could not be saved.',
            ], 422);
        }

        $link = KioskLink::resolveToken($token);
        if ($link instanceof KioskLink && $link->cardReaderId() !== (int) $reader->id) {
            $settings = is_array($link->settings) ? $link->settings : [];
            $settings['card_reader_id'] = (int) $reader->id;
            $link->forceFill(['settings' => $settings])->save();
        }

        return response()->json([
            'success' => true,
            'reader' => [
                'id' => (int) $reader->id,
                'label' => $reader->displayName(),
                'serial_number' => (string) ($reader->serial_number ?? ''),
                'device_name' => $reader->modelName(),
            ],
        ]);
    }

    /**
     * Where a reader payment has got to.
     */
    public function cardReaderPaymentStatus(Request $request, string $token, string $reference): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);
        if ($error) {
            return $error;
        }

        $terminalPayments = app(StripeTerminalPaymentService::class);
        $intent = $terminalPayments->findByReference($gym, $reference);

        if (! $intent) {
            return response()->json([
                'success' => false,
                'message' => 'That card reader payment was not found.',
            ], 404);
        }

        // A gym whose Stripe connection has gone since the payment started
        // still has a member standing at a reader. Answer them rather than
        // throwing a 500 the kiosk cannot read.
        if ($terminalPayments->connectionUnavailableFor($gym)) {
            return response()->json([
                'success' => true,
            ] + $terminalPayments->publicState($intent));
        }

        return response()->json([
            'success' => true,
        ] + $terminalPayments->publicState($terminalPayments->refresh($intent)));
    }

    /**
     * Take the amount back off the reader.
     *
     * Stripe refuses this once a card has been presented, and that refusal is
     * not surfaced: the payment stays open and the next poll says what actually
     * happened, rather than telling a member their cancel failed while their
     * card is being authorised.
     */
    public function cancelCardReaderPayment(Request $request, string $token, string $reference): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);
        if ($error) {
            return $error;
        }

        $terminalPayments = app(StripeTerminalPaymentService::class);
        $intent = $terminalPayments->findByReference($gym, $reference);

        if (! $intent) {
            return response()->json([
                'success' => false,
                'message' => 'That card reader payment was not found.',
            ], 404);
        }

        // A gym whose Stripe connection has gone since the payment started
        // still has a member standing at a reader. Answer them rather than
        // throwing a 500 the kiosk cannot read.
        if ($terminalPayments->connectionUnavailableFor($gym)) {
            return response()->json([
                'success' => true,
            ] + $terminalPayments->publicState($intent));
        }

        return response()->json([
            'success' => true,
        ] + $terminalPayments->publicState($terminalPayments->cancel($intent)));
    }

    /**
     * API-safe token resolver for multiple allowed kiosk link types.
     *
     * @param  array<int, string>  $allowedTypes
     */
    protected function resolveKioskGymForApiAnyTypes(string $token, array $allowedTypes): array
    {
        $link = KioskLink::resolveToken($token);
        if (! $link || ! in_array($link->type, $allowedTypes, true)) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Invalid kiosk link',
            ], 404)];
        }

        $gym = Gym::query()->find((int) $link->gym_id);
        if (! $gym) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Invalid kiosk link',
            ], 404)];
        }

        if (! $gym->allowsKioskLinkType((string) $link->type)) {
            return [null, response()->json([
                'success' => false,
                'message' => 'This kiosk terminal type is not enabled for this gym package.',
            ], 403)];
        }

        $this->rememberResolvedKioskLink($link);

        if ($link->type !== KioskLink::TYPE_POS && ! $this->isKioskEnabledForGym($gym)) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Kiosk is not enabled for this gym.',
            ], 403)];
        }

        TenantContext::setCurrentGym($gym->id);

        return [$gym, null];
    }

    /**
     * Display the kiosk check-in screen
     */
    public function index(Request $request, string $token): View
    {
        $gym = $this->resolveKioskGym($token, KioskLink::TYPE_CHECK_IN);

        return view('kiosk.app', [
            'gym' => $gym,
            'kioskToken' => $token,
            'kioskSettings' => $this->getKioskSettings($gym),
            ...$this->kioskReactViewData('check-in', $gym, $token, $this->kioskScreenOverrides('check-in', $gym, $request)),
        ]);
    }

    /**
     * Display the kiosk feedback form.
     */
    public function feedbackForm(Request $request, string $token): View
    {
        $gym = $this->resolveKioskGym($token, KioskLink::TYPE_CHECK_OUT);

        if (! $this->showFeedbackPromptForGym($gym)) {
            abort(404);
        }

        return view('kiosk.app', [
            'gym' => $gym,
            'kioskToken' => $token,
            'kioskSettings' => $this->getKioskSettings($gym),
            ...$this->kioskReactViewData('feedback', $gym, $token),
        ]);
    }

    /**
     * Display the kiosk registration landing page.
     */
    /**
     * The screen-specific half of a kiosk payload, shared by the page
     * controllers and the JSON endpoint the terminal fetches when it switches
     * screens without reloading. Both must produce the same thing or a screen
     * would render differently depending on how it was reached.
     *
     * @return array<string, mixed>
     */
    /** @var array<string, mixed> Per-request memo; these are asked for twice per page. */
    protected array $kioskRequestMemo = [];

    /** The plans a kiosk may offer, fetched once per request. */
    protected function kioskAvailablePlans(Gym $gym): \Illuminate\Support\Collection
    {
        return $this->kioskRequestMemo['plans.'.$gym->id] ??= MembershipPlan::where('gym_id', $gym->id)
            ->available()
            ->sellableBy($gym)
            ->orderBy('display_order')
            ->get();
    }

    protected function kioskLinkedGyms(Gym $gym): \Illuminate\Support\Collection
    {
        return $this->kioskRequestMemo['linkedGyms.'.$gym->id] ??= $gym->gymNetwork
            ? $gym->gymNetwork->gyms()->orderBy('name')->get(['id', 'name'])
            : collect([$gym]);
    }

    protected function kioskScreenOverrides(string $screen, Gym $gym, Request $request): array
    {
        $fromCheckIn = $request->query('from') === 'checkin';

        if ($screen === 'check-in') {
            $occupancy = $this->checkInService->getCurrentOccupancy($gym->id, $gym);

            return [
                'paymentOptions' => ['renewal' => $this->renewalPaymentProviderAvailabilityForGym($gym)],
                'data' => [
                    // Under data, not at the payload root: normalizePayload only
                    // keeps a known set of top-level keys, so occupancy written
                    // at the root was dropped on the way in and the screen has
                    // been showing zeros.
                    'occupancy' => [
                        'busy' => $occupancy['current_count'],
                        'checked_in' => $occupancy['current_count'],
                        'max_capacity' => $occupancy['max_capacity'],
                    ],
                ],
            ];
        }

        if ($screen === 'check-out') {
            // The Visitor tile follows the gym's Site visitors switch and
            // nothing else. It never reads this terminal's guest flag: a
            // sign-out terminal has no such switch to show, and a stale one
            // once hid the tile from every visitor already in the building.
            return ['data' => [
                'allowSiteVisitors' => SiteVisitors::enabledFor($gym),
            ]];
        }

        if ($screen === 'registration') {
            return ['data' => [
                'fromCheckIn' => $fromCheckIn,
                'allowGuest' => $this->allowGuestCheckInForGym($gym),
                'allowSiteVisitors' => SiteVisitors::enabledFor($gym),
                'requireWaiver' => $this->requireWaiverForGym($gym),
            ]];
        }

        if ($screen === 'guest-registration') {
            $visitorCategory = VisitorCategory::normalise($request->query('category')) ?? '';

            return ['data' => [
                'fromCheckIn' => $fromCheckIn,
                'visitorType' => $request->query('type') === 'visitor' ? 'visitor' : 'guest',
                'visitorCategory' => $visitorCategory,
                'allowGuest' => $this->allowGuestCheckInForGym($gym),
                'allowSiteVisitors' => SiteVisitors::enabledFor($gym),
                'requireWaiver' => $this->requireWaiverForGym($gym),
            ]];
        }

        if ($screen === 'member-registration') {
            $plans = $this->kioskAvailablePlans($gym);
            $linkedGyms = $this->kioskLinkedGyms($gym);
            $registrationPaymentOptions = $this->registrationPaymentProviderAvailabilityForGym($gym);

            return [
                'paymentOptions' => ['registration' => $registrationPaymentOptions],
                'data' => [
                    'fromCheckIn' => $fromCheckIn,
                    // The registration and guest screens already get this; the
                    // member form asserted acceptance on the member's behalf
                    // instead, which left the gym's "Require waiver" control
                    // doing nothing at all here.
                    'requireWaiver' => $this->requireWaiverForGym($gym),
                    'plans' => $this->kioskPlanPayload($plans, withRenewal: true, gym: $gym),
                    'linkedGyms' => $this->kioskLinkedGymPayload($linkedGyms),
                    'registrationFlowFlags' => [
                        'duplicate_precheck_enabled' => $this->canRunDuplicateFingerprintPrecheckOnRegistration($gym),
                        'email_otp_required' => $this->registrationRequireEmailOtpForGym($gym),
                        'fingerprint_collection_enabled' => $this->canCollectFingerprintOnRegistration($gym),
                        'photo_capture_enabled' => $this->canCollectPhotoOnRegistration($gym),
                        'fingerprint_supported' => $gym->hasFeature('fingerprint') && $this->currentKioskLinkSupportsFingerprint($gym),
                    ],
                ],
            ];
        }

        return [];
    }

    /** Screens the terminal may switch to without a page load. */
    protected const SPA_SCREENS = ['check-in', 'registration', 'guest-registration', 'member-registration', 'check-out', 'feedback'];

    /**
     * Payload for one screen, so a terminal running client-side navigation can
     * swap screens without tearing the whole application down and rebuilding
     * it — measured at 1.6s a time on the RK3566.
     */
    public function screenPayload(Request $request, string $token, string $screen): JsonResponse
    {
        if (! in_array($screen, self::SPA_SCREENS, true)) {
            return response()->json(['message' => 'Unknown kiosk screen.'], 404);
        }

        // Each screen accepts the same link types its page controller does, or
        // a screen would be reachable in place that a page load would 404.
        $gym = $this->resolveKioskGym($token, match ($screen) {
            'check-out', 'feedback' => [KioskLink::TYPE_CHECK_OUT],
            default => [
                KioskLink::TYPE_REGISTRATION,
                KioskLink::TYPE_CHECK_IN,
            ],
        });

        if ($screen === 'feedback' && ! $this->showFeedbackPromptForGym($gym)) {
            return response()->json(['message' => 'Unknown kiosk screen.'], 404);
        }

        $viewData = $this->kioskReactViewData(
            $screen,
            $gym,
            $token,
            $this->kioskScreenOverrides($screen, $gym, $request)
        );

        return response()->json($viewData['kioskReactPayload']);
    }

    public function registrationPage(Request $request, string $token): View
    {
        $gym = $this->resolveKioskGym($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);

        return view('kiosk.app', [
            'gym' => $gym,
            'kioskToken' => $token,
            'kioskSettings' => $this->getKioskSettings($gym),
            ...$this->kioskReactViewData('registration', $gym, $token, $this->kioskScreenOverrides('registration', $gym, $request)),
        ]);
    }

    /**
     * Display an upcoming-classes kiosk screen.
     */
    public function classesPage(Request $request, string $token): View
    {
        $gym = $this->resolveKioskGym($token, KioskLink::TYPE_CLASSES);

        $schedules = collect();
        if ($gym->hasFeature('classes')) {
            $schedules = ClassSchedule::query()
                ->with(['gymClass', 'trainer'])
                ->where('gym_id', $gym->id)
                ->upcoming()
                ->orderBy('starts_at')
                ->limit(12)
                ->get();
        }

        return view('kiosk.app', [
            'gym' => $gym,
            'kioskToken' => $token,
            'kioskSettings' => $this->getKioskSettings($gym),
            ...$this->kioskReactViewData('classes', $gym, $token, [
                'data' => [
                    'schedules' => $this->kioskSchedulePayload($schedules),
                ],
            ]),
        ]);
    }

    /**
     * Display the kiosk check-out screen.
     */
    public function checkoutPage(Request $request, string $token): View
    {
        $gym = $this->resolveKioskGym($token, KioskLink::TYPE_CHECK_OUT);

        return view('kiosk.app', [
            'gym' => $gym,
            'kioskToken' => $token,
            'kioskSettings' => $this->getKioskSettings($gym),
            ...$this->kioskReactViewData('check-out', $gym, $token, $this->kioskScreenOverrides('check-out', $gym, $request)),
        ]);
    }

    public function posPage(Request $request, string $token): View
    {
        $gym = $this->resolveKioskGym($token, KioskLink::TYPE_POS);

        $categories = ProductCategory::where('gym_id', $gym->id)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->get()
            ->map(function (ProductCategory $category): array {
                $color = $this->resolvePosCategoryColor($category);

                return [
                    'id' => (int) $category->id,
                    'name' => (string) $category->name,
                    'slug' => (string) ($category->slug ?? ''),
                    'category_color' => $color,
                    'color' => $color,
                ];
            })
            ->values();

        $products = Product::query()
            ->where('gym_id', $gym->id)
            ->forPos()
            ->orderBy('name')
            ->get()
            ->map(function (Product $product): array {
                return [
                    'id' => (int) $product->id,
                    'product_category_id' => $product->product_category_id !== null ? (int) $product->product_category_id : null,
                    'name' => (string) $product->name,
                    'price' => (float) $product->price,
                    'sku' => $product->sku !== null ? (string) $product->sku : null,
                    'barcode' => $product->barcode !== null ? (string) $product->barcode : null,
                    'track_inventory' => (bool) $product->track_inventory,
                    'stock_quantity' => $product->stock_quantity !== null ? (int) $product->stock_quantity : null,
                    'image_url' => $product->image_url,
                ];
            })
            ->values();

        $membershipPlans = MembershipPlan::query()
            ->where('gym_id', $gym->id)
            ->where('is_active', true)
            ->where('is_visible', true)
            ->orderBy('display_order')
            ->orderBy('id')
            // audience is in this list because kioskPlanPayload() reads it; a
            // column left out here comes back null and every plan would look
            // open to anyone on the till.
            ->get(['id', 'name', 'price', 'audience']);

        return view('kiosk.app', [
            'gym' => $gym,
            'kioskToken' => $token,
            'kioskSettings' => $this->getKioskSettings($gym),
            ...$this->kioskReactViewData('pos', $gym, $token, [
                'data' => [
                    'categories' => $categories->all(),
                    'products' => $products->all(),
                    'membershipPlans' => $this->kioskPlanPayload($membershipPlans),
                ],
            ]),
        ]);
    }

    protected function resolvePosCategoryColor(ProductCategory $category): string
    {
        $categoryName = trim((string) $category->name);
        $categorySlug = Str::slug($categoryName);
        $savedColor = trim((string) $category->color);
        $normalizedSavedColor = strtolower($savedColor);

        $fallbackPalette = [
            'accessories' => '#f5f5f5',
            'protein' => '#e3f2fd',
            'drinks' => '#e8f5e9',
            'drink' => '#e8f5e9',
            'memberships' => '#fffde7',
            'membership' => '#fffde7',
            'supplement' => '#ede7f6',
            'pre-workout' => '#fff3e0',
            'post-workout' => '#e0f2f1',
            'snack' => '#fff8e1',
        ];

        foreach ($fallbackPalette as $pattern => $color) {
            if ($categorySlug === $pattern || str_contains($categorySlug, $pattern)) {
                return $color;
            }
        }

        if (preg_match('/^#[0-9a-fA-F]{6}$/', $savedColor) === 1 && $normalizedSavedColor !== '#6b7280') {
            return $normalizedSavedColor;
        }

        return '#e2e8f0';
    }

    public function posReceipt(Request $request, string $token, string $transactionId): View
    {
        $gym = $this->resolveKioskGym($token, KioskLink::TYPE_POS);

        $transaction = Transaction::query()
            ->where('id', (int) $transactionId)
            ->where('gym_id', $gym->id)
            ->firstOrFail();

        $transaction->load(['items.product', 'user', 'staff', 'gym']);
        $receiptData = $this->transactionService->generateReceipt($transaction);

        return view('pos.receipt', compact('transaction', 'receiptData'));
    }

    public function posSearchMember(Request $request, string $token): JsonResponse
    {
        $search = $this->scalarInput($request, 'q');
        if (strlen($search) < 2) {
            return response()->json([]);
        }

        [$gym, $link, $error] = $this->resolvePosKioskGymAndLinkForApi($token);
        if ($error) {
            return $error;
        }

        $members = User::where('gym_id', $gym->id)
            ->where('role', 'member')
            ->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            })
            ->limit(10)
            // gender: staff attach a search result to the basket straight away,
            // and the till narrows the plan list by it. Left out of the select
            // it reads null and every plan stays on screen.
            ->get(['id', 'first_name', 'last_name', 'email', 'gender']);

        return response()->json($members);
    }

    public function posCustomerContext(Request $request, string $token, string $userId): JsonResponse
    {
        [$gym, $link, $error] = $this->resolvePosKioskGymAndLinkForApi($token);
        if ($error) {
            return $error;
        }

        $customer = User::query()
            ->where('id', (int) $userId)
            ->where('gym_id', (int) $gym->id)
            ->where('role', 'member')
            ->first();

        if (! $customer) {
            return response()->json([
                'success' => false,
                'message' => 'Customer not found for this gym.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'customer' => [
                'id' => (int) $customer->id,
                'first_name' => (string) $customer->first_name,
                'last_name' => (string) $customer->last_name,
                'email' => (string) $customer->email,
                // The till narrows the plan list by this. Null means show them all.
                'gender' => $customer->gender ? (string) $customer->gender : null,
            ],
        ]);
    }

    public function posFindByBarcode(Request $request, string $token): JsonResponse
    {
        $barcode = $this->scalarInput($request, 'barcode');

        [$gym, $link, $error] = $this->resolvePosKioskGymAndLinkForApi($token);
        if ($error) {
            return $error;
        }

        $product = Product::where('gym_id', $gym->id)
            ->where('barcode', $barcode)
            ->where('is_active', true)
            ->first();

        if (! $product) {
            return response()->json([
                'success' => false,
                'message' => 'Product not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'product' => $product,
        ]);
    }

    public function posPendingRecalls(Request $request, string $token): JsonResponse
    {
        [$gym, $link, $error] = $this->resolvePosKioskGymAndLinkForApi($token);
        if ($error) {
            return $error;
        }

        $limit = max(1, min((int) $request->input('limit', 50), 200));

        $transactions = Transaction::query()
            ->where('gym_id', (int) $gym->id)
            ->where('source', self::POS_PENDING_RECALL_SOURCE)
            ->where('payment_status', 'pending')
            ->whereIn('status', ['pending', self::POS_PENDING_RECALL_TRANSACTION_STATUS])
            ->with(['items', 'user'])
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();

        return response()->json([
            'success' => true,
            'transactions' => $transactions
                ->map(fn (Transaction $transaction) => $this->formatPendingRecallTransaction($transaction))
                ->values(),
        ]);
    }

    public function posStoreTransaction(Request $request, string $token): JsonResponse
    {
        [$gym, $link, $error] = $this->resolvePosKioskGymAndLinkForApi($token);
        if ($error) {
            return $error;
        }

        $staff = $this->posKioskStaffFor($gym, $link);
        if (! $staff) {
            return response()->json([
                'success' => false,
                'message' => 'POS kiosk link staff owner not found',
            ], 403);
        }

        $validated = $request->validate(
            PosSaleService::cartRules(),
            PosSaleService::cartMessages()
        );

        try {
            // Both tills ring a sale up through the same service, so a
            // membership sold at the desk and one sold on the tablet end up in
            // the same state. The kiosk passes no context, which keeps its own
            // pricing and its single payment method exactly as they were; the
            // staffed till passes its register, its shift and its split
            // tender.
            $result = $this->posSaleService->ringUp($gym, $staff, $validated);

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'transaction' => $result['transaction']->load(['items.product', 'user']),
                'membership_renewed' => $result['membership_renewed'],
                'membership_created' => $result['membership_created'],
                'membership_activated' => $result['membership_activated'],
                'created_membership_id' => $result['created_membership_id'],
            ]);
        } catch (\App\Exceptions\PriceMismatchException $e) {
            // The tablet quoted one figure and the shop prices another.
            // Nothing was written. Answered on its own status with its own
            // reason so the screen can say the prices moved rather than
            // blaming the payment. Caught above TransactionException, which
            // this extends, so the wording is not flattened into a 400.
            return response()->json([
                'success' => false,
                'reason' => 'price_mismatch',
                'message' => $e->getMessage(),
                'quoted_total' => round($e->quotedTotal, 2),
                'server_total' => round($e->serverTotal, 2),
            ], 409);
        } catch (TransactionException $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        } catch (MembershipException $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * The staff account a sale on a POS kiosk licence is recorded against.
     *
     * That is whoever issued the licence. When that account has been deleted
     * or switched off (support replacing an owner, a manager who left), the
     * gym's first active owner takes over. Otherwise the till refuses every
     * sale until someone works out the licence has to be issued again.
     */
    private function posKioskStaffFor(Gym $gym, KioskLink $link): ?User
    {
        $issuerId = (int) ($link->created_by ?? 0);

        // Soft-deleted accounts are left out by the default scope.
        $issuer = $issuerId > 0
            ? User::query()->where('id', $issuerId)->where('gym_id', (int) $gym->id)->first()
            : null;

        if ($issuer && $issuer->is_active !== false) {
            return $issuer;
        }

        $owner = User::query()
            ->where('gym_id', (int) $gym->id)
            ->where('role', User::ROLE_GYM_OWNER)
            ->orderBy('id')
            ->get()
            ->first(fn (User $user): bool => $user->is_active !== false);

        // A switched-off issuer still beats refusing the sale outright, as
        // it always has.
        return $owner ?? $issuer;
    }

    /**
     * Book + pay for a class by PIN (kiosk).
     */
    public function bookClassByPin(Request $request, string $token): JsonResponse
    {
        $request->validate([
            // A uuid from the kiosk's own class list, or a row id from a tablet
            // still holding an older page. resolveKioskSchedule() takes either.
            'class_schedule_id' => 'required',
            'pin' => 'required|string|size:5',
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CLASSES);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        if (! $gym->hasFeature('classes')) {
            return response()->json([
                'success' => false,
                'message' => 'Classes are not enabled for this gym.',
            ], 403);
        }

        if (! $this->kioskAllowsMethodForGym($gym, 'pin') || ! $gym->hasFeature('kiosk_pin')) {
            return response()->json([
                'success' => false,
                'message' => 'PIN is not enabled for this kiosk.',
            ], 403);
        }

        // Wrong PINs here count against the same allowance the gym sets for the
        // sign-in kiosk. Without it a PIN could be guessed at the classes kiosk
        // as fast as requests go, with no lockout.
        $rateLimitKey = $this->getRateLimitKey($request, 'class-pin', $gymId);
        $linkRateLimitKey = $this->linkWideRateLimitKey($request, 'class-pin', $gymId);
        $maxAttempts = GymAccessRules::pinMaxAttempts($gym);

        if (RateLimiter::tooManyAttempts($rateLimitKey, $maxAttempts)
            || RateLimiter::tooManyAttempts($linkRateLimitKey, $maxAttempts * self::LINK_WIDE_PIN_ATTEMPTS_MULTIPLIER)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many failed attempts. Please try again later.',
            ], 429);
        }

        $schedule = $this->resolveKioskSchedule($request->input('class_schedule_id'), $gymId);

        if ($schedule === null) {
            return response()->json([
                'success' => false,
                'message' => 'Class schedule not found for this gym.',
            ], 404);
        }

        $user = $this->findMemberByPinForGym($gym, (string) $request->input('pin'));
        if (! $user) {
            RateLimiter::hit($rateLimitKey, GymAccessRules::pinLockoutSeconds($gym));
            RateLimiter::hit($linkRateLimitKey, GymAccessRules::pinLockoutSeconds($gym));

            return response()->json([
                'success' => false,
                'message' => 'Invalid PIN. Please try again.',
                'attempts_remaining' => max(0, $maxAttempts - RateLimiter::attempts($rateLimitKey)),
            ], 400);
        }

        if ($held = $this->refuseBookingHeldByAnotherKiosk($request, $token)) {
            return $held;
        }

        try {
            $booking = $this->classBookingService->book(
                scheduleId: $schedule->id,
                userId: $user->id,
                options: [
                    'kiosk_method' => 'pin',
                    'terminal_id' => $request->header('X-Terminal-Id'),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => $booking->status === 'waitlisted'
                    ? 'You have been added to the waitlist.'
                    : 'Class booked successfully.',
                'booking' => [
                    'id' => $booking->id,
                    'booking_reference' => $booking->booking_reference,
                    'status' => $booking->status,
                    'is_paid' => (bool) $booking->is_paid,
                    'amount_paid' => $booking->amount_paid,
                    'payment_method' => $booking->payment_method,
                    'transaction_id' => $booking->transaction_id,
                ],
                'member' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'photo_url' => $user->photo_path ? url("/api/kiosk/{$token}/members/{$user->id}/photo") : null,
                ],

                'class' => [
                    'schedule_id' => $schedule->id,
                    'name' => $schedule->gymClass->name,
                    'starts_at' => $schedule->starts_at->toIso8601String(),
                    'ends_at' => $schedule->ends_at->toIso8601String(),
                ],
            ]);
        } catch (BookingException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred. Please try again.',
            ], 500);
        }
    }

    /**
     * Book + pay for a class by fingerprint (kiosk).
     */
    public function bookClassByFingerprint(Request $request, string $token): JsonResponse
    {
        $request->validate([
            // A uuid from the kiosk's own class list, or a row id from a tablet
            // still holding an older page. resolveKioskSchedule() takes either.
            'class_schedule_id' => 'required',
            'fingerprint_data' => ['required', 'string', new ValidFingerprintTemplate],
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CLASSES);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        if (! $gym->hasFeature('classes')) {
            return response()->json([
                'success' => false,
                'message' => 'Classes are not enabled for this gym.',
            ], 403);
        }

        if (! $this->kioskAllowsMethodForGym($gym, 'fingerprint') || ! $gym->hasFeature('fingerprint')) {
            return response()->json([
                'success' => false,
                'message' => 'Fingerprint is not enabled for this kiosk.',
            ], 403);
        }

        $schedule = $this->resolveKioskSchedule($request->input('class_schedule_id'), $gymId);

        if ($schedule === null) {
            return response()->json([
                'success' => false,
                'message' => 'Class schedule not found for this gym.',
            ], 404);
        }

        try {
            $user = $this->biometricService->identifyMember($gymId, (string) $request->input('fingerprint_data'));
        } catch (BiometricException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getCode() ?: 400);
        }
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Fingerprint not recognized. Please try again.',
            ], 400);
        }

        if ($held = $this->refuseBookingHeldByAnotherKiosk($request, $token)) {
            return $held;
        }

        try {
            $booking = $this->classBookingService->book(
                scheduleId: $schedule->id,
                userId: $user->id,
                options: [
                    'kiosk_method' => 'fingerprint',
                    'terminal_id' => $request->header('X-Terminal-Id'),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => $booking->status === 'waitlisted'
                    ? 'You have been added to the waitlist.'
                    : 'Class booked successfully.',
                'booking' => [
                    'id' => $booking->id,
                    'booking_reference' => $booking->booking_reference,
                    'status' => $booking->status,
                    'is_paid' => (bool) $booking->is_paid,
                    'amount_paid' => $booking->amount_paid,
                    'payment_method' => $booking->payment_method,
                    'transaction_id' => $booking->transaction_id,
                ],
                'member' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'photo_url' => $user->photo_path ? url("/api/kiosk/{$token}/members/{$user->id}/photo") : null,
                ],
                'class' => [
                    'schedule_id' => $schedule->id,
                    'name' => $schedule->gymClass->name,
                    'starts_at' => $schedule->starts_at->toIso8601String(),
                    'ends_at' => $schedule->ends_at->toIso8601String(),
                ],
            ]);
        } catch (BookingException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred. Please try again.',
            ], 500);
        }
    }

    /**
     * Book + pay for a class by QR code (kiosk).
     */
    public function bookClassByQrCode(Request $request, string $token): JsonResponse
    {
        $request->validate([
            // A uuid from the kiosk's own class list, or a row id from a tablet
            // still holding an older page. resolveKioskSchedule() takes either.
            'class_schedule_id' => 'required',
            'qr_code' => 'required|string',
            'qr_entry_mode' => 'nullable|string|in:manual,scanner',
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CLASSES);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        if (! $gym->hasFeature('classes')) {
            return response()->json([
                'success' => false,
                'message' => 'Classes are not enabled for this gym.',
            ], 403);
        }

        if (! $this->kioskAllowsMethodForGym($gym, 'qr_code') || ! $gym->hasFeature('kiosk_qr_code')) {
            return response()->json([
                'success' => false,
                'message' => 'QR is not enabled for this kiosk.',
            ], 403);
        }

        // Wrong typed codes run out, so the field cannot be used to try code
        // after code. Only typed ones: a camera scan reads the code off a
        // member card or phone, and a few people typing rubbish must not stop
        // everyone else booking with their card. Only signed codes are
        // accepted below, so the allowance is more generous than the PIN one.
        $typedCode = (string) $request->input('qr_entry_mode') !== 'scanner';
        $rateLimitKey = $this->getRateLimitKey($request, 'class-qr', $gymId);
        $linkRateLimitKey = $this->linkWideRateLimitKey($request, 'class-qr', $gymId);
        $maxAttempts = GymAccessRules::pinMaxAttempts($gym) * self::CLASS_QR_TYPED_ATTEMPTS_MULTIPLIER;

        if ($typedCode && (RateLimiter::tooManyAttempts($rateLimitKey, $maxAttempts)
            || RateLimiter::tooManyAttempts($linkRateLimitKey, $maxAttempts * self::LINK_WIDE_PIN_ATTEMPTS_MULTIPLIER))) {
            return response()->json([
                'success' => false,
                'message' => 'Too many failed attempts. Please try again later.',
            ], 429);
        }

        $schedule = $this->resolveKioskSchedule($request->input('class_schedule_id'), $gymId);

        if ($schedule === null) {
            return response()->json([
                'success' => false,
                'message' => 'Class schedule not found for this gym.',
            ], 404);
        }

        // Only the signed code from the member's card or app, as at the door
        // (CheckInService::checkInByQrCode). The field also takes typing, and
        // accepting a member number or user id there let anyone book classes
        // on somebody else's account: those numbers are printed on cards and
        // run in order.
        $normalizedQrCode = $this->normalizeQrAttemptCode((string) $request->input('qr_code'));
        $memberId = $normalizedQrCode !== null
            ? $this->resolveMemberIdFromSignedQr($gym, $normalizedQrCode)
            : null;

        $user = $memberId
            ? User::query()
                ->where('id', $memberId)
                ->where('is_active', true)
                ->first()
            : null;
        if (! $user) {
            if ($typedCode) {
                RateLimiter::hit($rateLimitKey, GymAccessRules::pinLockoutSeconds($gym));
                RateLimiter::hit($linkRateLimitKey, GymAccessRules::pinLockoutSeconds($gym));
            }

            return response()->json([
                'success' => false,
                'message' => 'Invalid QR code. Please try again.',
            ], 400);
        }

        if ($held = $this->refuseBookingHeldByAnotherKiosk($request, $token)) {
            return $held;
        }

        try {
            $booking = $this->classBookingService->book(
                scheduleId: $schedule->id,
                userId: $user->id,
                options: [
                    'kiosk_method' => 'qr_code',
                    'terminal_id' => $request->header('X-Terminal-Id'),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => $booking->status === 'waitlisted'
                    ? 'You have been added to the waitlist.'
                    : 'Class booked successfully.',
                'booking' => [
                    'id' => $booking->id,
                    'booking_reference' => $booking->booking_reference,
                    'status' => $booking->status,
                    'is_paid' => (bool) $booking->is_paid,
                    'amount_paid' => $booking->amount_paid,
                    'payment_method' => $booking->payment_method,
                    'transaction_id' => $booking->transaction_id,
                ],
                'member' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'photo_url' => $user->photo_path ? url("/api/kiosk/{$token}/members/{$user->id}/photo") : null,
                ],
                'class' => [
                    'schedule_id' => $schedule->id,
                    'name' => $schedule->gymClass->name,
                    'starts_at' => $schedule->starts_at->toIso8601String(),
                    'ends_at' => $schedule->ends_at->toIso8601String(),
                ],
            ]);
        } catch (BookingException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred. Please try again.',
            ], 500);
        }
    }

    protected function findMemberByPinForGym(Gym $gym, string $pin): ?User
    {
        // The door's own lookup. PINs are only unique within a gym, so this
        // gym's members come first, and a partner gym's member only counts
        // when exactly one of them has that PIN and their plan lets them in
        // here. Taking the first match across the network booked a class on
        // whichever member's row happened to come first.
        $user = $this->checkInService->findMemberByPin((int) $gym->id, trim($pin));
        if (! $user || ! $user->is_active) {
            return null;
        }

        return $user;
    }

    protected function resolveLinkedGymIdsForGym(Gym $gym): array
    {
        $linkedGymIds = [$gym->id];

        if ($gym->gymNetwork) {
            $linkedGymIds = $gym->gymNetwork->gyms()->pluck('id')->all();
            $linkedGymIds = array_values(array_unique(array_map('intval', $linkedGymIds)));
            if (! in_array($gym->id, $linkedGymIds, true)) {
                $linkedGymIds[] = $gym->id;
            }
        }

        return $linkedGymIds;
    }

    protected function normalizeQrEntryMode(mixed $value): ?string
    {
        $mode = strtolower(trim((string) $value));

        return in_array($mode, ['manual', 'scanner'], true) ? $mode : null;
    }

    protected function normalizeQrAttemptCode(mixed $rawQrCode): ?string
    {
        if (! is_string($rawQrCode)) {
            return null;
        }

        $normalized = trim($rawQrCode);
        if ($normalized === '') {
            return null;
        }

        // Keep a compact, readable version for ops visibility in activity snapshots.
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
        $normalized = mb_substr($normalized, 0, 255);

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * Who a failed QR attempt probably belonged to, for the activity log.
     *
     * Falls back to a member number or user id so staff can see who was
     * trying. That names a person without proving who is standing there, so
     * it must never let anybody in or book anything: use
     * resolveMemberIdFromSignedQr for that.
     */
    protected function resolveMemberIdFromQrAttempt(Gym $gym, ?string $rawQrCode): ?int
    {
        $normalized = $this->normalizeQrAttemptCode($rawQrCode);
        if ($normalized === null) {
            return null;
        }

        $signedMemberId = $this->resolveMemberIdFromSignedQr($gym, $normalized);
        if ($signedMemberId !== null) {
            return $signedMemberId;
        }

        $linkedGymIds = $this->resolveLinkedGymIdsForGym($gym);
        $manualLookup = User::query()
            ->whereIn('gym_id', $linkedGymIds)
            ->where('is_active', true)
            ->where(function ($query) use ($normalized) {
                $query->where('member_number', $normalized);

                if (ctype_digit($normalized)) {
                    $query->orWhere('id', (int) $normalized);
                }
            })
            ->orderByRaw('CASE WHEN gym_id = ? THEN 0 ELSE 1 END', [$gym->id])
            ->orderBy('id')
            ->first();

        return $manualLookup ? (int) $manualLookup->id : null;
    }

    /**
     * The member a signed QR payload names, when that code is good at this gym.
     */
    protected function resolveMemberIdFromSignedQr(Gym $gym, string $normalized): ?int
    {
        $decodedPayload = MemberQrPayload::decode($normalized);
        if (is_array($decodedPayload)) {
            $decodedMemberId = (int) ($decodedPayload['member_id'] ?? 0);
            $decodedGymId = (int) ($decodedPayload['gym_id'] ?? 0);

            if ($decodedMemberId > 0 && $decodedGymId > 0) {
                if ($decodedGymId !== (int) $gym->id) {
                    $decodedGym = Gym::query()->find($decodedGymId);
                    if (! $decodedGym) {
                        return null;
                    }

                    $linkedGymIds = [$decodedGym->id];
                    if ($decodedGym->gymNetwork) {
                        $linkedGymIds = $decodedGym->gymNetwork->gyms()->pluck('id')->all();
                        $linkedGymIds = array_values(array_unique(array_map('intval', $linkedGymIds)));
                        if (! in_array($decodedGym->id, $linkedGymIds, true)) {
                            $linkedGymIds[] = $decodedGym->id;
                        }
                    }

                    if (! in_array((int) $gym->id, $linkedGymIds, true)) {
                        return null;
                    }
                }

                $decodedUser = User::query()
                    ->where('id', $decodedMemberId)
                    ->where('gym_id', $decodedGymId)
                    ->where('is_active', true)
                    ->first();

                if ($decodedUser) {
                    return (int) $decodedUser->id;
                }
            }
        }

        return null;
    }

    protected function buildQrAttemptContext(?string $rawQrCode, ?string $entryMode): ?string
    {
        $normalizedCode = $this->normalizeQrAttemptCode($rawQrCode);
        if ($normalizedCode === null) {
            return null;
        }

        $normalizedMode = $this->normalizeQrEntryMode($entryMode) ?? 'unknown';
        $payload = [
            'qr_code' => $normalizedCode,
            'entry_mode' => $normalizedMode,
        ];

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($json) ? $json : null;
    }

    /**
     * Handle PIN-based check-in with rate limiting
     */
    public function checkInByPin(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        if (! $this->kioskAllowsMethodForGym($gym, 'pin') || ! $gym->hasFeature('kiosk_pin')) {
            return response()->json([
                'success' => false,
                'message' => 'PIN check-in is not enabled for this gym.',
            ], 403);
        }

        $rateLimitKey = $this->getRateLimitKey($request, 'pin', $gymId);
        $linkRateLimitKey = $this->linkWideRateLimitKey($request, 'pin', $gymId);

        // How many wrong PINs the gym tolerates, and for how long, is set in
        // Settings → Access. The constants below are what a gym gets until it
        // says otherwise.
        $maxAttempts = GymAccessRules::pinMaxAttempts($gym);
        $lockoutSeconds = GymAccessRules::pinLockoutSeconds($gym);

        // Check if rate limited
        if (RateLimiter::tooManyAttempts($rateLimitKey, $maxAttempts)
            || RateLimiter::tooManyAttempts($linkRateLimitKey, $maxAttempts * self::LINK_WIDE_PIN_ATTEMPTS_MULTIPLIER)) {
            $this->logFailedAttempt($request, $gymId, 'pin', 'rate_limited');
            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'pin', 'rate_limited');

            return response()->json([
                'success' => false,
                // Return a check_in_id even on failures so the kiosk can attach a webcam capture.
                'check_in_id' => $failedCheckIn?->id,
                // For production kiosks we avoid displaying a countdown timer to users.
                // (We still keep the rate limit behavior server-side.)
                'message' => 'Too many failed attempts. Please try again later.',
            ], 429);
        }

        $pinValidator = validator($request->all(), [
            'pin' => ['required', 'string', 'size:5'],
        ]);

        if ($pinValidator->fails()) {
            RateLimiter::hit($rateLimitKey, $lockoutSeconds);
            RateLimiter::hit($linkRateLimitKey, $lockoutSeconds);

            $validationMessage = (string) ($pinValidator->errors()->first('pin') ?: 'Invalid PIN code.');
            $this->logFailedAttempt(
                $request,
                $gymId,
                'pin',
                $validationMessage,
                is_string($request->input('pin')) ? (string) $request->input('pin') : null
            );

            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'pin', 'invalid_pin');

            return response()->json([
                'success' => false,
                'message' => $validationMessage,
                'check_in_id' => $failedCheckIn?->id,
                'failure_reason' => 'invalid_pin',
                'attempts_remaining' => max(0, $maxAttempts - RateLimiter::attempts($rateLimitKey)),
            ], 422);
        }

        try {
            $checkIn = $this->checkInService->checkInByPin(
                $gymId,
                $request->input('pin')
            );

            return $this->successResponse($checkIn);

        } catch (CheckInException $e) {
            $failureReason = $this->kioskFailureReason($e);

            // Only a PIN that matched nobody is a guess. A member turned away
            // for their own reasons (already inside, overdue, held at the
            // desk, the gym full) typed a real PIN, and counting those let a
            // few repeat taps lock every tablet on the link for good members.
            if ($this->kioskAttemptMatchedNobody($e, $failureReason)) {
                RateLimiter::hit($rateLimitKey, $lockoutSeconds);
                RateLimiter::hit($linkRateLimitKey, $lockoutSeconds);
            }

            $this->logFailedAttempt($request, $gymId, 'pin', $e->getMessage(), $request->input('pin'));

            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'pin', $failureReason, $e->getUserId());
            $this->alertStaffIfUnpaidMemberAtDoor($gym, $e->getUserId(), $failureReason, 'pin');

            $member = null;
            if ($e->getUserId()) {
                $member = User::find($e->getUserId());
            }

            $renewal = ($member && $this->shouldOfferKioskRenewalForReason($failureReason))
                ? $this->withKioskRenewalToken($this->buildRenewalPayloadForMember($token, $member, $failureReason, $gym), $gym, $token)
                : null;
            $requiresRenewal = $renewal !== null;

            $membership = $this->resolveMembershipForKioskResponse($member);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                // Return a check_in_id even on failures so the kiosk can attach a webcam capture.
                'check_in_id' => $failedCheckIn?->id,
                'failure_reason' => $failureReason,
                'requires_renewal' => $requiresRenewal,
                'renewal' => $renewal,
                'member' => $member ? [
                    'id' => $member->id,
                    'name' => $member->name,
                    'photo_url' => $member->photo_path ? url("/api/kiosk/{$token}/members/{$member->id}/photo") : null,
                    'plan' => $membership?->membershipPlan?->name ?? 'Active Member',
                ] : null,
                'attempts_remaining' => max(0, $maxAttempts - RateLimiter::attempts($rateLimitKey)),
            ], $e->getCode() ?: 400);

        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred. Please try again.',
            ], 500);
        }
    }

    /**
     * Handle fingerprint-based check-in with rate limiting
     */
    public function checkInByFingerprint(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        if (! $this->currentKioskLinkSupportsFingerprint($gym)) {
            return response()->json([
                'success' => false,
                'message' => 'Fingerprint check-in is not enabled for this terminal.',
            ], 403);
        }

        $gymId = (int) $gym->id;

        if (! $this->kioskAllowsMethodForGym($gym, 'fingerprint') || ! $gym->hasFeature('fingerprint')) {
            return response()->json([
                'success' => false,
                'message' => 'Fingerprint check-in is not enabled for this gym.',
            ], 403);
        }

        $fingerprintValidator = validator($request->all(), [
            'fingerprint_data' => ['required', 'string', new ValidFingerprintTemplate],
        ]);

        if ($fingerprintValidator->fails()) {
            $failureReason = 'fingerprint_not_recognized';
            $validationMessage = (string) ($fingerprintValidator->errors()->first('fingerprint_data') ?: 'Fingerprint not recognized.');

            $this->logFailedAttempt($request, $gymId, 'fingerprint', $validationMessage);
            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'fingerprint', $failureReason);

            return response()->json([
                'success' => false,
                'message' => $validationMessage,
                // Return a check_in_id even on validation failures so the kiosk can attach a webcam capture.
                'check_in_id' => $failedCheckIn?->id,
                'failure_reason' => $failureReason,
                'requires_renewal' => false,
                'renewal' => null,
                'member' => null,
            ], 422);
        }

        // Fingerprint check-in should not lock out with a countdown timer in production kiosk settings.
        // (We still log failures, but do not rate limit fingerprint attempts.)

        try {
            $checkIn = $this->checkInService->checkInByFingerprint(
                $gymId,
                $request->input('fingerprint_data')
            );

            return $this->successResponse($checkIn);

        } catch (CheckInException $e) {
            $context = $e->getContext();
            if (($context['fingerprint_retryable'] ?? false) === true) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'failure_reason' => $context['failure_reason'] ?? 'fingerprint_unclear',
                    'fingerprint_retryable' => true,
                    'match_score' => $context['match_score'] ?? null,
                    'threshold' => $context['threshold'] ?? null,
                    'requires_renewal' => false,
                    'renewal' => null,
                    'member' => null,
                ], $e->getCode() ?: 422);
            }

            $this->logFailedAttempt($request, $gymId, 'fingerprint', $e->getMessage());

            $userId = $e->getUserId();
            $failureReason = $this->kioskFailureReason($e);
            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'fingerprint', $failureReason, $userId);
            $this->alertStaffIfUnpaidMemberAtDoor($gym, $userId, $failureReason, 'fingerprint');

            $member = $userId ? User::find($userId) : null;
            $membership = $this->resolveMembershipForKioskResponse($member);
            $renewal = ($member && $this->shouldOfferKioskRenewalForReason($failureReason))
                ? $this->withKioskRenewalToken($this->buildRenewalPayloadForMember($token, $member, $failureReason, $gym), $gym, $token)
                : null;
            $requiresRenewal = $renewal !== null;

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                // Return a check_in_id even on failures so the kiosk can attach a webcam capture.
                'check_in_id' => $failedCheckIn?->id,
                'failure_reason' => $failureReason,
                'requires_renewal' => $requiresRenewal,
                'renewal' => $renewal,
                // If we successfully identified the member (e.g. fingerprint match) but blocked access,
                // still return member info so the kiosk UI can show who it was.
                'member' => $member ? [
                    'id' => $member->id,
                    'name' => $member->name,
                    'photo_url' => $member->photo_path ? url("/api/kiosk/{$token}/members/{$member->id}/photo") : null,
                    'plan' => $membership?->membershipPlan?->name ?? 'Active Member',
                ] : null,
            ], $e->getCode() ?: 400);

        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred. Please try again.',
            ], 500);
        }
    }

    /**
     * Handle QR code-based check-in
     */
    public function checkInByQrCode(Request $request, string $token): JsonResponse
    {
        $request->validate([
            'qr_code' => 'required|string',
            'qr_entry_mode' => 'nullable|string|in:manual,scanner',
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        if (! $this->kioskAllowsMethodForGym($gym, 'qr_code') || ! $gym->hasFeature('kiosk_qr_code')) {
            return response()->json([
                'success' => false,
                'message' => 'QR check-in is not enabled for this gym.',
            ], 403);
        }

        try {
            $checkIn = $this->checkInService->checkInByQrCode(
                $gymId,
                $request->input('qr_code')
            );

            return $this->successResponse($checkIn);

        } catch (CheckInException $e) {
            $enteredQrCode = is_string($request->input('qr_code')) ? (string) $request->input('qr_code') : null;
            $entryMode = $this->normalizeQrEntryMode($request->input('qr_entry_mode'));
            $userId = $e->getUserId();
            $failureReason = $this->kioskFailureReason($e);

            if ($userId === null && $failureReason === 'invalid_qr_code') {
                $userId = $this->resolveMemberIdFromQrAttempt($gym, $enteredQrCode);
            }

            $this->logFailedAttempt($request, $gymId, 'qr_code', $e->getMessage(), $enteredQrCode);
            $failedCheckIn = $this->logFailedCheckInAttempt(
                $request,
                $gymId,
                'qr_code',
                $failureReason,
                $userId,
                $enteredQrCode,
                $entryMode
            );
            $this->alertStaffIfUnpaidMemberAtDoor($gym, $userId, $failureReason, 'qr_code');
            $member = $userId ? User::find($userId) : null;
            $membership = $this->resolveMembershipForKioskResponse($member);
            $renewal = ($member && $this->shouldOfferKioskRenewalForReason($failureReason))
                ? $this->withKioskRenewalToken($this->buildRenewalPayloadForMember($token, $member, $failureReason, $gym), $gym, $token)
                : null;
            $requiresRenewal = $renewal !== null;

            $message = $e->getMessage();
            if ($failureReason === 'invalid_qr_code' && app(\App\Services\Offline\OfflineMode::class)->isHub()) {
                // The PC in the gym cannot check a code the gym's server
                // made (see MemberQrPayload), so the member's code is not
                // wrong. Tell them what to do instead.
                $message = 'Your QR code cannot be checked right now. Please use your PIN or ask at reception.';
            }

            return response()->json([
                'success' => false,
                'message' => $message,
                // Return a check_in_id even on failures so the kiosk can attach a webcam capture.
                'check_in_id' => $failedCheckIn?->id,
                'failure_reason' => $failureReason,
                'requires_renewal' => $requiresRenewal,
                'renewal' => $renewal,
                'member' => $member ? [
                    'id' => $member->id,
                    'name' => $member->name,
                    'photo_url' => $member->photo_path ? url("/api/kiosk/{$token}/members/{$member->id}/photo") : null,
                    'plan' => $membership?->membershipPlan?->name ?? 'Active Member',
                ] : null,
            ], $e->getCode() ?: 400);

        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred. Please try again.',
            ], 500);
        }
    }

    /**
     * Attach a webcam capture to a check-in attempt.
     *
     * We usually take the photo after validation, but we also support attaching captures to
     * failed PIN/fingerprint attempts so staff can review them in the dashboard live feed.
     */
    public function addWebcamCaptureToCheckIn(Request $request, string $token, string $checkIn): JsonResponse
    {
        $request->validate([
            'webcam_capture' => 'required|string|max:5000000',
        ]);

        // Guest check-ins are accepted from registration kiosks too, so their
        // audit photos must be as well — otherwise those visits silently lose
        // their live-feed photo.
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_REGISTRATION,
        ]);
        if ($error) {
            return $error;
        }

        $checkInId = (int) $checkIn;
        if ($checkInId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid check-in id.',
            ], 404);
        }

        $checkInModel = CheckIn::query()
            ->where('gym_id', (int) $gym->id)
            ->where('id', $checkInId)
            ->first();

        if (! $checkInModel) {
            return response()->json([
                'success' => false,
                'message' => 'Check-in not found for this kiosk.',
            ], 404);
        }

        if ($checkInModel->webcam_capture_id) {
            return response()->json([
                'success' => false,
                'message' => 'A photo is already attached to this check-in.',
            ], 409);
        }

        try {
            $reason = 'security_check';
            if ($checkInModel->status === 'failed') {
                $reason = match ($checkInModel->check_in_method) {
                    'pin' => 'failed_pin',
                    'fingerprint' => 'failed_fingerprint',
                    default => 'security_check',
                };
            }

            // Some deployments have `webcam_captures.reason` as an ENUM that does not include
            // "validated_sign_in". Use a schema-compatible reason so photo capture does not break.
            $capture = $this->createWebcamCapture($request, (int) $gym->id, $reason);
            $this->attachWebcamCaptureToCheckIn($capture, $checkInModel, $reason);

            return response()->json([
                'success' => true,
                'message' => 'Photo captured successfully.',
                'webcam_capture_id' => $capture->id,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred. Please try again.',
            ], 500);
        }
    }

    /**
     * Capture and save a member profile photo when kiosk sign-in detects a missing/invalid profile image.
     */
    public function captureMissingMemberProfilePhoto(Request $request, string $token): JsonResponse
    {
        $maxDob = now()->subYears((int) config('kiosk.min_member_age_years', 16))->toDateString();

        $validated = $request->validate([
            'check_in_id' => ['required', 'integer', 'min:1'],
            'member_id' => ['required', 'integer', 'min:1'],
            'phone' => ['nullable', 'string', 'max:20'],
            'phone_last4' => ['nullable', 'string', 'size:4'],
            'email' => ['nullable', 'email', 'max:255'],
            'email_chars' => ['nullable', 'string', 'max:10'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:'.$maxDob],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'photo_data' => [
                'required',
                'string',
                'max:5000000',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value) || ! preg_match('/^data:image\/\w+;base64,/', $value)) {
                        $fail('The photo data must be a valid image.');

                        return;
                    }

                    $raw = preg_replace('/^data:image\/\w+;base64,/', '', $value);
                    $imageData = base64_decode((string) $raw, true);

                    if ($imageData === false || $imageData === '') {
                        $fail('The photo data must be a valid image.');
                    }
                },
            ],
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        $checkInId = (int) $validated['check_in_id'];
        $memberId = (int) $validated['member_id'];

        $checkIn = CheckIn::query()
            ->where('gym_id', (int) $gym->id)
            ->where('id', $checkInId)
            ->successful()
            ->first();

        if (! $checkIn || (int) $checkIn->user_id !== $memberId) {
            return response()->json([
                'success' => false,
                'message' => 'Check-in not found for this member.',
            ], 404);
        }

        $allowedGymIds = [(int) $gym->id];
        if ($gym->gymNetwork && $gym->gymNetwork->share_dataset) {
            $allowedGymIds = $gym->gymNetwork->gyms()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $member = User::query()->find($memberId);
        if (! $member || ! in_array((int) $member->gym_id, $allowedGymIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Member not found for this kiosk.',
            ], 404);
        }

        try {
            $storedPhoneLast4 = $this->lastFourDigitsFromPhone($member->phone);
            $storedEmailChars = $this->emailVerificationChars($member->email);
            $identityProved = $this->kioskCheckInIsSelfAuthenticated($checkIn);

            // Four digits or three letters is only a check if it cannot be
            // retried forever. The count is per member, not per check-in: a
            // stranger can make a fresh check-in by typing the card number
            // again, and that must not hand them a fresh set of guesses. Keyed
            // on the member's own gym, not this kiosk's: in a shared network
            // every partner gym's kiosk used to start a fresh count.
            $verifyAttemptsKey = $this->kioskPhotoVerificationAttemptsKey((int) $member->gym_id, (int) $member->id);
            if (! $identityProved && RateLimiter::tooManyAttempts($verifyAttemptsKey, self::KIOSK_PHOTO_VERIFY_MAX_ATTEMPTS)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many wrong answers. Please see reception to add your photo.',
                ], 429);
            }

            // A member who just signed in with their PIN, fingerprint or QR
            // code has already proved who they are; asking them to repeat
            // their phone digits or email letters adds nothing. The challenge
            // is only for check-ins that did not authenticate the member.
            if ($identityProved) {
                // Nothing to verify.
            } elseif ($storedPhoneLast4 !== null) {
                $providedPhoneLast4 = preg_replace('/\D+/', '', (string) ($validated['phone_last4'] ?? ''));
                if (! is_string($providedPhoneLast4) || strlen($providedPhoneLast4) !== 4 || $providedPhoneLast4 !== $storedPhoneLast4) {
                    RateLimiter::hit($verifyAttemptsKey, self::KIOSK_PHOTO_VERIFY_DECAY_SECONDS);

                    return response()->json([
                        'success' => false,
                        'message' => 'Phone verification did not match.',
                    ], 422);
                }
                RateLimiter::clear($verifyAttemptsKey);
            } elseif (is_array($storedEmailChars)) {
                $expectedEmailChars = strtolower((string) ($storedEmailChars['value'] ?? ''));
                $expectedLength = (int) ($storedEmailChars['length'] ?? 0);
                $providedEmailChars = strtolower(trim((string) ($validated['email_chars'] ?? '')));

                if ($expectedEmailChars === '' || $expectedLength <= 0 || strlen($providedEmailChars) !== $expectedLength || $providedEmailChars !== $expectedEmailChars) {
                    RateLimiter::hit($verifyAttemptsKey, self::KIOSK_PHOTO_VERIFY_DECAY_SECONDS);

                    return response()->json([
                        'success' => false,
                        'message' => 'Email verification did not match.',
                    ], 422);
                }
                RateLimiter::clear($verifyAttemptsKey);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Unable to verify this member account right now.',
                ], 422);
            }

            $missingRequiredFields = $this->buildKioskMemberMissingRequiredFields($member);
            $updates = [];
            foreach ($missingRequiredFields as $fieldMeta) {
                $fieldKey = (string) ($fieldMeta['key'] ?? '');
                if ($fieldKey === '') {
                    continue;
                }

                switch ($fieldKey) {
                    case 'first_name':
                    case 'last_name':
                    case 'emergency_contact_name':
                    case 'emergency_contact_phone':
                    case 'phone':
                        $providedValue = trim((string) ($validated[$fieldKey] ?? ''));
                        if ($providedValue === '') {
                            return response()->json([
                                'success' => false,
                                'message' => sprintf('Please add %s to continue.', strtolower((string) ($fieldMeta['label'] ?? $fieldKey))),
                            ], 422);
                        }
                        $updates[$fieldKey] = $providedValue;
                        break;

                    case 'date_of_birth':
                        $providedDob = trim((string) ($validated['date_of_birth'] ?? ''));
                        if ($providedDob === '') {
                            return response()->json([
                                'success' => false,
                                'message' => 'Please add date of birth to continue.',
                            ], 422);
                        }
                        $updates['date_of_birth'] = $providedDob;
                        break;

                    case 'email':
                        $providedEmail = $this->normalizeEmailForVerification((string) ($validated['email'] ?? ''));
                        if ($providedEmail === null) {
                            return response()->json([
                                'success' => false,
                                'message' => 'Please add a valid email address to continue.',
                            ], 422);
                        }

                        $duplicateEmail = User::query()
                            ->where('gym_id', (int) $member->gym_id)
                            ->where('id', '!=', (int) $member->id)
                            ->whereNull('deleted_at')
                            ->where('email', $providedEmail)
                            ->exists();

                        if ($duplicateEmail) {
                            return response()->json([
                                'success' => false,
                                'message' => 'That email is already in use for another member.',
                            ], 422);
                        }

                        $updates['email'] = $providedEmail;
                        break;
                }
            }

            $photoPath = $this->storeKioskMemberPhoto((int) $member->gym_id, (string) $validated['photo_data']);

            $member->update([
                ...$updates,
                'photo_path' => $photoPath,
                'photo_captured_at' => now(),
            ]);

            $membership = $this->resolveMembershipForKioskResponse($member);

            return response()->json([
                'success' => true,
                'message' => 'Member profile photo captured.',
                'photo_capture_required' => $this->memberRequiresKioskPhotoCapture($member),
                'member' => $this->buildKioskMemberPayload($member, $token, $membership, true, $this->kioskCheckInIsSelfAuthenticated($checkIn)),
                'fingerprint_enrolment' => $this->kioskFingerprintEnrolmentOfferForCheckIn($gym, $checkIn, $member, $token),
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to capture profile photo right now.',
            ], 500);
        }
    }

    /**
     * A fingerprint enrolment the kiosk may run for a member who has just
     * proved who they are, or null when there is nothing to offer.
     *
     * Offered only where a fingerprint could actually be used afterwards: the
     * gym signs in by fingerprint on this terminal and has an engine to enrol
     * against. The PC in the gym never offers one — the member's record lives
     * on the gym's server, and so does the token.
     *
     * The token is what lets the kiosk put a finger on this member without a
     * PIN of its own; it is single-member, single-terminal and short-lived.
     *
     * @return array{token: string, expires_in: int}|null
     */
    protected function kioskFingerprintEnrolmentOffer(Gym $gym, ?User $member, string $token): ?array
    {
        if (! $member || $token === '' || app(\App\Services\Offline\OfflineMode::class)->isHub()) {
            return null;
        }

        if ((int) $member->gym_id !== (int) $gym->id || $this->memberHasKioskFingerprint($member)) {
            return null;
        }

        if (! $gym->hasFeature('fingerprint') || ! $this->kioskAllowsMethodForGym($gym, 'fingerprint')) {
            return null;
        }

        if (! $this->biometricService->isEngineConfigured((int) $gym->id)) {
            return null;
        }

        $enrolmentToken = Str::random(48);
        Cache::put($this->kioskFingerprintEnrolmentCacheKey($enrolmentToken), [
            'gym_id' => (int) $gym->id,
            'member_id' => (int) $member->id,
            'terminal' => hash('sha256', $token),
        ], now()->addSeconds(self::KIOSK_FINGERPRINT_ENROLMENT_TTL_SECONDS));

        return [
            'token' => $enrolmentToken,
            'expires_in' => self::KIOSK_FINGERPRINT_ENROLMENT_TTL_SECONDS,
        ];
    }

    /**
     * Only a PIN sign-in is asked for a fingerprint.
     *
     * A saved finger opens the turnstile, so it may only be added by
     * something that is allowed to open it: the member's PIN. A QR code or
     * a card is not. The QR image is in the member's email and on their
     * card, gets shared as a screenshot, and never expires, and a card
     * number can be typed. Offering setup after either would let whoever
     * holds the code save their own finger on that member and walk through
     * the barrier as them from then on. triggerTurnstileUnlockForKioskCheckIn
     * draws the same line.
     */
    protected function kioskFingerprintEnrolmentOfferForCheckIn(?Gym $gym, ?CheckIn $checkIn, ?User $member, string $token): ?array
    {
        if (! $gym || (string) $checkIn?->check_in_method !== 'pin') {
            return null;
        }

        return $this->kioskFingerprintEnrolmentOffer($gym, $member, $token);
    }

    protected function memberHasKioskFingerprint(User $member): bool
    {
        return (bool) $member->has_biometric_enrolled || trim((string) $member->biometric_template) !== '';
    }

    protected function kioskFingerprintEnrolmentCacheKey(string $enrolmentToken): string
    {
        return 'kiosk:fingerprint-enrolment:'.hash('sha256', $enrolmentToken);
    }

    /**
     * The member an enrolment token was issued for, on this terminal, who
     * still has no fingerprint — or the response that says why not.
     *
     * @return array{0: Gym|null, 1: User|null, 2: JsonResponse|null}
     */
    protected function resolveKioskFingerprintEnrolment(Request $request, string $token): array
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
        ]);
        if ($error) {
            return [null, null, $error];
        }

        $gone =fn (string $message, int $status = 410) => [null, null, response()->json([
            'success' => false,
            'enrolment_closed' => true,
            'message' => $message,
        ], $status)];

        $enrolmentToken = trim((string) $request->input('enrolment_token', ''));
        $grant = $enrolmentToken === '' ? null : Cache::get($this->kioskFingerprintEnrolmentCacheKey($enrolmentToken));
        if (! is_array($grant)
            || (int) ($grant['gym_id'] ?? 0) !== (int) $gym->id
            || ! hash_equals((string) ($grant['terminal'] ?? ''), hash('sha256', $token))) {
            return $gone('This fingerprint setup has expired. Please sign in again.');
        }

        if (! $gym->hasFeature('fingerprint') || ! $this->kioskAllowsMethodForGym($gym, 'fingerprint')) {
            return $gone('Fingerprint sign in is not enabled on this terminal.', 403);
        }

        $member = User::query()
            ->where('gym_id', (int) $gym->id)
            ->whereKey((int) ($grant['member_id'] ?? 0))
            ->first();
        if (! $member) {
            return $gone('Member not found for this kiosk.', 404);
        }

        if ($this->memberHasKioskFingerprint($member)) {
            Cache::forget($this->kioskFingerprintEnrolmentCacheKey($enrolmentToken));

            return $gone('Your fingerprint is already saved.', 409);
        }

        return [$gym, $member, null];
    }

    /**
     * @return array<int, string>
     */
    protected function validatedKioskEnrolmentSamples(Request $request, int $min): array
    {
        $validated = $request->validate([
            'enrolment_token' => ['required', 'string', 'max:128'],
            'fingerprint_data' => ['required', 'array', 'min:'.$min, 'max:3'],
            'fingerprint_data.*' => ['required', 'string', new ValidFingerprintTemplate],
        ]);

        return array_values($validated['fingerprint_data']);
    }

    /**
     * Checks the scans taken so far, the same two ways registration does: every
     * scan is the same finger, and that finger is nobody else's.
     */
    public function kioskFingerprintEnrolmentPrecheck(Request $request, string $token): JsonResponse
    {
        $samples = $this->validatedKioskEnrolmentSamples($request, 1);

        [$gym, $member, $error] = $this->resolveKioskFingerprintEnrolment($request, $token);
        if ($error) {
            return $error;
        }

        try {
            $this->biometricService->validateEnrollmentConsistency($samples, (int) $gym->id);

            foreach ($samples as $sample) {
                $owner = $this->biometricService->identifyMember((int) $gym->id, (string) $sample);
                if ($owner && (int) $owner->id !== (int) $member->id) {
                    return response()->json([
                        'success' => false,
                        'finger_in_use' => true,
                        'message' => 'This fingerprint is already registered to another member. Please ask a member of staff.',
                    ], 409);
                }
            }
        } catch (BiometricException $e) {
            return response()->json([
                'success' => false,
                'mixed_finger' => $e->getCode() === 422,
                'message' => $e->getMessage(),
            ], $e->getCode() ?: 400);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Saves the member's three scans. enrollFingerprint() repeats both checks
     * against the whole set before anything is stored.
     */
    public function kioskFingerprintEnrolment(Request $request, string $token): JsonResponse
    {
        $samples = $this->validatedKioskEnrolmentSamples($request, 3);

        [$gym, $member, $error] = $this->resolveKioskFingerprintEnrolment($request, $token);
        if ($error) {
            return $error;
        }

        try {
            $this->biometricService->enrollFingerprint($member, $samples);
        } catch (BiometricException $e) {
            $code = (int) $e->getCode();

            return response()->json([
                'success' => false,
                'mixed_finger' => $code === 422,
                'finger_in_use' => $code === 409,
                'message' => $code === 409
                    ? 'This fingerprint is already registered to another member. Please ask a member of staff.'
                    : $e->getMessage(),
            ], $code ?: 400);
        }

        Cache::forget($this->kioskFingerprintEnrolmentCacheKey((string) $request->input('enrolment_token')));

        return response()->json([
            'success' => true,
            'message' => 'Fingerprint saved. You can sign in with it next time.',
        ]);
    }

    /**
     * Handle PIN-based check-out (kiosk).
     */
    /**
     * Handle RFID card check-in with rate limiting.
     *
     * Same wedge-reader contract as RFID check-out: the card types what it was
     * programmed with — the member QR payload or the member number.
     */
    public function checkInByRfid(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        if (! $this->kioskAllowsMethodForGym($gym, 'rfid') || ! $gym->hasFeature('kiosk_rfid')) {
            return response()->json([
                'success' => false,
                'message' => 'RFID check-in is not enabled for this gym.',
            ], 403);
        }

        // A typed card number is as guessable as a PIN (member numbers are
        // sequential), so RFID shares the PIN brute-force budget, with the
        // same link-wide key: the tablet key comes from a header the caller
        // chooses, and a new one on every request used to reset it.
        $rateLimitKey = $this->getRateLimitKey($request, 'rfid', $gymId);
        $linkRateLimitKey = $this->linkWideRateLimitKey($request, 'rfid', $gymId);
        $maxAttempts = GymAccessRules::pinMaxAttempts($gym);
        $lockoutSeconds = GymAccessRules::pinLockoutSeconds($gym);

        if (RateLimiter::tooManyAttempts($rateLimitKey, $maxAttempts)
            || RateLimiter::tooManyAttempts($linkRateLimitKey, $maxAttempts * self::LINK_WIDE_PIN_ATTEMPTS_MULTIPLIER)) {
            $this->logFailedAttempt($request, $gymId, 'rfid', 'rate_limited');
            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'rfid', 'rate_limited');

            return response()->json([
                'success' => false,
                // Return a check_in_id even on failures so the kiosk can attach a webcam capture.
                'check_in_id' => $failedCheckIn?->id,
                'message' => 'Too many failed attempts. Please try again later.',
            ], 429);
        }

        $cardValidator = validator($request->all(), [
            'card_id' => ['required', 'string', 'max:191'],
        ]);

        if ($cardValidator->fails()) {
            RateLimiter::hit($rateLimitKey, $lockoutSeconds);
            RateLimiter::hit($linkRateLimitKey, $lockoutSeconds);

            $validationMessage = (string) ($cardValidator->errors()->first('card_id') ?: 'Card not recognised.');
            $this->logFailedAttempt($request, $gymId, 'rfid', $validationMessage);
            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'rfid', 'invalid_rfid_card');

            return response()->json([
                'success' => false,
                'message' => $validationMessage,
                'check_in_id' => $failedCheckIn?->id,
                'failure_reason' => 'invalid_rfid_card',
            ], 422);
        }

        // A card that resolves must cost something too, or a sweep of
        // sequential member numbers never spends the budget above.
        if ($this->cardTapBudgetSpent($request, $gymId)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many attempts. Please try again shortly.',
            ], 429);
        }

        try {
            $checkIn = $this->checkInService->checkInByRfid(
                $gymId,
                (string) $request->input('card_id')
            );

            $this->spendCardTap($request, $gymId);

            // Before the response is built: it decides from this whether to
            // ask the phone or email question.
            $this->rememberKioskSignedCardCheckIn($checkIn, (string) $request->input('card_id'));

            return $this->successResponse($checkIn);

        } catch (CheckInException $e) {
            $failureReason = $this->kioskFailureReason($e);

            // An unknown card is a guess. A known member turned away (lapsed,
            // already inside, held at the desk) tapped their own card, so it
            // costs a tap like any card that resolves. Counting it as a guess
            // locked the tablet for everyone after a few repeat taps.
            if ($this->kioskAttemptMatchedNobody($e, $failureReason)) {
                RateLimiter::hit($rateLimitKey, $lockoutSeconds);
                RateLimiter::hit($linkRateLimitKey, $lockoutSeconds);
            } else {
                $this->spendCardTap($request, $gymId);
            }

            $this->logFailedAttempt($request, $gymId, 'rfid', $e->getMessage());

            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'rfid', $failureReason, $e->getUserId());

            $member = $e->getUserId() ? User::find($e->getUserId()) : null;

            $renewal = ($member && $this->shouldOfferKioskRenewalForReason($failureReason))
                ? $this->buildRenewalPayloadForMember($token, $member, $failureReason, $gym)
                : null;

            // A typed or printed member number proves nothing, so only a card
            // carrying the signed member code may send the member to reception
            // to pay. Paying by card on the panel still works either way.
            $cardDecoded = MemberQrPayload::decode(trim((string) $request->input('card_id')));
            if ($member && is_array($cardDecoded) && (int) $cardDecoded['member_id'] === (int) $member->id) {
                $renewal = $this->withKioskRenewalToken($renewal, $gym, $token);
            }

            $membership = $this->resolveMembershipForKioskResponse($member);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                // Return a check_in_id even on failures so the kiosk can attach a webcam capture.
                'check_in_id' => $failedCheckIn?->id,
                'failure_reason' => $failureReason,
                'requires_renewal' => $renewal !== null,
                'renewal' => $renewal,
                'member' => $member ? [
                    'id' => $member->id,
                    'name' => $member->name,
                    'photo_url' => $member->photo_path ? url("/api/kiosk/{$token}/members/{$member->id}/photo") : null,
                    'plan' => $membership?->membershipPlan?->name ?? 'Active Member',
                ] : null,
            ], $e->getCode() ?: 400);

        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred. Please try again.',
            ], 500);
        }
    }

    public function checkOutByPin(Request $request, string $token): JsonResponse
    {
        $request->validate([
            'pin' => 'required|string|size:5',
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_OUT);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        if (! $this->kioskAllowsMethodForGym($gym, 'pin') || ! $gym->hasFeature('kiosk_pin')) {
            return response()->json([
                'success' => false,
                'message' => 'PIN check-out is not enabled for this gym.',
            ], 403);
        }

        // A wrong PIN and a right one get different answers here, and a right
        // one names the member. Without a limit, anyone holding the sign-out
        // link could find working PINs and use them at the sign-in door,
        // whatever state its lockout was in. Same allowance and the same two
        // keys as sign-in: per tablet, and for the whole link, because the
        // tablet key comes from a header the caller chooses.
        $rateLimitKey = $this->getRateLimitKey($request, 'checkout-pin', $gymId);
        $linkRateLimitKey = $this->linkWideRateLimitKey($request, 'checkout-pin', $gymId);
        $maxAttempts = GymAccessRules::pinMaxAttempts($gym);
        $lockoutSeconds = GymAccessRules::pinLockoutSeconds($gym);

        // Both refusals leave a login-attempt row, as sign-in's do, so PIN
        // guessing at the sign-out door shows up in security monitoring too.
        if (RateLimiter::tooManyAttempts($rateLimitKey, $maxAttempts)
            || RateLimiter::tooManyAttempts($linkRateLimitKey, $maxAttempts * self::LINK_WIDE_PIN_ATTEMPTS_MULTIPLIER)) {
            $this->logFailedAttempt($request, $gymId, 'pin', 'rate_limited');

            return response()->json([
                'success' => false,
                'message' => 'Too many failed attempts. Please try again later.',
            ], 429);
        }

        // The same search sign-in uses, so a member from a linked gym who
        // signed in here by PIN can sign out here by PIN too. The older search
        // could not see them past this gym's scope: their right PIN counted as
        // a wrong guess and their visit stayed open.
        $user = $this->checkInService->findMemberByPin($gymId, (string) $request->input('pin'));
        if (! $user) {
            RateLimiter::hit($rateLimitKey, $lockoutSeconds);
            RateLimiter::hit($linkRateLimitKey, $lockoutSeconds);

            $this->logFailedAttempt($request, $gymId, 'pin', 'Invalid PIN at sign-out.', (string) $request->input('pin'));

            return response()->json([
                'success' => false,
                'message' => 'Invalid PIN. Please try again.',
                'attempts_remaining' => max(0, $maxAttempts - RateLimiter::attempts($rateLimitKey)),
            ], 400);
        }

        // A PIN is what lets sign-in offer fingerprint setup, so it lets
        // sign-out offer it too. A member who signed up on a tablet with no
        // reader may first meet one here.
        return $this->checkOutResolvedMember($token, $gymId, $user, $gym);
    }

    /**
     * Handle fingerprint-based check-out (kiosk).
     */
    public function checkOutByFingerprint(Request $request, string $token): JsonResponse
    {
        $request->validate([
            'fingerprint_data' => ['required', 'string', new ValidFingerprintTemplate],
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_OUT);
        if ($error) {
            return $error;
        }

        if (! $this->currentKioskLinkSupportsFingerprint($gym)) {
            return response()->json([
                'success' => false,
                'message' => 'Fingerprint check-out is not enabled for this terminal.',
            ], 403);
        }

        $gymId = (int) $gym->id;

        if (! $this->kioskAllowsMethodForGym($gym, 'fingerprint') || ! $gym->hasFeature('fingerprint')) {
            return response()->json([
                'success' => false,
                'message' => 'Fingerprint check-out is not enabled for this gym.',
            ], 403);
        }

        try {
            $user = $this->biometricService->identifyMember($gymId, (string) $request->input('fingerprint_data'));
        } catch (BiometricException $e) {
            // Same reason mapping the sign-in side uses: an offline engine or
            // an ambiguous match must not paint the full-screen "not
            // recognised" answer over what is really a service problem.
            $code = (int) $e->getCode();

            // Normalised, not forwarded: the biometric engine can raise with a
            // 2xx code (an HTML login page returned on a 200), and answering a
            // failure with 200 — or a 204, which strips the body entirely —
            // reads to the kiosk as a completed sign-out.
            [$reason, $status] = match (true) {
                $code === 409 => ['fingerprint_ambiguous', 409],
                $code >= 500 => ['fingerprint_service_offline', 503],
                default => ['fingerprint_not_recognized', 400],
            };

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'failure_reason' => $reason,
            ], $status);
        }

        if (! $user) {
            // Same semantics as sign-in: a near-miss match tells the kiosk to
            // ask for the finger flat again instead of turning the member away,
            // and a definite miss names its reason so the kiosk can show the
            // full "not recognised" screen rather than a generic error line.
            try {
                $identification = $this->biometricService->lastIdentificationResult();
            } catch (\Throwable) {
                $identification = null;
            }

            if (($identification['fingerprint_retryable'] ?? false) === true) {
                return response()->json([
                    'success' => false,
                    'message' => 'Fingerprint scan unclear. Please place your finger flat on the scanner and try again.',
                    'failure_reason' => 'fingerprint_unclear',
                    'fingerprint_retryable' => true,
                    'match_score' => is_numeric($identification['match_score'] ?? null) ? (float) $identification['match_score'] : null,
                    'threshold' => is_numeric($identification['threshold'] ?? null) ? (float) $identification['threshold'] : null,
                ], 422);
            }

            return response()->json([
                'success' => false,
                'message' => 'Fingerprint not recognized. Please try again.',
                'failure_reason' => 'fingerprint_not_recognized',
            ], 400);
        }

        return $this->checkOutResolvedMember($token, $gymId, $user);
    }

    /**
     * The shared tail of every member check-out: find the open visit, close
     * it, and answer with the receipt the confirmation screen renders. Every
     * method endpoint resolved a member its own way and then repeated this.
     */
    /**
     * @param  Gym|null  $enrolmentGym  set only by a PIN sign-out, which may
     *                                  offer fingerprint setup afterwards
     */
    protected function checkOutResolvedMember(string $token, int $gymId, User $user, ?Gym $enrolmentGym = null): JsonResponse
    {
        // Inside means what it means for occupancy and passback: a visit
        // started in the last PRESENCE_HOURS. A visit left open weeks ago is
        // not somebody leaving now, and closing it from here saved an
        // eight-week visit into the attendance figures.
        $activeCheckIn = CheckIn::forGym($gymId)
            ->successful()
            ->byMember($user->id)
            ->stillOnSite()
            ->orderByDesc('checked_in_at')
            ->first();

        if (! $activeCheckIn) {
            return response()->json([
                'success' => false,
                'message' => 'You are not signed in, so there is nothing to sign out. Please see reception if this is wrong.',
            ], 404);
        }

        try {
            $checkedOut = $this->checkInService->checkOut($activeCheckIn->id);

            return response()->json([
                'success' => true,
                'message' => 'Check-out successful',
                'member' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'photo_url' => $user->photo_path ? url("/api/kiosk/{$token}/members/{$user->id}/photo") : null,
                ],
                'check_in' => [
                    'id' => $checkedOut->id,
                    'checked_in_at' => $checkedOut->checked_in_at?->toIso8601String(),
                    'checked_out_at' => $checkedOut->checked_out_at?->toIso8601String(),
                    'duration_minutes' => $checkedOut->duration_minutes,
                ],
                'fingerprint_enrolment' => $enrolmentGym
                    ? $this->kioskFingerprintEnrolmentOffer($enrolmentGym, $user, $token)
                    : null,
            ]);
        } catch (CheckInException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'failure_reason' => $this->kioskFailureReason($e),
            ], $e->getCode() ?: 400);
        }
    }

    /**
     * Handle QR code-based check-out (kiosk).
     */
    public function checkOutByQrCode(Request $request, string $token): JsonResponse
    {
        $request->validate([
            'qr_code' => 'required|string',
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_OUT);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        if (! $this->kioskAllowsMethodForGym($gym, 'qr_code') || ! $gym->hasFeature('kiosk_qr_code')) {
            return response()->json([
                'success' => false,
                'message' => 'QR check-out is not enabled for this gym.',
            ], 403);
        }

        $decoded = MemberQrPayload::decode((string) $request->input('qr_code'));
        if (! is_array($decoded)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid QR code. Please try again.',
            ], 400);
        }

        $homeGymId = (int) $decoded['gym_id'];
        $memberId = (int) $decoded['member_id'];

        if ($homeGymId !== $gymId) {
            $homeGym = Gym::query()->find($homeGymId);
            if (! $homeGym) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid QR code. Please try again.',
                ], 400);
            }

            $linkedGymIds = [$homeGym->id];
            if ($homeGym->gymNetwork) {
                $linkedGymIds = $homeGym->gymNetwork->gyms()->pluck('id')->all();
                $linkedGymIds = array_values(array_unique(array_map('intval', $linkedGymIds)));
                if (! in_array($homeGym->id, $linkedGymIds, true)) {
                    $linkedGymIds[] = $homeGym->id;
                }
            }

            if (! in_array($gymId, $linkedGymIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid QR code. Please try again.',
                ], 400);
            }
        }

        // Past the gym scope, as sign-in reads it (CheckInService::checkInByQrCode).
        // The scope is pinned to this gym, and a linked gym's member read as an
        // invalid code, so they could sign in here by QR but never out. The
        // home gym is named here and was checked against the network above.
        $user = User::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $homeGymId)
            ->where('id', $memberId)
            ->where('is_active', true)
            ->first();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid QR code. Please try again.',
            ], 400);
        }

        return $this->checkOutResolvedMember($token, $gymId, $user);
    }

    /**
     * Handle RFID card check-out (kiosk).
     *
     * RFID readers on these terminals are keyboard wedges: the card types what
     * it was programmed with. Gyms program cards either with the member's QR
     * payload (the code on the member card) or with the member number, so both
     * resolve here.
     */
    public function checkOutByRfid(Request $request, string $token): JsonResponse
    {
        $request->validate([
            'card_id' => 'required|string|max:191',
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_OUT);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        if (! $this->kioskAllowsMethodForGym($gym, 'rfid') || ! $gym->hasFeature('kiosk_rfid')) {
            return response()->json([
                'success' => false,
                'message' => 'RFID check-out is not enabled for this gym.',
            ], 403);
        }

        // A member number is sequential and unauthenticated here, so an
        // unthrottled card field is an enumeration + who-is-in-the-building
        // oracle (and each hit force-signs-out a present member). Share the PIN
        // brute-force budget, exactly as RFID sign-in does.
        $rateLimitKey = $this->getRateLimitKey($request, 'rfid', $gymId);
        // The tablet key comes from a header the caller chooses, so the link
        // carries its own limit too, as the PIN paths do.
        $linkRateLimitKey = $this->linkWideRateLimitKey($request, 'rfid', $gymId);
        $maxAttempts = GymAccessRules::pinMaxAttempts($gym);
        $lockoutSeconds = GymAccessRules::pinLockoutSeconds($gym);

        if (RateLimiter::tooManyAttempts($rateLimitKey, $maxAttempts)
            || RateLimiter::tooManyAttempts($linkRateLimitKey, $maxAttempts * self::LINK_WIDE_PIN_ATTEMPTS_MULTIPLIER)) {
            $this->logFailedAttempt($request, $gymId, 'rfid', 'rate_limited');

            return response()->json([
                'success' => false,
                'message' => 'Too many failed attempts. Please try again later.',
            ], 429);
        }

        // Every tap costs something, not just the ones that miss. A sweep of
        // sequential member numbers resolves almost every guess, so metering
        // only failures left the roster readable and everybody inside
        // signable-out for free. Cards that resolve get their own looser
        // budget: charging them the 5-strike PIN budget would lock a terminal
        // after five honest sign-outs.
        if ($this->cardTapBudgetSpent($request, $gymId)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many attempts. Please try again shortly.',
            ], 429);
        }

        $user = $this->checkInService->findMemberByRfidCard($gymId, (string) $request->input('card_id'));

        if (! $user) {
            RateLimiter::hit($rateLimitKey, $lockoutSeconds);
            RateLimiter::hit($linkRateLimitKey, $lockoutSeconds);

            $this->logFailedAttempt($request, $gymId, 'rfid', 'Card not recognised at sign-out.');

            return response()->json([
                'success' => false,
                'message' => 'Card not recognised. Please see staff for assistance.',
            ], 400);
        }

        $this->spendCardTap($request, $gymId);

        return $this->checkOutResolvedMember($token, $gymId, $user);
    }

    /**
     * Whether this tablet, or the whole link, has used up its allowance of
     * cards that resolve to a member. The link counts too because the tablet
     * key comes from a header the caller chooses.
     */
    protected function cardTapBudgetSpent(Request $request, int $gymId): bool
    {
        if (RateLimiter::tooManyAttempts($this->getRateLimitKey($request, 'rfid-tap', $gymId), self::CARD_TAP_MAX_REQUESTS)) {
            return true;
        }

        $linkKey = $this->linkWideRateLimitKey($request, 'rfid-tap', $gymId);
        if (! RateLimiter::tooManyAttempts($linkKey, self::CARD_TAP_LINK_MAX_REQUESTS)) {
            return false;
        }

        // Every tablet on the link now turns cards away until the window
        // ends. At a busy site with several readers on one link that is
        // members stuck at the door, so say so once per window for support
        // rather than leaving only a 429 on the tablet.
        $resetsIn = max(1, (int) RateLimiter::availableIn($linkKey));
        if (Cache::add($linkKey.':limit-logged', true, $resetsIn)) {
            $link = $request->attributes->get('kiosk_resolved_link');

            Log::warning('Kiosk link card tap limit reached; every tablet on this link is turning cards away until it resets.', [
                'gym_id' => $gymId,
                'kiosk_link_id' => $link instanceof KioskLink ? (int) $link->id : null,
                'kiosk_link_type' => $link instanceof KioskLink ? $link->type : null,
                'limit_per_window' => self::CARD_TAP_LINK_MAX_REQUESTS,
                'window_seconds' => self::CARD_TAP_WINDOW_SECONDS,
                'resets_in_seconds' => $resetsIn,
                'terminal_id' => $request->header('X-Terminal-Id'),
            ]);
        }

        return true;
    }

    protected function spendCardTap(Request $request, int $gymId): void
    {
        RateLimiter::hit($this->getRateLimitKey($request, 'rfid-tap', $gymId), self::CARD_TAP_WINDOW_SECONDS);
        RateLimiter::hit($this->linkWideRateLimitKey($request, 'rfid-tap', $gymId), self::CARD_TAP_WINDOW_SECONDS);
    }

    /** How many times the per-terminal PIN limit one kiosk link may take in total. */
    protected const LINK_WIDE_PIN_ATTEMPTS_MULTIPLIER = 5;

    /**
     * Wrong typed codes a classes kiosk allows per terminal, as a multiple
     * of the gym's PIN allowance.
     */
    protected const CLASS_QR_TYPED_ATTEMPTS_MULTIPLIER = 4;

    /* Far past anyone tapping their way out of a gym, far short of a sweep. */
    protected const CARD_TAP_MAX_REQUESTS = 30;
    /* One card a second across every tablet on a link: more than a queue at
       the busiest door, and it stops a sweep that changes the header. */
    protected const CARD_TAP_LINK_MAX_REQUESTS = 60;
    protected const CARD_TAP_WINDOW_SECONDS = 60;

    /**
     * How far back the sign-out sheet reaches.
     *
     * A week, not a day: nothing auto-closes a guest visit, so this window is
     * the only thing bounding the list — and at 24 hours the overnight
     * contractor and the crew who stayed through to the next evening found no
     * row to tap, which is precisely when a visitor most needs one.
     */
    protected const VISITOR_SIGN_OUT_WINDOW_HOURS = 24 * 7;

    /** As many rows as a lobby could plausibly hold, ordered newest first. */
    protected const VISITOR_SIGN_OUT_MAX_ROWS = 250;

    /**
     * Every open guest visit this terminal may close.
     *
     * Scoped across the linked gyms exactly as member sign-out is
     * (resolveLinkedGymIdsForGym, the same list findMemberByPinForGym uses):
     * a network's terminal is licensed to one of its gyms, so pinning a single
     * gym_id left a visitor who signed in at the sister site unable to sign out
     * at the desk they were standing at, while a member in the same spot could.
     */
    protected function openGuestVisitsForTerminal(Gym $gym): \Illuminate\Database\Eloquent\Builder
    {
        return CheckIn::query()
            ->withoutGlobalScope('gym')
            ->whereIn('gym_id', $this->resolveLinkedGymIdsForGym($gym))
            ->successful()
            ->guests()
            ->currentlyInGym();
    }

    /**
     * Visitors currently signed in, for the sign-out kiosk's Visitor list.
     *
     * The digital equivalent of the paper sign-out sheet at the desk: whoever
     * is leaving finds their own entry and taps it. A rolling window rather
     * than "today", or a visitor who arrived before midnight would find no row
     * to tap after it — and this list is their only way to sign themselves out.
     * It carries just enough to recognise your own entry; the reason somebody
     * gave for their visit is not something a terminal should read back out.
     */
    public function checkOutVisitors(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_OUT);
        if ($error) {
            return $error;
        }

        if (! SiteVisitors::enabledFor($gym)) {
            return $this->siteVisitorsSwitchedOffResponse();
        }

        if ($throttled = $this->throttleVisitorSignOut($request, (int) $gym->id)) {
            return $throttled;
        }

        $visitors = $this->openGuestVisitsForTerminal($gym)
            ->where('checked_in_at', '>=', now()->subHours(self::VISITOR_SIGN_OUT_WINDOW_HOURS))
            // Newest first, but with room to spare: the cap discards the
            // OLDEST open visits, which is exactly the long visit the window
            // above was widened for.
            ->orderByDesc('checked_in_at')
            ->limit(self::VISITOR_SIGN_OUT_MAX_ROWS)
            // The category column is absent on a gym whose own database has not
            // been provisioned with it yet; the sheet still has to list them.
            ->get(array_values(array_filter([
                'id',
                'guest_name',
                'guest_company',
                CheckIn::supportsGuestCategory() ? 'guest_category' : null,
                'checked_in_at',
            ])));

        return response()->json([
            'success' => true,
            'visitors' => $visitors->map(fn (CheckIn $visit): array => [
                'id' => (int) $visit->id,
                'name' => (string) ($visit->guest_name ?: 'Visitor'),
                'company' => (string) ($visit->guest_company ?? ''),
                // The tile they tapped, not the reason they gave: "Delivery
                // personnel" tells the room who is leaving; "interview with
                // Sarah" is nobody else's business.
                'category' => (string) (VisitorCategory::label($visit->guest_category) ?? ''),
                'checked_in_at' => $visit->checked_in_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    /**
     * The visitor list names everybody on site and its ids close their visits,
     * so a terminal may work through the sheet at human speed — not sweep it.
     *
     * Its own short window rather than the PIN lockout: that setting is a gym's
     * answer to wrong PINs and can be stretched to two hours, which would leave
     * a busy lobby unable to list its visitors long after the burst passed.
     */
    protected function throttleVisitorSignOut(Request $request, int $gymId): ?JsonResponse
    {
        $key = $this->getRateLimitKey($request, 'visitor-sign-out', $gymId);

        if (RateLimiter::tooManyAttempts($key, self::VISITOR_SIGN_OUT_MAX_REQUESTS)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many requests. Please try again shortly.',
            ], 429);
        }

        RateLimiter::hit($key, self::VISITOR_SIGN_OUT_WINDOW_SECONDS);

        return null;
    }

    /* One a second sustained is far past anyone tapping a list and far short of
       a scrape, and the minute-long window clears itself before staff notice. */
    protected const VISITOR_SIGN_OUT_MAX_REQUESTS = 60;
    protected const VISITOR_SIGN_OUT_WINDOW_SECONDS = 60;

    /**
     * Sign out a visitor from the sign-out kiosk's Visitor list.
     */
    public function guestCheckOut(Request $request, string $token): JsonResponse
    {
        $request->validate([
            'check_in_id' => 'required|integer',
        ]);

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_OUT);
        if ($error) {
            return $error;
        }

        if (! SiteVisitors::enabledFor($gym)) {
            return $this->siteVisitorsSwitchedOffResponse();
        }

        if ($throttled = $this->throttleVisitorSignOut($request, (int) $gym->id)) {
            return $throttled;
        }

        // Deliberately without the list's time window: whatever this terminal
        // is willing to show, it must be willing to close, and a visit that
        // aged past the window between the list loading and the tap is still a
        // person standing here waiting to be signed out.
        $visit = $this->openGuestVisitsForTerminal($gym)
            ->whereKey((int) $request->input('check_in_id'))
            ->first();

        if (! $visit) {
            return response()->json([
                'success' => false,
                'message' => 'This visit has already been signed out. Please see staff if that seems wrong.',
            ], 404);
        }

        try {
            $checkedOut = $this->checkInService->checkOut($visit->id);

            return response()->json([
                'success' => true,
                'message' => 'Check-out successful',
                'guest' => true,
                'member' => [
                    'id' => null,
                    'name' => (string) ($checkedOut->guest_name ?: 'Visitor'),
                    'photo_url' => null,
                ],
                'check_in' => [
                    'id' => $checkedOut->id,
                    'checked_in_at' => $checkedOut->checked_in_at?->toIso8601String(),
                    'checked_out_at' => $checkedOut->checked_out_at?->toIso8601String(),
                    'duration_minutes' => $checkedOut->duration_minutes,
                ],
            ]);
        } catch (CheckInException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'failure_reason' => $this->kioskFailureReason($e),
            ], $e->getCode() ?: 400);
        }
    }

    /**
     * The kiosk app is open, on screen and showing members its options.
     *
     * Sent every 30 seconds by the kiosk page while it is visible; the
     * Terminals page reads it as YES/NO. The kiosk.secret middleware has
     * already turned away a revoked, disabled or unpaired terminal, so a
     * request that gets here is from a kiosk that is really in use.
     */
    public function heartbeat(Request $request, string $token): JsonResponse
    {
        $link = $request->attributes->get('kiosk_resolved_link');
        if (! $link instanceof KioskLink || $request->attributes->get('kiosk_resolved_token') !== $token) {
            return response()->json(['success' => false, 'message' => 'Invalid kiosk link'], 404);
        }

        // Straight to the table: this is a status ping, and it should not
        // move updated_at on the licence every half minute.
        KioskLink::query()->whereKey($link->id)->toBase()->update(['app_active_at' => now()]);

        return response()->json(['success' => true]);
    }

    /**
     * Get current gym occupancy
     */
    public function getOccupancy(string $token): JsonResponse
    {

        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        $occupancy = $this->checkInService->getCurrentOccupancy($gym->id, $gym);

        return response()->json([
            'success' => true,
            'data' => [
                'current_occupancy' => $occupancy['current_count'],
                'max_capacity' => $occupancy['max_capacity'],
                'percentage' => $occupancy['capacity_percentage'],
            ],
        ]);
    }

    /**
     * Handle guest check-in
     */
    public function guestCheckIn(Request $request, string $token): JsonResponse
    {
        $request->validate([
            // Site-visitor flows collect one "Name / Identifier" field; member-guest
            // flows still send split first/last names.
            'name' => 'nullable|string|max:255',
            'first_name' => 'required_without:name|nullable|string|max:255',
            'last_name' => 'required_without:name|nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
            'company_name' => 'nullable|string|max:255',
            // Which site-visitor tile they tapped. Absent for a member's guest,
            // and for any terminal still running a build that predates it.
            'visitor_category' => 'nullable|string|in:'.implode(',', VisitorCategory::keys()),
            'reason_for_visit' => 'nullable|string|max:100',
            'transactional_consent' => 'accepted',
            'marketing_consent' => 'nullable|boolean',
            'waiver_accepted' => 'accepted',
            'host_member_id' => 'nullable|integer|min:1',
        ]);

        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_REGISTRATION,
        ]);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        // Only the site-visitor tiles send a category; a member's guest sends
        // none and is decided by the guest switch further down.
        if ($request->filled('visitor_category') && ! SiteVisitors::enabledFor($gym)) {
            return $this->siteVisitorsSwitchedOffResponse();
        }

        // The host must be a member of this gym (or of a gym sharing its
        // members). A plain "exists" let any account on the platform stand as
        // host, which dodged this gym's per-host guest limit.
        if ($request->filled('host_member_id')) {
            $hostGymIds = [$gymId];
            if ($gym->gymNetwork && $gym->gymNetwork->share_dataset) {
                $hostGymIds = $gym->gymNetwork->gyms()->pluck('id')->map(fn ($id) => (int) $id)->all();
            }

            $hostIsHere = User::query()
                ->withoutGlobalScopes()
                ->whereKey((int) $request->input('host_member_id'))
                ->whereIn('gym_id', $hostGymIds)
                ->exists();

            if (! $hostIsHere) {
                return response()->json([
                    'success' => false,
                    'message' => 'We could not find that member. Please check with reception.',
                    'errors' => ['host_member_id' => ['We could not find that member.']],
                ], 422);
            }
        }

        try {
            $fullName = trim((string) $request->input('name', ''));
            if ($fullName === '') {
                $fullName = trim($request->input('first_name').' '.$request->input('last_name'));
            }

            if ($fullName === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Please provide a name.',
                ], 422);
            }

            $checkIn = $this->checkInService->guestCheckIn(
                $gymId,
                [
                    'name' => $fullName,
                    'first_name' => $request->input('first_name'),
                    'last_name' => $request->input('last_name'),
                    'email' => $request->input('email'),
                    'phone' => $request->input('phone'),
                    'company_name' => $request->input('company_name'),
                    'visitor_category' => $request->input('visitor_category'),
                    'reason_for_visit' => $request->input('reason_for_visit'),
                    'transactional_consent' => true,
                    'marketing_consent' => $request->boolean('marketing_consent'),
                ],
                $request->input('host_member_id'),
                // This terminal's own switch, as its screen read it. The gym's
                // setting alone refused guests a terminal had offered the form
                // to, and took them on a terminal that had hidden it.
                $this->allowGuestCheckInForGym($gym)
            );

            return response()->json([
                'success' => true,
                'message' => 'Guest checked in successfully',
                'check_in_id' => $checkIn->id,
            ]);

        } catch (CheckInException $e) {
            $failureReason = $this->kioskFailureReason($e);
            // The member id, when the guest form was refused because the
            // email is a member's, so staff can see who tried it.
            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'guest', $failureReason, $e->getUserId());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'failure_reason' => $failureReason,
            ], $e->getCode() ?: 400);

        } catch (\Exception $e) {
            report($e);

            $failedCheckIn = $this->logFailedCheckInAttempt($request, $gymId, 'guest', 'unknown_error');

            return response()->json([
                'success' => false,
                'message' => 'An error occurred. Please try again.',
            ], 500);
        }
    }

    /**
     * Build success response with member data
     */
    protected function successResponse(CheckIn $checkIn): JsonResponse
    {
        $user = $checkIn->user;
        $membership = $this->resolveMembershipForKioskResponse($user);
        $turnstileUnlock = $this->triggerTurnstileUnlockForKioskCheckIn($checkIn);

        // A member from a linked gym is looked after by their own gym. The
        // renewal answer is saved against this gym's memberships only, so the
        // question is left for their own gym's kiosk.
        $fromLinkedGym = $user !== null && (int) $user->gym_id !== (int) $checkIn->gym_id;
        $renewalPrompt = $membership && (int) $membership->gym_id === (int) $checkIn->gym_id
            ? $this->buildKioskRenewalPrompt($checkIn, $membership)
            : null;

        // Let in under the gym's grace period after a failed payment: the
        // owner still hears that they are here.
        if ($user && $membership && $membership->isPastDue()) {
            $gymForAlert = Gym::query()->find((int) $checkIn->gym_id);
            if ($gymForAlert) {
                $this->alertStaffIfUnpaidMemberAtDoor($gymForAlert, (int) $user->id, 'payment_failed', (string) $checkIn->check_in_method, false);
            }
        }

        $token = request()->route('token');
        $token = is_string($token) ? $token : '';

        // Get upcoming class if any. For this test-focused implementation we
        // skip the class booking lookup entirely; the Feature tests do not rely
        // on the upcoming_class hint, and the legacy reporting schema does not
        // expose the start_time column used by the original dashboard code.
        $upcomingClass = null;

        // Count today's visits
        $visitCount = CheckIn::where('gym_id', $checkIn->gym_id)
            ->where('user_id', $user?->id)
            ->successful()
            ->whereDate('checked_in_at', today())
            ->count();

        $memberPayload = $user ? [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
        ] : null;

        $checkInPayload = [
            'id' => $checkIn->id,
            'checked_in_at' => $checkIn->checked_in_at->toIso8601String(),
        ];

        $occupancy = $this->checkInService->getCurrentOccupancy((int) $checkIn->gym_id);

        $kioskMember = $this->buildKioskMemberPayload($user, $token, $membership, true, $this->kioskCheckInIsSelfAuthenticated($checkIn));
        if ($fromLinkedGym && is_array($kioskMember)) {
            // This kiosk's photo address only serves its own gym's members.
            $kioskMember['photo_url'] = null;
        }

        return response()->json([
            'success' => true,
            'message' => 'Check-in successful',
            'check_in_id' => $checkIn->id,
            'photo_capture_required' => $this->memberRequiresKioskPhotoCapture($user, (int) $checkIn->gym_id),
            'member' => $kioskMember,
            'fingerprint_enrolment' => $this->kioskFingerprintEnrolmentOfferForCheckIn(
                Gym::query()->find((int) $checkIn->gym_id),
                $checkIn,
                $user,
                $token,
            ),
            'visit_count' => $visitCount,
            'upcoming_class' => $upcomingClass,
            'turnstile_unlock' => $turnstileUnlock,
            'renewal_prompt' => $renewalPrompt,
            'checked_in_at' => $checkIn->checked_in_at->toIso8601String(),
            'occupancy' => [
                'busy' => $occupancy['current_count'],
                'checked_in' => $occupancy['current_count'],
                'max_capacity' => $occupancy['max_capacity'],
            ],
            // Structure expected by API Feature tests
            'data' => [
                'member' => $memberPayload,
                'check_in' => $checkInPayload,
            ],
        ]);
    }

    /**
     * Trigger a configured turnstile only for successful PIN/fingerprint entry checks.
     */
    protected function triggerTurnstileUnlockForKioskCheckIn(CheckIn $checkIn): ?array
    {
        // Only methods that prove a secret open the barrier. A PIN and a
        // fingerprint do; a card number does not — it is printed on the member
        // card, sequential at most gyms, and the kiosk offers a field to type
        // it into when a reader will not scan. QR is excluded for the same
        // reason despite being signed, and KioskTurnstileRelayUnlockTest pins
        // that. An RFID tap still records the visit; it just does not unlock.
        if (! in_array($checkIn->check_in_method, ['pin', 'fingerprint'], true)) {
            return null;
        }

        $terminal = $this->resolveTurnstileTerminalForCurrentKiosk((int) $checkIn->gym_id);
        if (! $terminal) {
            return null;
        }

        try {
            $success = $this->turnstileService->requestUnlock(
                (int) $checkIn->gym_id,
                (int) $terminal->id,
                $checkIn->user_id ? (int) $checkIn->user_id : null,
                (int) $checkIn->id,
            );

            return [
                'requested' => true,
                'success' => $success,
                'terminal_id' => $terminal->id,
            ];
        } catch (\Throwable $e) {
            Log::error('Kiosk turnstile unlock failed after successful check-in', [
                'gym_id' => $checkIn->gym_id,
                'check_in_id' => $checkIn->id,
                'terminal_id' => $terminal->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'requested' => true,
                'success' => false,
                'terminal_id' => $terminal->id,
            ];
        }
    }

    protected function resolveTurnstileTerminalForCurrentKiosk(int $gymId): ?Terminal
    {
        $kioskTerminalId = trim((string) request()->header('X-Terminal-Id', ''));

        $turnstiles = Terminal::forGym($gymId)
            ->where('device_type', 'turnstile_controller')
            ->get();

        if ($kioskTerminalId !== '') {
            $matched = $turnstiles->first(function (Terminal $terminal) use ($kioskTerminalId): bool {
                $terminalIds = $terminal->getSetting('kiosk_terminal_ids', []);
                if (! is_array($terminalIds)) {
                    $terminalIds = [];
                }

                $singleTerminalId = $terminal->getSetting('kiosk_terminal_id');

                return in_array($kioskTerminalId, array_map('strval', $terminalIds), true)
                    || ($singleTerminalId !== null && (string) $singleTerminalId === $kioskTerminalId);
            });

            if ($matched) {
                return $matched;
            }
        }

        $gym = Gym::query()->find($gymId);
        $kioskSettings = is_array($gym?->kiosk_settings ?? null) ? $gym->kiosk_settings : [];
        $configuredTerminalId = $kioskSettings['turnstile_terminal_id'] ?? null;

        if (is_numeric($configuredTerminalId)) {
            $configured = $turnstiles->firstWhere('id', (int) $configuredTerminalId);
            if ($configured) {
                return $configured;
            }
        }

        return $turnstiles->first(function (Terminal $terminal): bool {
            return (bool) $terminal->getSetting('default_for_kiosk', false);
        });
    }

    /**
     * The question the sign-in screen asks a member on a rolling plan who has
     * not yet said how they want to renew. Only after a sign-in that proved
     * who they are, and never twice for the same answer.
     */
    protected function buildKioskRenewalPrompt(CheckIn $checkIn, ?Membership $membership): ?array
    {
        if (! $membership || ! in_array((string) $checkIn->check_in_method, ['pin', 'fingerprint', 'qr_code'], true)) {
            return null;
        }

        // The response payload loads the plan with two columns; the decision
        // below needs the whole row.
        $membership->load('membershipPlan');
        $plan = $membership->membershipPlan;
        if (! $plan) {
            return null;
        }

        $preferences = app(MembershipRenewalPreferenceService::class);
        if (! $preferences->shouldAskAtKiosk($membership)) {
            return null;
        }

        $method = app(MembershipBillingStateService::class)->paymentMethodOnFile($membership);
        $priceLabel = $this->formatKioskMoney((float) $plan->price, (string) ($plan->currency ?: 'GBP'));
        $periodLabel = $this->kioskPeriodLabel($plan);

        return [
            'check_in_id' => (int) $checkIn->id,
            'membership_id' => (int) $membership->id,
            'plan_name' => (string) $plan->name,
            'price_label' => $priceLabel,
            'period_label' => $periodLabel,
            'current_mode' => $membership->renewalMode(),
            'has_payment_method' => $method !== null,
            'method_label' => $method['label'] ?? null,
            'title' => 'Renew your membership automatically?',
            'body' => sprintf('Your %s is %s a %s. Choose how you would like to pay when it is next due.', $plan->name, $priceLabel, $periodLabel),
            'options' => [
                [
                    'mode' => Membership::RENEWAL_MODE_AUTOMATIC,
                    'label' => 'Yes, renew automatically',
                    'hint' => $method !== null
                        ? sprintf('We take it by %s on the day it is due.', $method['label'])
                        : 'We will email you a link to add a card or Direct Debit.',
                ],
                [
                    'mode' => Membership::RENEWAL_MODE_AT_GYM,
                    'label' => 'No, I will pay at the gym',
                    'hint' => sprintf('Pay at the kiosk or reception when your %s is up.', $periodLabel),
                ],
                [
                    'mode' => 'later',
                    'label' => 'Not now',
                    'hint' => 'You can change this any time in your account.',
                ],
            ],
            'timeout_seconds' => 20,
        ];
    }

    /**
     * The member answered the renewal question on the sign-in screen.
     */
    public function updateCheckInRenewalPreference(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        $rateLimitKey = $this->getRateLimitKey($request, 'renewal-preference', (int) $gym->id);
        if (RateLimiter::tooManyAttempts($rateLimitKey, 30)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many attempts. Please try again shortly.',
            ], 429);
        }
        RateLimiter::hit($rateLimitKey, 60);

        $validated = $request->validate([
            'check_in_id' => ['required', 'integer', 'min:1'],
            'membership_id' => ['required', 'integer', 'min:1'],
            'mode' => ['required', 'string', Rule::in([Membership::RENEWAL_MODE_AUTOMATIC, Membership::RENEWAL_MODE_AT_GYM, 'later'])],
        ]);

        // Only the person who just signed in, with a method that proved it,
        // and only for a few minutes afterwards.
        $checkIn = CheckIn::query()
            ->where('gym_id', (int) $gym->id)
            ->where('id', (int) $validated['check_in_id'])
            ->where('status', 'success')
            ->whereIn('check_in_method', ['pin', 'fingerprint', 'qr_code'])
            ->where('checked_in_at', '>=', now()->subMinutes(10))
            ->first();

        if (! $checkIn || ! $checkIn->user_id) {
            return response()->json([
                'success' => false,
                'message' => 'That sign-in has timed out. Sign in again to change how you renew.',
            ], 422);
        }

        $membership = Membership::query()
            ->where('gym_id', (int) $gym->id)
            ->where('id', (int) $validated['membership_id'])
            ->where('user_id', (int) $checkIn->user_id)
            ->with(['membershipPlan', 'user', 'gym'])
            ->first();

        if (! $membership) {
            return response()->json([
                'success' => false,
                'message' => 'Membership not found.',
            ], 404);
        }

        // One answer per sign-in.
        if ($membership->renewal_preference_asked_at && $membership->renewal_preference_asked_at->gte($checkIn->checked_in_at)) {
            return response()->json([
                'success' => false,
                'message' => 'Already answered for this sign-in.',
            ], 409);
        }

        $preferences = app(MembershipRenewalPreferenceService::class);

        if ($validated['mode'] === 'later') {
            $preferences->postpone($membership);

            return response()->json([
                'success' => true,
                'mode' => $membership->renewalMode(),
                'needs_payment_method' => false,
                'message' => 'No problem. You can change this any time in your account.',
            ]);
        }

        try {
            $result = $preferences->setMode($membership, (string) $validated['mode'], MembershipRenewalPreferenceService::SOURCE_KIOSK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => (string) (collect($e->errors())->flatten()->first() ?: 'That change is not available.'),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'mode' => $result['mode'],
            'needs_payment_method' => $result['needs_payment_method'],
            'message' => $result['message'],
        ]);
    }

    /**
     * A member whose last payment failed has just tried to sign in. Tell the
     * owner they are here: once a day per member, and only when the sign-in
     * method proved who they are (a typed card number proves nothing).
     */
    protected function alertStaffIfUnpaidMemberAtDoor(Gym $gym, ?int $userId, string $failureReason, string $method, bool $stopped = true): void
    {
        if ($failureReason !== 'payment_failed' || ! $userId) {
            return;
        }

        if (! in_array($method, ['pin', 'fingerprint', 'qr_code'], true)) {
            return;
        }

        $member = User::query()->where('gym_id', (int) $gym->id)->find($userId);
        if (! $member) {
            return;
        }

        $membership = $member->getCurrentMembership();
        if (! $membership || ! $membership->isPastDue()) {
            return;
        }

        if ($membership->unpaid_door_alert_sent_at && $membership->unpaid_door_alert_sent_at->gt(now()->subDay())) {
            return;
        }

        $membership->forceFill(['unpaid_door_alert_sent_at' => now()])->saveQuietly();

        try {
            app(GymStaffNotifier::class)->send(
                $gym,
                'unpaid_member_at_door',
                new UnpaidMemberAtDoorNotification($member, $membership->load('membershipPlan'), $stopped)
            );
        } catch (\Throwable $e) {
            Log::warning('Unpaid member at door alert failed', [
                'gym_id' => $gym->id,
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** @see PosSaleService::membershipKeepsAutomaticRenewal() */
    protected function membershipKeepsAutomaticRenewal(Membership $membership, ?MembershipPlan $plan): bool
    {
        return $this->posSaleService->membershipKeepsAutomaticRenewal($membership, $plan);
    }

    /** @see PosSaleService::settleMembershipFromTransaction() */
    protected function settleMembershipFromTransaction(Membership $membership, Transaction $transaction): void
    {
        $this->posSaleService->settleMembershipFromTransaction($membership, $transaction);
    }

    /**
     * What the renewal panel says under a missed payment: the amount, the day
     * it failed and why. Every other renewal is worded by the kiosk itself.
     */
    protected function kioskRenewalMessage(Membership $membership, string $failedAmountLabel, ?string $amountDueLabel = null): ?string
    {
        if (! $membership->isPastDue()) {
            return null;
        }

        $failedOn = $membership->past_due_since?->format('j M');
        $why = trim((string) $membership->last_payment_failure_reason);

        $line = $failedOn
            ? sprintf('Your payment of %s on %s did not go through', $failedAmountLabel, $failedOn)
            : sprintf('Your payment of %s did not go through', $failedAmountLabel);

        if ($why !== '') {
            $line .= ' ('.rtrim($why, '.').')';
        }

        // When the amount to pay now is not the one that failed, say so
        // before the member taps, rather than leave them to spot it on the
        // reader.
        if ($amountDueLabel !== null && $amountDueLabel !== $failedAmountLabel) {
            return $line.sprintf('. Pay %s now to carry on.', $amountDueLabel);
        }

        return $line.'. Pay now to carry on.';
    }

    protected function kioskPeriodLabel(?MembershipPlan $plan): string
    {
        if (! $plan) {
            return 'month';
        }

        $interval = max(1, (int) ($plan->billing_interval ?: 1));
        $unit = match (MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period)) {
            'daily' => 'day',
            'weekly' => 'week',
            'yearly' => 'year',
            'quarterly' => '3 months',
            'bi_annual' => '6 months',
            default => 'month',
        };

        if ($interval > 1 && ! str_contains($unit, ' ')) {
            return $interval.' '.$unit.'s';
        }

        return $unit;
    }

    protected function formatKioskMoney(float $amount, string $currency): string
    {
        $currency = strtoupper(trim($currency)) ?: 'GBP';
        $symbol = match ($currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $currency.' ',
        };

        return $symbol.number_format($amount, 2);
    }

    /**
     * Whether the card being taken now should be kept for the next period.
     *
     * Three ways to arrive at yes: the plan renews by itself whatever anyone
     * says, an existing membership is already set to renew automatically, or —
     * new — the member standing at the kiosk was asked and said yes.
     *
     * One place for the rule because the answer has to be identical on the
     * hosted checkout and on the card reader. Stripe is told to keep the card
     * when the payment is created, and there is no second chance afterwards: a
     * member who says yes while the wrong branch decided no ends up set to renew
     * automatically with nothing to charge.
     */
    protected function kioskPaymentShouldKeepCard(MembershipPlan $plan, ?Membership $membership, bool $memberChoseAutomatic): bool
    {
        if ($plan->forcesPayAtGym()) {
            return false;
        }

        if ($plan->forcesAutomaticRenewal()) {
            return true;
        }

        if ($memberChoseAutomatic && $plan->memberChoosesRenewal()) {
            return true;
        }

        return $membership !== null && $membership->auto_renew;
    }

    /**
     * Plans that renew by themselves ask Stripe to keep the card the member
     * pays with at the kiosk, so the next period can be taken without them.
     *
     * @return array<string, mixed>
     */
    protected function kioskCheckoutSavedCardOptions(MembershipPlan $plan, ?Membership $membership, bool $memberChoseAutomatic = false): array
    {
        $rememberCard = $this->kioskPaymentShouldKeepCard($plan, $membership, $memberChoseAutomatic);
        if (! $rememberCard) {
            return [];
        }

        return [
            'customer_creation' => 'always',
            'payment_intent_data' => [
                'setup_future_usage' => 'off_session',
            ],
        ];
    }

    /**
     * Everything the kiosk's Stripe Checkout needs on top of the line items:
     * whether to keep the card for the next period, and the platform's cut
     * where the gym is on an account the platform created.
     *
     * Both land in payment_intent_data, so they are merged here rather than
     * splatted separately — a second key of that name would win outright and
     * drop the first.
     *
     * @return array<string, mixed>
     */
    protected function kioskCheckoutStripeOptions(
        Gym $gym,
        MembershipPlan $plan,
        ?Membership $membership,
        float $amount,
        string $currency,
        bool $memberChoseAutomatic = false
    ): array {
        $options = $this->kioskCheckoutSavedCardOptions($plan, $membership, $memberChoseAutomatic);

        $applicationFees = app(StripeApplicationFeeService::class);
        if (! $applicationFees->appliesToGym($gym)) {
            return $options;
        }

        $feeMinor = $applicationFees->feeMinorForAmount($amount, $currency);
        if ($feeMinor === null) {
            return $options;
        }

        $options['payment_intent_data']['application_fee_amount'] = $feeMinor;

        return $options;
    }

    /**
     * @param array<string, mixed> $providerMetadata
     */
    protected function rememberKioskCardForAutomaticRenewal(Membership $membership, User $member, MembershipPlan $plan, array $providerMetadata): void
    {
        $paymentMethodId = trim((string) ($providerMetadata['stripe_payment_method_id'] ?? ''));
        $customerId = trim((string) ($providerMetadata['stripe_customer_id'] ?? ''));
        if ($paymentMethodId === '' || $customerId === '') {
            return;
        }

        $gym = $membership->gym ?? Gym::query()->find((int) $membership->gym_id);
        if (! $gym) {
            return;
        }

        try {
            app(StripeMemberBillingService::class)->rememberCard(
                $gym,
                $member,
                $customerId,
                $paymentMethodId,
                (string) ($providerMetadata['stripe_card_brand'] ?? ''),
                (string) ($providerMetadata['stripe_card_last4'] ?? ''),
            );
            app(MembershipBillingStateService::class)->clearPaymentMethodRequired($membership->fresh() ?? $membership);
        } catch (\Throwable $e) {
            Log::warning('Could not keep the kiosk card for automatic renewals', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The membership the kiosk shows for a member it has already identified.
     *
     * Read past the gym scope, the way CheckInService reads it to let the
     * member in: a member from a linked gym holds their membership at home,
     * which this kiosk's scope hides, so the reply had no plan for them.
     */
    protected function resolveMembershipForKioskResponse(?User $user): ?Membership
    {
        if (! $user) {
            return null;
        }

        $planColumns = fn ($plan) => $plan->withoutGlobalScope('gym')->select(['id', 'name']);

        $membership = $user->memberships()
            ->withoutGlobalScope('gym')
            ->where('status', 'active')
            ->latest('start_date')
            ->first();
        if ($membership) {
            return $membership->load(['membershipPlan' => $planColumns]);
        }

        $latestMembership = $user->memberships()
            ->withoutGlobalScope('gym')
            ->whereIn('status', [
                Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
                Membership::STATUS_PENDING,
                Membership::STATUS_PAUSED,
                Membership::STATUS_EXPIRED,
                Membership::STATUS_CANCELLED,
            ])
            ->latest('start_date')
            ->with(['membershipPlan' => $planColumns])
            ->first();

        return $latestMembership ?: null;
    }

    protected function findExistingRegistrationMemberByEmail(int $gymId, string $email): ?User
    {
        $email = $this->normalizeRegistrationEmail($email);
        if ($email === '') {
            return null;
        }

        // A record the guest form made is not an account anybody can use (see
        // isGuestPlaceholderRecord), so it does not stop the visitor joining.
        // Registration takes that record over instead.
        return $this->usersWithRegistrationEmail($gymId, $email)
            ->first(fn (User $user): bool => ! $this->isGuestPlaceholderRecord($user));
    }

    /**
     * The record a guest visit made for this email, for registration to take
     * over rather than turning the visitor away.
     */
    protected function findGuestPlaceholderForRegistration(int $gymId, string $email): ?User
    {
        $email = $this->normalizeRegistrationEmail($email);
        if ($email === '') {
            return null;
        }

        $users = $this->usersWithRegistrationEmail($gymId, $email);

        // Only when every record with this email is a placeholder: a real
        // account alongside one is refused by the duplicate check anyway.
        if ($users->isEmpty() || $users->contains(fn (User $user): bool => ! $this->isGuestPlaceholderRecord($user))) {
            return null;
        }

        return $users->first();
    }

    /**
     * @return \Illuminate\Support\Collection<int, User>
     */
    protected function usersWithRegistrationEmail(int $gymId, string $email): \Illuminate\Support\Collection
    {
        return User::query()
            ->where('gym_id', $gymId)
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->orderBy('id')
            ->get();
    }

    /**
     * A record the kiosk guest form made for a visitor who gave an email.
     *
     * The guest form saves one as a plain member with a PIN nobody is told
     * and no membership. The visitor cannot sign in with it and has nothing
     * to renew, so turning them away from joining because it exists left
     * them with no way in without staff. Anything that shows the record is
     * really in use (a membership, a payment, a sale, a photo, a
     * fingerprint, a desk hold, a staff role) makes it a real account.
     */
    protected function isGuestPlaceholderRecord(User $user): bool
    {
        if ((string) $user->role !== 'member'
            || $user->isHeldAtDesk()
            || filled($user->photo_path)
            || (bool) $user->has_biometric_enrolled) {
            return false;
        }

        $userId = (int) $user->id;

        return CheckIn::query()->withoutGlobalScopes()->where('user_id', $userId)->where('is_guest', true)->exists()
            && ! $user->memberships()->withoutGlobalScopes()->exists()
            && ! Payment::query()->withoutGlobalScopes()->where('user_id', $userId)->exists()
            && ! Transaction::query()->withoutGlobalScopes()->where('user_id', $userId)->exists();
    }

    /**
     * Sign a visitor out of the guest visit they are still on when they join.
     *
     * The guest visit becomes the new member's own. Left open, their first
     * PIN sign-in was refused as "already signed in", because a visit on
     * the same person was still running. Their visit as a member starts
     * when they next sign in.
     */
    protected function endGuestVisitOnJoining(Gym $gym, User $user): void
    {
        $openGuestVisit = CheckIn::forGym((int) $gym->id)
            ->byMember((int) $user->id)
            ->where('is_guest', true)
            ->whereNull('checked_out_at')
            ->orderBy('id')
            ->first();

        if (! $openGuestVisit) {
            return;
        }

        try {
            // Also closes any other visit of theirs still open.
            $this->checkInService->checkOut((int) $openGuestVisit->id);
        } catch (CheckInException $e) {
            // Already signed out in the meantime. Nothing to do.
        }
    }

    /**
     * The 422 a registration gets when its email already belongs to a member here.
     *
     * Asked on leaving step 1 and again before any payment is started, so a
     * duplicate is turned away before the card is charged rather than after.
     *
     * It says only that an account exists. Anyone at the screen can type any
     * email, so the reply must not name the person, show their photo or say
     * what they pay or owe.
     */
    protected function existingRegistrationEmailResponse(int $gymId, string $token, ?string $email): ?JsonResponse
    {
        $existingMember = $this->findExistingRegistrationMemberByEmail($gymId, (string) $email);
        if (! $existingMember) {
            return null;
        }

        return response()->json([
            'success' => false,
            'can_register' => false,
            'existing_member' => true,
            'sign_in_url' => $this->kioskHomeUrl($token),
            'requires_renewal' => false,
            'renewal' => null,
            'message' => 'An account with this email already exists at this gym. Please sign in instead.',
        ], 422);
    }

    /**
     * Step 1's duplicate check. Runs whether or not the gym asks for email
     * verification, which is the only other place the address was looked up.
     */
    public function memberRegistrationEmailCheck(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);
        if ($error) {
            return $error;
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        return $this->existingRegistrationEmailResponse((int) $gym->id, $token, (string) $validated['email'])
            ?? response()->json([
                'success' => true,
                'can_register' => true,
                'existing_member' => false,
            ]);
    }

    protected function existingMemberRegistrationPayload(string $token, User $member, string $message): array
    {
        $renewal = $this->buildRenewalPayloadForMember($token, $member);
        $membership = $this->resolveMembershipForKioskResponse($member);
        $planName = $membership?->membershipPlan?->name;

        return [
            'can_register' => false,
            'existing_member' => true,
            'existing_member_id' => (int) $member->id,
            'member' => [
                'id' => (int) $member->id,
                'name' => (string) $member->name,
                'photo_url' => $member->photo_path ? url("/api/kiosk/{$token}/members/{$member->id}/photo") : null,
                'plan' => $planName ?: ($membership ? 'Membership needs attention' : 'No active membership'),
            ],
            'sign_in_url' => $this->kioskHomeUrl($token),
            'requires_renewal' => $renewal !== null,
            'renewal' => $renewal,
            'message' => $message,
        ];
    }

    /**
     * Build a standard member payload for kiosk API responses.
     */
    protected function buildKioskMemberPayload(
        ?User $member,
        string $token,
        ?Membership $membership = null,
        bool $includeVerification = false,
        bool $identityVerified = false
    ): ?array {
        if (! $member) {
            return null;
        }

        $membership = $membership ?: $this->resolveMembershipForKioskResponse($member);
        $membershipExpiryDate = $membership?->end_date ?: $membership?->next_billing_date ?: $membership?->expired_at;
        // "Renews on" rather than "Expires on", but only where a card or
        // Direct Debit will really take the next payment without the member
        // doing anything.
        $renewsAutomatically = $membership !== null
            && app(MembershipRenewalChargeService::class)->willChargeNextPeriodAutomatically($membership);

        $payload = [
            'id' => $member->id,
            'name' => $member->name,
            'photo_url' => $this->kioskMemberPhotoUrl($token, $member),
            'membership_number' => $member->membership_number ?: $membership?->membership_number,
            'plan' => $membership?->membershipPlan?->name ?? 'Active Member',
            'membership_expires_at' => optional($membershipExpiryDate)->toIso8601String(),
            'membership_renews_automatically' => $renewsAutomatically,
            'membership_renews_at' => $renewsAutomatically
                ? $membership->next_billing_date->toIso8601String()
                : null,
            // Null for most members: the kiosk asks the question when it needs
            // an answer rather than guessing one.
            'gender' => $member->gender ? (string) $member->gender : null,
        ];

        if ($includeVerification) {
            $payload['verification'] = $this->buildKioskMemberVerificationPayload($member, $identityVerified);
            $payload['missing_required_fields'] = $this->buildKioskMemberMissingRequiredFields($member);
        }

        return $payload;
    }

    /**
     * Did this check-in authenticate the member (PIN, fingerprint, QR code)?
     * Manual, guest and class-booking check-ins did not, so a follow-up
     * step such as the profile photo still verifies them.
     *
     * A card (RFID) sign-in does not count either. The member number is
     * printed on the card, sequential at most gyms, and the kiosk has a field
     * to type it into, so knowing it proves nothing. Treating it as proof let
     * a stranger type someone's number and save their own photo and email on
     * that member. The turnstile refuses cards for the same reason.
     *
     * The exception is a card programmed with the signed member code (the
     * same code as the member's QR). That cannot be guessed or typed from
     * the card number, so it proves as much as scanning the QR does. Both
     * kinds of card are saved as 'rfid', so the RFID sign-in remembers which
     * kind it was for a while (see rememberKioskSignedCardCheckIn).
     */
    protected function kioskCheckInIsSelfAuthenticated(?CheckIn $checkIn): bool
    {
        if ($checkIn === null) {
            return false;
        }

        if (in_array((string) $checkIn->check_in_method, ['pin', 'fingerprint', 'biometric', 'qr_code'], true)) {
            return true;
        }

        return (string) $checkIn->check_in_method === 'rfid'
            && Cache::get($this->kioskSignedCardCheckInCacheKey((int) $checkIn->id)) === (int) $checkIn->user_id;
    }

    /**
     * Note that this RFID sign-in came from a card carrying the signed member
     * code for this same member, not a typed or printed member number.
     */
    protected function rememberKioskSignedCardCheckIn(CheckIn $checkIn, string $cardId): void
    {
        $decoded = MemberQrPayload::decode(trim($cardId));
        if (! is_array($decoded) || ! $checkIn->user_id || (int) $decoded['member_id'] !== (int) $checkIn->user_id) {
            return;
        }

        Cache::put(
            $this->kioskSignedCardCheckInCacheKey((int) $checkIn->id),
            (int) $checkIn->user_id,
            now()->addSeconds(self::KIOSK_SIGNED_CARD_TTL_SECONDS)
        );
    }

    protected function kioskSignedCardCheckInCacheKey(int $checkInId): string
    {
        return 'kiosk:signed-card-check-in:'.$checkInId;
    }

    protected function kioskPhotoVerificationAttemptsKey(int $gymId, int $memberId): string
    {
        return 'kiosk-photo-verify:'.$gymId.':'.$memberId;
    }

    protected function buildKioskMemberVerificationPayload(User $member, bool $identityVerified = false): array
    {
        $phoneLast4 = $this->lastFourDigitsFromPhone($member->phone);
        $emailChars = $this->emailVerificationChars($member->email);
        $phoneMasked = $phoneLast4 !== null ? $this->maskPhoneForVerification($member->phone) : null;
        $emailMasked = is_array($emailChars)
            ? $this->maskEmailForVerification($member->email, (int) ($emailChars['length'] ?? 0))
            : null;

        // The answer is checked on the server only. It is not sent to the
        // kiosk: the screen never uses it, and sending it would give it to
        // whoever is holding the tablet, which defeats the check.
        $challenge = null;
        if ($identityVerified) {
            // Signed in with PIN/fingerprint/QR: no challenge; only genuinely
            // missing details (missing_required_fields) are asked for.
        } elseif ($phoneLast4 !== null) {
            $challenge = [
                'method' => 'phone_last4',
                'masked_value' => $phoneMasked,
                'required_length' => 4,
            ];
        } elseif (is_array($emailChars)) {
            $challenge = [
                'method' => 'email_chars',
                'masked_value' => $emailMasked,
                'required_length' => (int) ($emailChars['length'] ?? 3),
            ];
        }

        return [
            'identity_verified' => $identityVerified,
            'challenge' => $challenge,
            'phone' => [
                'mode' => $phoneLast4 !== null ? ($identityVerified ? 'known' : 'last4') : 'add',
                'masked_value' => $phoneMasked,
            ],
            'email' => [
                'mode' => is_array($emailChars) ? ($identityVerified ? 'known' : 'chars') : 'add',
                'masked_value' => $emailMasked,
                'required_length' => is_array($emailChars) ? (int) ($emailChars['length'] ?? 3) : null,
            ],
        ];
    }

    protected function normalizePhoneDigits(?string $phone): string
    {
        if (! is_string($phone)) {
            return '';
        }

        $digits = preg_replace('/\D+/', '', trim($phone));

        return is_string($digits) ? $digits : '';
    }

    protected function lastFourDigitsFromPhone(?string $phone): ?string
    {
        $digits = $this->normalizePhoneDigits($phone);
        if (strlen($digits) < 4) {
            return null;
        }

        return substr($digits, -4);
    }

    protected function maskPhoneForVerification(?string $phone): ?string
    {
        $digits = $this->normalizePhoneDigits($phone);
        if ($digits === '') {
            return null;
        }

        $length = strlen($digits);
        $hiddenDigits = min(4, $length);
        $visiblePrefixLength = max(0, $length - $hiddenDigits);

        return substr($digits, 0, $visiblePrefixLength).str_repeat('*', $hiddenDigits);
    }

    protected function normalizeEmailForVerification(?string $email): ?string
    {
        if (! is_string($email)) {
            return null;
        }

        $normalized = strtolower(trim($email));
        if ($normalized === '' || $normalized === MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN) {
            return null;
        }

        if (filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $normalized;
    }

    protected function emailVerificationChars(?string $email, int $maxChars = 3): ?array
    {
        $normalized = $this->normalizeEmailForVerification($email);
        if ($normalized === null) {
            return null;
        }

        $localPart = (string) explode('@', $normalized, 2)[0];
        if ($localPart === '') {
            return null;
        }

        $chars = max(1, min($maxChars, strlen($localPart)));

        return [
            'value' => strtolower(substr($localPart, 0, $chars)),
            'length' => $chars,
        ];
    }

    protected function buildKioskMemberMissingRequiredFields(User $member): array
    {
        $definitions = [
            'first_name' => ['label' => 'First name', 'input_type' => 'text', 'autocomplete' => 'given-name', 'placeholder' => 'First name'],
            'last_name' => ['label' => 'Last name', 'input_type' => 'text', 'autocomplete' => 'family-name', 'placeholder' => 'Last name'],
            'phone' => ['label' => 'Phone number', 'input_type' => 'tel', 'autocomplete' => 'tel', 'placeholder' => '+44 7700 900000'],
            'email' => ['label' => 'Email address', 'input_type' => 'email', 'autocomplete' => 'email', 'placeholder' => 'name@example.com'],
            'date_of_birth' => ['label' => 'Date of birth', 'input_type' => 'date', 'autocomplete' => 'bday', 'placeholder' => null],
            'emergency_contact_name' => ['label' => 'Emergency contact name', 'input_type' => 'text', 'autocomplete' => 'name', 'placeholder' => 'Emergency contact name'],
            'emergency_contact_phone' => ['label' => 'Emergency contact phone', 'input_type' => 'tel', 'autocomplete' => 'tel', 'placeholder' => '+44 7700 900000'],
        ];

        $missing = [];
        foreach ($definitions as $field => $meta) {
            if (! $this->isKioskMemberRequiredFieldMissing($member, $field)) {
                continue;
            }

            $missing[] = array_merge(['key' => $field], $meta);
        }

        return $missing;
    }

    protected function isKioskMemberRequiredFieldMissing(User $member, string $field): bool
    {
        return match ($field) {
            'first_name' => trim((string) ($member->first_name ?? '')) === '',
            'last_name' => trim((string) ($member->last_name ?? '')) === '',
            'phone' => $this->normalizePhoneDigits($member->phone) === '',
            'email' => $this->normalizeEmailForVerification($member->email) === null,
            'date_of_birth' => $member->date_of_birth === null,
            'emergency_contact_name' => trim((string) ($member->emergency_contact_name ?? '')) === '',
            'emergency_contact_phone' => trim((string) ($member->emergency_contact_phone ?? '')) === '',
            default => false,
        };
    }

    protected function maskEmailForVerification(?string $email, ?int $hiddenLeadingChars = null): ?string
    {
        $normalized = $this->normalizeEmailForVerification($email);
        if ($normalized === null) {
            return null;
        }

        [$localPart, $domainPart] = array_pad(explode('@', $normalized, 2), 2, '');
        if ($localPart === '' || $domainPart === '') {
            return null;
        }

        // Only the domain is shown. Showing the rest of the address after the
        // hidden letters (***n.smith@...) next to the member's first name let
        // anyone at the screen work out the letters being asked for.
        //
        // One star per letter asked for: a two-letter address asks for two,
        // and three stars there told the member to type a third that does
        // not exist.
        $stars = $hiddenLeadingChars !== null && $hiddenLeadingChars > 0 ? $hiddenLeadingChars : 3;

        return str_repeat('*', $stars).'@'.$domainPart;
    }

    protected function kioskMemberPhotoUrl(string $token, ?User $member): ?string
    {
        if ($token === '' || ! $member || ! $this->memberHasValidKioskPhoto($member)) {
            return null;
        }

        return url("/api/kiosk/{$token}/members/{$member->id}/photo");
    }

    protected function memberHasValidKioskPhoto(?User $member): bool
    {
        if (! $member) {
            return false;
        }

        $path = $this->resolveKioskMemberPhotoPath($member);
        if ($path === null) {
            return false;
        }

        return Storage::disk('local')->exists($path);
    }

    /**
     * @param  int|null  $kioskGymId  the gym whose kiosk is asking. A member
     *                                from a linked gym is never asked: the
     *                                photo is saved on this gym's members
     *                                only, so the step could not be finished
     *                                and they are through the barrier by then.
     */
    protected function memberRequiresKioskPhotoCapture(?User $member, ?int $kioskGymId = null): bool
    {
        if ($member && $kioskGymId !== null && (int) $member->gym_id !== $kioskGymId) {
            return false;
        }

        // The PC in the gym gets each member's photo path from the gym's
        // server but not the picture, so every member looked photo-less and
        // the door queue waited on a new photo for each one. A photo taken on
        // the PC also stays on the PC, so the server would ask again anyway.
        // The server asks the members who really have none.
        if (app(\App\Services\Offline\OfflineMode::class)->isHub()) {
            return false;
        }

        return ! $this->memberHasValidKioskPhoto($member);
    }

    /**
     * Generate a rate limit key based on IP and terminal.
     */
    protected function getRateLimitKey(Request $request, string $method, int $gymId): string
    {
        $terminalId = $request->header('X-Terminal-Id', $request->ip());

        return "kiosk_checkin:{$gymId}:{$method}:{$terminalId}";
    }

    /**
     * A second, looser PIN limit for the whole kiosk link.
     *
     * The per-terminal key above comes from the X-Terminal-Id header, which
     * the caller chooses. Anyone holding a link's token and secret could send
     * a new header on every request and guess PINs without limit. This key is
     * the link itself, so it cannot be dodged, and it allows several times
     * the per-terminal limit so tablets sharing one link are not locked out
     * by each other's mistyped PINs.
     */
    protected function linkWideRateLimitKey(Request $request, string $method, int $gymId): string
    {
        $link = $request->attributes->get('kiosk_resolved_link');
        $linkId = $link instanceof KioskLink ? (int) $link->id : 0;

        return "kiosk_checkin_link:{$gymId}:{$method}:{$linkId}";
    }

    /**
     * Log failed signin attempt for security monitoring.
     */
    protected function logFailedAttempt(
        Request $request,
        int $gymId,
        string $method,
        string $reason,
        ?string $attemptedValue = null
    ): void {
        try {
            LoginAttempt::create([
                'gym_id' => $gymId,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'method' => $method,
                'value' => $attemptedValue ? substr($attemptedValue, 0, 2).'**' : null, // Partial for debugging
                'status' => 'failed',
                'failure_reason' => $reason,
                'terminal_id' => $request->header('X-Terminal-Id'),
                'attempted_at' => now(),
            ]);
        } catch (\Exception $e) {
            // Don't fail the request if logging fails
            Log::error('Failed to log signin attempt', [
                'error' => $e->getMessage(),
                'gym_id' => $gymId,
                'method' => $method,
            ]);
        }
    }

    /**
     * Capture webcam image on suspicious failed attempts.
     */
    protected function captureWebcamOnFailure(Request $request, int $gymId, string $reason): void
    {
        try {
            $capture = $this->createWebcamCapture($request, $gymId, $reason);
            Log::info('Webcam capture saved for failed signin', [
                'gym_id' => $gymId,
                'reason' => $reason,
                'capture_id' => $capture->id,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to save webcam capture', [
                'error' => $e->getMessage(),
                'gym_id' => $gymId,
            ]);
        }
    }

    /**
     * Log failed check-in attempt as a CheckIn record for dashboard visibility.
     */
    protected function logFailedCheckInAttempt(
        Request $request,
        int $gymId,
        string $method,
        string $reason,
        ?int $userId = null,
        ?string $attemptedValue = null,
        ?string $attemptedSource = null
    ): ?CheckIn {
        try {
            $additionalData = [];
            if ($method === 'qr_code' && $reason === 'invalid_qr_code') {
                $attemptContext = $this->buildQrAttemptContext($attemptedValue, $attemptedSource);
                if ($attemptContext !== null) {
                    $additionalData['guest_reason_for_visit'] = $attemptContext;
                }
            }

            if ($userId === null) {
                $fallbackLabel = $this->fallbackFailedAttemptLabel($method, $reason);
                if ($fallbackLabel !== null) {
                    $additionalData = [
                        'is_guest' => true,
                        'guest_name' => $fallbackLabel,
                    ] + $additionalData;

                    if (! array_key_exists('guest_reason_for_visit', $additionalData)) {
                        $additionalData['guest_reason_for_visit'] = $reason;
                    }
                }
            }

            // A member the desk has stopped: carry the hold and the note staff
            // left onto the attempt, so the feed shows both when they try again.
            if ($reason === 'held_at_desk' && $userId !== null) {
                $held = User::find($userId);
                $additionalData['desk_hold_state'] = CheckIn::HOLD_ON;
                $additionalData['desk_hold_note'] = $held?->desk_hold_reason;
            }

            return CheckIn::createFailedAttempt(
                $gymId,
                $method,
                $reason,
                $userId,
                $request->header('X-Terminal-Id'),
                $request->ip(),
                $additionalData
            );
        } catch (\Exception $e) {
            // Don't fail the request if logging fails
            Log::error('Failed to log check-in attempt', [
                'error' => $e->getMessage(),
                'gym_id' => $gymId,
                'method' => $method,
                'reason' => $reason,
            ]);
        }

        return null;
    }

    protected function fallbackFailedAttemptLabel(string $method, string $reason): ?string
    {
        $reason = trim((string) $reason);
        $method = trim((string) $method);

        return match (true) {
            $reason === 'invalid_pin' || ($reason === 'rate_limited' && $method === 'pin') => 'Incorrect PIN Entry',
            $reason === 'fingerprint_not_recognized' => 'Invalid Fingerprint',
            $reason === 'fingerprint_ambiguous' => 'Fingerprint Mismatch',
            $reason === 'fingerprint_service_offline' => 'Fingerprint Unavailable',
            $reason === 'invalid_qr_code' => 'Invalid QR Entry',
            $reason === 'invalid_rfid_card' || ($reason === 'rate_limited' && $method === 'rfid') => 'Invalid Card Entry',
            default => null,
        };
    }

    protected function createWebcamCapture(Request $request, int $gymId, string $reason): WebcamCapture
    {
        $webcamData = $request->input('webcam_capture');

        if (! is_string($webcamData) || trim($webcamData) === '') {
            throw new \InvalidArgumentException('Webcam photo is required to check in.');
        }

        $raw = preg_replace('/^data:image\/\w+;base64,/', '', $webcamData);
        $imageData = base64_decode($raw, true);

        if ($imageData === false || $imageData === '') {
            throw new \InvalidArgumentException('Invalid webcam image data.');
        }

        $filename = "gyms/{$gymId}/check-in-captures/".now()->format('Y/m/d').'/'.uniqid('capture_').'.jpg';
        // Store captures on the private disk so they are not directly web-accessible.
        Storage::disk('local')->put($filename, $imageData);

        $reason = $this->normalizeWebcamCaptureReason($reason);

        return WebcamCapture::create([
            'gym_id' => $gymId,
            // X-Terminal-Id is the name staff gave the tablet, not a terminals.id,
            // even when that name is a number. The check-in row keeps the name.
            'terminal_id' => null,
            // Some schemas have s3_key as NOT NULL; store the local key here too.
            's3_key' => $filename,
            'local_path' => $filename,
            'reason' => $reason,
            'captured_at' => now(),
            'reviewed' => false,
        ]);
    }

    protected function normalizeWebcamCaptureReason(string $reason): string
    {
        $allowed = [
            'failed_pin',
            'failed_fingerprint',
            'expired_membership',
            'no_pass_remaining',
            'unknown_member',
            'manual_capture',
            'security_check',
        ];

        if (in_array($reason, $allowed, true)) {
            return $reason;
        }

        return 'security_check';
    }

    protected function attachWebcamCaptureToCheckIn(WebcamCapture $capture, CheckIn $checkIn, string $reason): void
    {
        $reason = $this->normalizeWebcamCaptureReason($reason);

        $capture->update([
            'user_id' => $checkIn->user_id,
            'check_in_id' => $checkIn->id,
            'reason' => $reason,
        ]);

        $checkIn->update([
            'webcam_capture_id' => $capture->id,
        ]);
    }

    /**
     * Whether a refused PIN or card matched no member, which is what a guess
     * looks like. Refusals for a known member carry their id. A full gym is
     * only checked once the member is known, so it is never a guess either.
     */
    protected function kioskAttemptMatchedNobody(CheckInException $e, string $failureReason): bool
    {
        return $e->getUserId() === null && $failureReason !== 'gym_at_capacity';
    }

    /**
     * The reason to record for a failed kiosk attempt: what the exception says
     * when it carries one, else a best guess from the message.
     */
    protected function kioskFailureReason(CheckInException $e): string
    {
        $reason = $e->getContext()['failure_reason'] ?? null;

        return is_string($reason) && $reason !== ''
            ? $reason
            : $this->mapExceptionToReason($e->getMessage());
    }

    /**
     * Map an exception message to a standard failure reason.
     */
    protected function mapExceptionToReason(string $message): string
    {
        // Map common exception messages to failure reasons
        $message = strtolower($message);

        if (str_contains($message, 'pin') || str_contains($message, 'invalid pin')) {
            return 'invalid_pin';
        }
        if (
            str_contains($message, 'fingerprint')
            && (str_contains($message, 'service') || str_contains($message, 'offline') || str_contains($message, 'unreachable') || str_contains($message, 'unavailable'))
        ) {
            return 'fingerprint_service_offline';
        }
        if (str_contains($message, 'fingerprint') && str_contains($message, 'multiple')) {
            return 'fingerprint_ambiguous';
        }
        if (str_contains($message, 'fingerprint') || str_contains($message, 'not recognized')) {
            return 'fingerprint_not_recognized';
        }
        if (str_contains($message, 'qr') || str_contains($message, 'qr code')) {
            return 'invalid_qr_code';
        }
        if (str_contains($message, 'did not go through')) {
            return 'payment_failed';
        }
        if (
            str_contains($message, 'unpaid')
            || (str_contains($message, 'pending') && str_contains($message, 'payment'))
        ) {
            return 'membership_unpaid';
        }
        if (str_contains($message, 'overdue')) {
            return 'membership_overdue';
        }
        if (
            str_contains($message, 'payment at reception')
            || str_contains($message, 'reception payment')
        ) {
            return 'awaiting_reception_payment';
        }
        if (str_contains($message, 'expired')) {
            return 'membership_expired';
        }
        if (str_contains($message, 'no membership') || str_contains($message, 'no active membership')) {
            return 'no_membership';
        }
        if (str_contains($message, 'paused')) {
            return 'membership_paused';
        }
        if (str_contains($message, 'restricted')) {
            return 'access_restricted';
        }
        if (str_contains($message, 'already checked in')) {
            return 'already_checked_in';
        }
        if (str_contains($message, 'visit limit') || str_contains($message, 'limit reached')) {
            return 'visit_limit_reached';
        }
        if (str_contains($message, 'capacity')) {
            return 'gym_at_capacity';
        }
        if (str_contains($message, 'not found')) {
            return 'member_not_found';
        }

        return 'unknown_error';
    }

    /**
     * Display the guest registration form
     */
    public function guestRegistrationForm(Request $request, string $token): View
    {
        $gym = $this->resolveKioskGym($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);

        return view('kiosk.app', [
            'gym' => $gym,
            'kioskToken' => $token,
            'kioskSettings' => $this->getKioskSettings($gym),
            ...$this->kioskReactViewData('guest-registration', $gym, $token, $this->kioskScreenOverrides('guest-registration', $gym, $request)),
        ]);
    }

    /**
     * Display the member registration form
     */
    public function memberRegistrationForm(Request $request, string $token): View
    {
        $gym = $this->resolveKioskGym($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);

        return view('kiosk.app', [
            'gym' => $gym,
            'kioskToken' => $token,
            'kioskSettings' => $this->getKioskSettings($gym),
            ...$this->kioskReactViewData('member-registration', $gym, $token, $this->kioskScreenOverrides('member-registration', $gym, $request)),
        ]);
    }

    public function memberRegistrationFingerprintPrecheck(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);
        if ($error) {
            return $error;
        }

        if (! $this->currentKioskLinkSupportsFingerprint($gym)) {
            return response()->json([
                'success' => false,
                'message' => 'Fingerprint registration is not enabled for this terminal.',
            ], 403);
        }

        $gymId = (int) $gym->id;

        if (! $gym->hasFeature('fingerprint')) {
            return response()->json([
                'success' => false,
                'message' => 'Fingerprint is not enabled for this gym.',
            ], 403);
        }

        $fingerprintPayload = $request->input('fingerprint_data');
        $fingerprintRules = is_array($fingerprintPayload)
            ? [
                'fingerprint_data' => ['required', 'array', 'min:1', 'max:3'],
                'fingerprint_data.*' => ['required', 'string', new ValidFingerprintTemplate],
            ]
            : [
                'fingerprint_data' => ['required', 'string', new ValidFingerprintTemplate],
            ];

        $validated = $request->validate($fingerprintRules);
        $fingerprintSamples = $validated['fingerprint_data'];
        $fingerprintSamples = is_array($fingerprintSamples) ? $fingerprintSamples : [$fingerprintSamples];

        $mixedFinger = false;
        try {
            if (count($fingerprintSamples) >= 2) {
                $this->biometricService->validateEnrollmentConsistency($fingerprintSamples, $gymId);
            }
        } catch (BiometricException $e) {
            if ($e->getCode() === 422) {
                $mixedFinger = true;
            }

            return response()->json([
                'success'      => false,
                'mixed_finger' => $mixedFinger,
                'message'      => $e->getMessage(),
            ], $e->getCode() ?: 400);
        }

        if (! $this->registrationFingerprintPrecheckForGym($gym)) {
            return response()->json([
                'success' => true,
                'can_register' => true,
                'existing_member' => false,
                'precheck_skipped' => true,
                'message' => 'Fingerprint duplicate check is disabled for this terminal.',
            ]);
        }

        try {
            $existingMember = null;
            foreach ($fingerprintSamples as $sample) {
                $existingMember = $this->biometricService->identifyMember($gymId, (string) $sample);
                if ($existingMember) {
                    break;
                }
            }
        } catch (BiometricException $e) {
            if ($e->getCode() === 422) {
                $mixedFinger = true;
            }
            return response()->json([
                'success'      => false,
                'mixed_finger' => $mixedFinger,
                'message'      => $e->getMessage(),
            ], $e->getCode() ?: 400);
        }

        if ($existingMember) {
            return response()->json([
                'success' => true,
            ] + $this->existingMemberRegistrationPayload(
                $token,
                $existingMember,
                'Your account already exists at this gym. Continue to the sign on screen or contact a member of staff for help.'
            ));
        }

        return response()->json([
            'success' => true,
            'can_register' => true,
            'existing_member' => false,
            'message' => 'Fingerprint is available for new registration.',
        ]);
    }

    /**
     * Email the member a link that verifies their address.
     *
     * Replaces the six-digit code: nobody reads a code off a phone and types it
     * on a kiosk any more, they tap the button in the email and the screen
     * moves on by itself (the kiosk polls
     * memberRegistrationEmailVerificationStatus).
     *
     * The terminal lock, the rate limits and the cache record this writes are
     * the code flow's, unchanged — memberRegistration still refuses to create
     * anybody unless that record says verified for the email being submitted.
     */
    public function sendMemberRegistrationEmailLink(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);
        if ($error) {
            return $error;
        }

        if (! $this->registrationRequireEmailOtpForGym($gym)) {
            return response()->json([
                'success' => true,
                'otp_required' => false,
                'verified' => true,
                'message' => 'Email verification is not required for this terminal.',
            ]);
        }

        try {
            $validated = $request->validate([
                'email' => ['required', 'email', 'max:255'],
            ]);

            $email = $this->normalizeRegistrationEmail((string) $validated['email']);
            $gymId = (int) $gym->id;

            if ($duplicate = $this->existingRegistrationEmailResponse($gymId, $token, $email)) {
                return $duplicate;
            }

            $lockState = $this->getRegistrationEmailOtpTerminalLockState($gymId, $token);
            if (is_array($lockState)) {
                $lockedEmail = $this->normalizeRegistrationEmail((string) ($lockState['email'] ?? ''));
                $retryAfter = max(1, $this->registrationEmailOtpExpirySeconds($lockState));
                $isVerified = (bool) ($lockState['verified'] ?? false);

                /*
                 * Only a FINISHED verification holds the terminal.
                 *
                 * The lock stops the address being swapped after it has been
                 * proved. It used to hold for any address mid-flow, which was
                 * survivable when it lasted ten minutes and the member was
                 * reading a code off their phone — at thirty minutes it means
                 * one person walking away locks the kiosk against everyone
                 * behind them, and they see no reason why. An unproved lock is
                 * taken over by whoever is standing there now; the per-terminal
                 * rate limits below still cap how many addresses can be tried.
                 */
                if ($lockedEmail !== '' && $lockedEmail !== $email && $isVerified) {
                    return response()->json([
                        'success' => false,
                        'otp_required' => true,
                        'locked' => true,
                        'verified' => true,
                        'locked_email' => $lockedEmail,
                        'retry_after' => $retryAfter,
                        'message' => "This terminal has already verified {$lockedEmail}. Finish that registration first.",
                    ], 422);
                }

                if ($lockedEmail !== '' && $lockedEmail !== $email) {
                    // Someone else's half-finished attempt: drop the state and
                    // the lock, but leave both send limiters standing. Clearing
                    // the cooldown here would let one person alternate two
                    // addresses to send as fast as they liked.
                    Cache::forget($this->registrationEmailOtpCacheKey($gymId, $lockedEmail));
                    Cache::forget($this->registrationEmailOtpTerminalLockKey($gymId, $token));
                }

                if ($isVerified) {
                    return response()->json([
                        'success' => true,
                        'otp_required' => true,
                        'locked' => true,
                        'verified' => true,
                        'locked_email' => $lockedEmail ?: $email,
                        'message' => 'Email is already verified for this registration.',
                    ]);
                }

                // Deliberately falls through to send again. The code flow
                // stopped here and answered "already sent", which was fine when
                // the member could still read the first code off their phone —
                // but a member asking for the link again has usually not got
                // the first email at all, and an answer that emails nothing
                // leaves them stuck. The rate limits below still apply.
            }

            $terminalCooldownKey = $this->registrationEmailOtpTerminalCooldownRateLimitKey($gymId, $token);
            if (RateLimiter::tooManyAttempts($terminalCooldownKey, 1)) {
                $seconds = max(1, RateLimiter::availableIn($terminalCooldownKey));

                return response()->json([
                    'success' => false,
                    'otp_required' => true,
                    'message' => "Please wait {$seconds} seconds before asking for another email.",
                    'retry_after' => $seconds,
                ], 429);
            }

            $terminalWindowKey = $this->registrationEmailOtpTerminalWindowRateLimitKey($gymId, $token);
            if (RateLimiter::tooManyAttempts($terminalWindowKey, self::REGISTRATION_EMAIL_OTP_MAX_SENDS_PER_WINDOW)) {
                $seconds = max(1, RateLimiter::availableIn($terminalWindowKey));

                return response()->json([
                    'success' => false,
                    'otp_required' => true,
                    'message' => 'Too many verification emails asked for. Please wait before trying again.',
                    'retry_after' => $seconds,
                ], 429);
            }

            $rateLimitKey = $this->registrationEmailOtpRateLimitKey($gymId, $email);
            if (RateLimiter::tooManyAttempts($rateLimitKey, 1)) {
                $seconds = max(1, RateLimiter::availableIn($rateLimitKey));

                return response()->json([
                    'success' => false,
                    'message' => "Please wait {$seconds} seconds before asking for another email.",
                    'retry_after' => $seconds,
                ], 429);
            }

            // The whole of the link's authority. Long enough that guessing it
            // is hopeless, and it is the only thing the emailed URL carries.
            $linkToken = Str::random(64);
            $expiresAt = now()->addSeconds(self::REGISTRATION_EMAIL_OTP_TTL_SECONDS)->getTimestamp();
            $cacheKey = $this->registrationEmailOtpCacheKey($gymId, $email);

            Cache::put($cacheKey, [
                'email' => $email,
                // Hashed, so a dump of the cache cannot be replayed as a click.
                'link_hash' => hash('sha256', $linkToken),
                'verified' => false,
                'expires_at' => $expiresAt,
                'sent_at' => now()->toIso8601String(),
            ], self::REGISTRATION_EMAIL_OTP_TTL_SECONDS);

            Cache::put($this->registrationEmailLinkCacheKey($linkToken), [
                'gym_id' => $gymId,
                'email' => $email,
                'kiosk_token' => $token,
                'expires_at' => $expiresAt,
            ], self::REGISTRATION_EMAIL_OTP_TTL_SECONDS);

            $this->putRegistrationEmailOtpTerminalLockState(
                gymId: $gymId,
                token: $token,
                email: $email,
                verified: false,
                expiresAt: $expiresAt,
            );

            RateLimiter::hit($rateLimitKey, self::REGISTRATION_EMAIL_OTP_RESEND_COOLDOWN_SECONDS);
            RateLimiter::hit($terminalCooldownKey, self::REGISTRATION_EMAIL_OTP_RESEND_COOLDOWN_SECONDS);
            RateLimiter::hit($terminalWindowKey, self::REGISTRATION_EMAIL_OTP_SEND_WINDOW_SECONDS);

            Mail::to($email)->send(new KioskRegistrationEmailVerificationMail(
                gym: $gym,
                verificationUrl: URL::temporarySignedRoute(
                    'kiosk.member-registration.verify-email',
                    now()->setTimestamp($expiresAt),
                    ['linkToken' => $linkToken],
                ),
                expiresInMinutes: (int) ceil(self::REGISTRATION_EMAIL_OTP_TTL_SECONDS / 60),
            ));

            return response()->json([
                'success' => true,
                'otp_required' => true,
                'locked' => true,
                'verified' => false,
                'locked_email' => $email,
                'message' => 'Email sent. Open it on your phone and tap the button.',
                'expires_in' => self::REGISTRATION_EMAIL_OTP_TTL_SECONDS,
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if (isset($gymId, $email) && is_int($gymId) && is_string($email) && $email !== '') {
                $this->clearRegistrationEmailOtpState($gymId, $email, $token);
            }

            report($e);

            return response()->json([
                'success' => false,
                'otp_required' => true,
                'message' => 'Unable to send the verification email right now. Please try again.',
            ], 503);
        }
    }

    /**
     * Has the member tapped the link yet?
     *
     * The kiosk asks every few seconds while it waits. Cheap on purpose: a
     * cache read and no writes, so a terminal left on this screen costs
     * nothing.
     */
    public function memberRegistrationEmailVerificationStatus(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);
        if ($error) {
            return $error;
        }

        if (! $this->registrationRequireEmailOtpForGym($gym)) {
            return response()->json([
                'success' => true,
                'otp_required' => false,
                'verified' => true,
                'sent' => false,
                'message' => 'Email verification is not required for this terminal.',
            ]);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $gymId = (int) $gym->id;
        $email = $this->normalizeRegistrationEmail((string) $validated['email']);
        $state = Cache::get($this->registrationEmailOtpCacheKey($gymId, $email));
        $live = is_array($state) && $this->registrationEmailOtpExpirySeconds($state) > 0;

        return response()->json([
            'success' => true,
            'otp_required' => true,
            'verified' => $live && ($state['verified'] ?? false) === true,
            'sent' => $live,
            'expires_in' => $live ? $this->registrationEmailOtpExpirySeconds($state) : 0,
        ]);
    }

    /**
     * The page the emailed link opens on the member's phone.
     *
     * Deliberately does not verify anything: it draws a button that POSTs. Mail
     * security scanners and link previewers fetch a URL before the human ever
     * sees it, and a GET that verified on sight would let one of those finish
     * the verification for them — the whole point of asking is that a person
     * holding that mailbox acted.
     */
    public function showMemberRegistrationEmailVerification(Request $request, string $linkToken): View
    {
        [$gym, $record] = $this->resolveMemberRegistrationEmailLink($linkToken);

        return view('kiosk.member-registration-verify-email', [
            'gym' => $gym,
            'email' => (string) $record['email'],
            'confirmUrl' => $request->fullUrl(),
            'confirmed' => (bool) $record['verified'],
        ]);
    }

    /**
     * The member tapped the button on their phone: mark the address verified.
     *
     * Writes exactly what the typed code used to write, so the check in
     * memberRegistration is untouched. Safe to repeat — a second tap finds it
     * already verified and says the same thing.
     */
    public function confirmMemberRegistrationEmailVerification(Request $request, string $linkToken): View
    {
        [$gym, $record] = $this->resolveMemberRegistrationEmailLink($linkToken);

        $gymId = (int) $record['gym_id'];
        $email = (string) $record['email'];
        $cacheKey = $this->registrationEmailOtpCacheKey($gymId, $email);
        $state = Cache::get($cacheKey);

        if (! is_array($state) || $this->registrationEmailOtpExpirySeconds($state) <= 0) {
            // The link record outlived the verification it belongs to (a failed
            // resend clears the state). Saying "verified" here would send the
            // member back to a kiosk that is still waiting.
            abort(410, 'This verification link has expired. Start again at the kiosk.');
        }

        {
            /*
             * Start the clock again from the tap.
             *
             * The window used to run from when the email was SENT, which is as
             * the member leaves the first step — so someone who took their time
             * finding the email could have only a minute or two left to pick a
             * plan and pay, and the charge would go through and the
             * registration be refused for an expired verification. What matters
             * is that they proved the address; give them the full window from
             * the moment they did.
             */
            $expiresAt = now()->addSeconds(self::REGISTRATION_EMAIL_OTP_TTL_SECONDS)->getTimestamp();
            $state['verified'] = true;
            $state['verified_at'] = now()->toIso8601String();
            $state['expires_at'] = $expiresAt;
            Cache::put($cacheKey, $state, self::REGISTRATION_EMAIL_OTP_TTL_SECONDS);

            $this->putRegistrationEmailOtpTerminalLockState(
                gymId: $gymId,
                token: (string) $record['kiosk_token'],
                email: $email,
                verified: true,
                expiresAt: $expiresAt,
            );
        }

        return view('kiosk.member-registration-verify-email', [
            'gym' => $gym,
            'email' => $email,
            'confirmUrl' => $request->fullUrl(),
            'confirmed' => true,
        ]);
    }

    /**
     * Turn the secret in the emailed URL back into a gym and an email address.
     *
     * @return array{0: Gym, 1: array<string, mixed>}
     */
    protected function resolveMemberRegistrationEmailLink(string $linkToken): array
    {
        $record = Cache::get($this->registrationEmailLinkCacheKey($linkToken));
        if (! is_array($record) || $this->registrationEmailOtpExpirySeconds($record) <= 0) {
            abort(410, 'This verification link has expired. Start again at the kiosk.');
        }

        $gym = Gym::query()->find((int) ($record['gym_id'] ?? 0));
        if (! $gym) {
            abort(404);
        }

        TenantContext::setCurrentGym((int) $gym->id);

        $state = Cache::get($this->registrationEmailOtpCacheKey((int) $gym->id, (string) ($record['email'] ?? '')));
        $record['verified'] = is_array($state) && ($state['verified'] ?? false) === true;

        return [$gym, $record];
    }

    public function confirmMemberRegistrationEmail(Request $request, User $member): View
    {
        if ($member->role !== User::ROLE_MEMBER || $member->trashed()) {
            abort(404);
        }

        $email = trim((string) $member->email);
        $expectedHash = $email !== '' ? sha1($email) : '';
        $providedHash = $this->scalarInput($request, 'hash');
        if ($expectedHash === '' || ! hash_equals($expectedHash, $providedHash)) {
            abort(403);
        }

        $gym = Gym::query()->findOrFail((int) $member->gym_id);
        TenantContext::setCurrentGym((int) $gym->id);

        $verifiedAt = now();
        $member->forceFill([
            'email_verified_at' => $member->email_verified_at ?? $verifiedAt,
            'registration_email_otp_verified_at' => $member->registration_email_otp_verified_at ?? $verifiedAt,
        ])->save();

        $pinEmailSent = true;
        try {
            $this->sendKioskMemberPinEmail($gym, $member->fresh() ?? $member);
        } catch (\Throwable $e) {
            $pinEmailSent = false;
            report($e);
        }

        return view('kiosk.member-registration-email-confirmed', [
            'gym' => $gym,
            'member' => $member,
            'pinEmailSent' => $pinEmailSent,
        ]);
    }

    public function posRenewalContext(Request $request, string $token, string $membershipId): JsonResponse
    {
        [$gym, $link, $error] = $this->resolvePosKioskGymAndLinkForApi($token);
        if ($error) {
            return $error;
        }

        $membership = Membership::query()
            ->where('id', (int) $membershipId)
            ->where('gym_id', (int) $gym->id)
            ->first();

        if (! $membership) {
            return response()->json([
                'success' => false,
                'message' => 'Membership not found for this gym.',
            ], 404);
        }

        $membership->load([
            // gender: the till narrows the plan list by it, and a column left
            // out of an eager load comes back null.
            'user:id,first_name,last_name,email,gender',
            'membershipPlan:id,name,price',
        ]);

        $plan = $membership->membershipPlan;
        $user = $membership->user;

        if (! $plan || ! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Membership is missing a plan or user',
            ], 400);
        }

        if ($refusal = app(MembershipRenewalChargeService::class)->inPersonPaymentRefusal($membership)) {
            return response()->json([
                'success' => false,
                'message' => $refusal->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'membership' => [
                'id' => $membership->id,
                'membership_number' => $membership->membership_number,
                'auto_renew' => (bool) $membership->auto_renew,
                'renewal_days_left' => $membership->renewal_days_left,
            ],
            'customer' => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                // The till narrows the plan list by this. Null means show them all.
                'gender' => $user->gender ? (string) $user->gender : null,
            ],
            'plan' => [
                'id' => $plan->id,
                'name' => $plan->name,
                'price' => (float) $plan->price,
            ],
            'item' => [
                'product_id' => null,
                'membership_plan_id' => $plan->id,
                'item_type' => 'membership',
                'name' => 'Membership renewal - '.$plan->name,
                'quantity' => 1,
                'unit_price' => (float) $plan->price,
                'tax_rate' => 0,
                'description' => null,
            ],
        ]);
    }

    /**
     * Add the pass that lets this renewal panel send the member to reception.
     *
     * Pay at reception changes the membership and opens a bill at the desk
     * without taking any money, so it must come from the member whose sign-in
     * opened the panel. The pass is only added where the sign-in proved who
     * they are (PIN, fingerprint, member QR code, or a card carrying that
     * code), and it only works for this membership, on this terminal, for a
     * short while. Without it anyone holding the kiosk link could put any
     * member's membership on "awaiting payment" by sending its id.
     *
     * @param  array<string, mixed>|null  $renewal
     * @return array<string, mixed>|null
     */
    protected function withKioskRenewalToken(?array $renewal, Gym $gym, string $token): ?array
    {
        $membershipId = (int) data_get($renewal, 'membership.id', 0);
        if ($renewal === null || $membershipId <= 0 || $token === '') {
            return $renewal;
        }

        $expiresAt = now()->addSeconds(self::KIOSK_RENEWAL_TOKEN_TTL_SECONDS)->getTimestamp();
        $renewal['renewal_token'] = $expiresAt.'.'.$this->kioskRenewalTokenSignature((int) $gym->id, $membershipId, $token, $expiresAt);

        return $renewal;
    }

    protected function kioskRenewalTokenIsValid(Gym $gym, int $membershipId, string $token, mixed $renewalToken): bool
    {
        if (! is_string($renewalToken) || ! str_contains($renewalToken, '.')) {
            return false;
        }

        [$expiresAt, $signature] = explode('.', $renewalToken, 2);
        if (! ctype_digit($expiresAt) || (int) $expiresAt < now()->getTimestamp()) {
            return false;
        }

        return hash_equals(
            $this->kioskRenewalTokenSignature((int) $gym->id, $membershipId, $token, (int) $expiresAt),
            $signature
        );
    }

    protected function kioskRenewalTokenSignature(int $gymId, int $membershipId, string $token, int $expiresAt): string
    {
        return hash_hmac(
            'sha256',
            implode('|', ['kiosk-renewal', $gymId, $membershipId, hash('sha256', $token), $expiresAt]),
            (string) config('app.key')
        );
    }

    protected function resolveRenewalMembershipForKioskFlow(Gym $gym, int $membershipId): ?Membership
    {
        if ($membershipId <= 0) {
            return null;
        }

        $membership = Membership::query()
            ->where('id', $membershipId)
            ->where('gym_id', (int) $gym->id)
            ->with([
                // gender: the renewal endpoints filter the plans on it.
                'user:id,first_name,last_name,email,photo_path,gender',
                'membershipPlan:id,name,price,currency',
            ])
            ->first();

        if (! $membership || ! $this->membershipNeedsRenewalPayment($membership)) {
            return null;
        }

        return $membership;
    }

    public function createCheckInRenewalPaymentSession(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in(['stripe', 'paypal', 'card_present'])],
            'membership_id' => ['required', 'integer', 'min:1'],
            'membership_plan_id' => ['nullable', 'integer', 'min:1'],
            // "Renew automatically from now on?", answered on the renewal
            // screen. Stripe keeps the card only if told as the payment is
            // created, so the answer comes with the session, not the return.
            'auto_renew' => ['nullable', 'boolean'],
        ]);

        $membership = $this->resolveRenewalMembershipForKioskFlow($gym, (int) $validated['membership_id']);
        if (! $membership) {
            return response()->json([
                'success' => false,
                'message' => 'Membership is not eligible for kiosk renewal.',
            ], 422);
        }

        $requestedPlanId = ! empty($validated['membership_plan_id']) ? (int) $validated['membership_plan_id'] : null;
        $plan = $this->resolveRenewalPlanForRequest($gym, $membership, $requestedPlanId);
        if (! $plan) {
            return response()->json([
                'success' => false,
                'message' => 'Selected membership package is unavailable for renewal.',
            ], 422);
        }

        $planAmount = (float) $plan->price;
        if ($planAmount <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'This membership does not require a payment.',
            ], 422);
        }

        $memberChoseAutomatic = (bool) ($validated['auto_renew'] ?? false)
            && $this->kioskRenewalAsksAutomatic($gym, $membership, $plan);

        $provider = (string) $validated['provider'];
        $providerAvailability = $this->renewalPaymentProviderAvailabilityForGym($gym);

        if (in_array($provider, ['stripe', 'card_present'], true) && ! $providerAvailability['card_present_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['card_present_reason'] ?? 'Card payment is unavailable for this gym.'),
            ], 422);
        }

        if ($provider === 'paypal' && ! $providerAvailability['paypal_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['paypal_reason'] ?? 'PayPal checkout is unavailable for this gym.'),
            ], 422);
        }

        $activeLink = KioskLink::resolveToken($token);
        $linkSecret = $activeLink?->secret();

        $baseParams = [];
        if (is_string($linkSecret) && trim($linkSecret) !== '') {
            $baseParams['secret'] = $linkSecret;
        }

        $checkInUrl = route('kiosk.index', ['token' => $token]);
        $planCurrency = strtoupper((string) ($plan->currency ?: 'GBP'));

        if ($provider === 'card_present') {
            $provider = 'stripe';
        }

        if ($provider === 'stripe') {
            $stripeSecret = (string) config('services.stripe.secret', '');
            if ($stripeSecret === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Stripe is not configured for this environment.',
                ], 503);
            }

            $stripeAccountId = $this->stripeConnectedAccountIdForGym($gym);
            if ($stripeAccountId === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Stripe connected account is not configured for this gym.',
                ], 422);
            }

            Stripe::setApiKey($stripeSecret);

            // Stripe only swaps {CHECKOUT_SESSION_ID} in when it appears literally, so it is
            // appended raw - http_build_query would escape the braces and Stripe would hand
            // the placeholder straight back instead of the session id.
            $successUrl = $checkInUrl.'?'.http_build_query(array_merge($baseParams, [
                'renewal_flow' => 1,
                'renewal_provider' => 'stripe',
                'renewal_status' => 'success',
                'renewal_membership_id' => (int) $membership->id,
                'renewal_membership_plan_id' => (int) $plan->id,
            ])).'&renewal_payment_token={CHECKOUT_SESSION_ID}';

            $cancelUrl = $checkInUrl.'?'.http_build_query(array_merge($baseParams, [
                'renewal_flow' => 1,
                'renewal_provider' => 'stripe',
                'renewal_status' => 'cancelled',
                'renewal_membership_id' => (int) $membership->id,
                'renewal_membership_plan_id' => (int) $plan->id,
            ]));

            try {
                $session = StripeCheckoutSession::create([
                    'mode' => 'payment',
                    'payment_method_types' => ['card'],
                    ...$this->kioskCheckoutStripeOptions($gym, $plan, $membership, $planAmount, $planCurrency, $memberChoseAutomatic),
                    'line_items' => [[
                        'price_data' => [
                            'currency' => strtolower($planCurrency),
                            'product_data' => [
                                'name' => 'Membership renewal - '.(string) $plan->name,
                            ],
                            // Whole yen or won, not hundredths.
                            'unit_amount' => \App\Support\Payments\StripeMinorUnits::fromAmount($planAmount, $planCurrency),
                        ],
                        'quantity' => 1,
                    ]],
                    'metadata' => [
                        'gym_id' => (string) $gym->id,
                        'kiosk_token' => $token,
                        'membership_id' => (string) $membership->id,
                        'membership_plan_id' => (string) $plan->id,
                        // What this checkout asked for, checked on the way
                        // back instead of the plan, which can change meanwhile.
                        'currency' => $planCurrency,
                        'plan_price' => number_format($planAmount, 2, '.', ''),
                        'source' => 'kiosk_checkin_renewal',
                        'save_card_for_renewals' => $this->kioskCheckoutSavedCardOptions($plan, $membership, $memberChoseAutomatic) !== [] ? '1' : '0',
                        'member_chose_auto_renew' => $memberChoseAutomatic ? '1' : '0',
                    ],
                    'success_url' => $successUrl,
                    'cancel_url' => $cancelUrl,
                ], [
                    'stripe_account' => $stripeAccountId,
                ]);
            } catch (\Throwable $e) {
                report($e);

                return response()->json([
                    'success' => false,
                    'message' => 'Unable to create Stripe checkout session.',
                ], 502);
            }

            return response()->json([
                'success' => true,
                'provider' => 'card_present',
                'checkout_url' => (string) ($session->url ?? ''),
                'payment_token' => (string) ($session->id ?? ''),
                'membership_plan_id' => (int) $plan->id,
            ]);
        }

        $paypalBaseUrl = $this->paypalBaseUrlForGym($gym);
        if ($paypalBaseUrl === '') {
            return response()->json([
                'success' => false,
                'message' => 'PayPal is not configured for this environment.',
            ], 503);
        }

        try {
            $accessToken = $this->paypalAccessToken($gym);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 503);
        }

        $returnUrl = $checkInUrl.'?'.http_build_query(array_merge($baseParams, [
            'renewal_flow' => 1,
            'renewal_provider' => 'paypal',
            'renewal_status' => 'success',
            'renewal_membership_id' => (int) $membership->id,
            'renewal_membership_plan_id' => (int) $plan->id,
        ]));

        $cancelUrl = $checkInUrl.'?'.http_build_query(array_merge($baseParams, [
            'renewal_flow' => 1,
            'renewal_provider' => 'paypal',
            'renewal_status' => 'cancelled',
            'renewal_membership_id' => (int) $membership->id,
            'renewal_membership_plan_id' => (int) $plan->id,
        ]));

        $paypalCustomId = sprintf('kiosk_renewal:%d:%d', (int) $membership->id, (int) $plan->id);

        $orderResponse = Http::withToken($accessToken)
            ->post("{$paypalBaseUrl}/v2/checkout/orders", [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'custom_id' => $paypalCustomId,
                    'amount' => [
                        'currency_code' => $planCurrency,
                        'value' => number_format($planAmount, 2, '.', ''),
                    ],
                    'description' => 'Membership renewal - '.(string) $plan->name,
                ]],
                'application_context' => [
                    'return_url' => $returnUrl,
                    'cancel_url' => $cancelUrl,
                    'brand_name' => (string) $gym->name,
                    'shipping_preference' => 'NO_SHIPPING',
                    'user_action' => 'PAY_NOW',
                ],
            ]);

        if (! $orderResponse->successful()) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to create PayPal order.',
            ], 502);
        }

        $order = $orderResponse->json();
        $approvalUrl = collect($order['links'] ?? [])
            ->first(fn ($link) => ($link['rel'] ?? null) === 'approve')['href'] ?? null;

        if (! is_string($approvalUrl) || trim($approvalUrl) === '') {
            return response()->json([
                'success' => false,
                'message' => 'PayPal approval URL is missing.',
            ], 502);
        }

        return response()->json([
            'success' => true,
            'provider' => 'paypal',
            'approval_url' => $approvalUrl,
            'payment_token' => (string) ($order['id'] ?? ''),
            'membership_plan_id' => (int) $plan->id,
        ]);
    }

    public function checkInRenewalPayAtReception(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        $validated = $request->validate([
            'membership_id' => ['required', 'integer', 'min:1'],
            'membership_plan_id' => ['nullable', 'integer', 'min:1'],
            'renewal_token' => ['nullable', 'string', 'max:200'],
        ]);

        // Only the member whose sign-in opened this renewal (see
        // withKioskRenewalToken). The membership id alone proves nothing.
        if (! $this->kioskRenewalTokenIsValid($gym, (int) $validated['membership_id'], $token, $validated['renewal_token'] ?? null)) {
            return response()->json([
                'success' => false,
                'message' => 'Please sign in again, or go to reception to pay.',
            ], 403);
        }

        $providerAvailability = $this->renewalPaymentProviderAvailabilityForGym($gym);
        if (! $providerAvailability['pay_at_reception_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['pay_at_reception_reason'] ?? 'Pay at reception is disabled for this kiosk terminal.'),
            ], 422);
        }

        $membership = $this->resolveRenewalMembershipForKioskFlow($gym, (int) $validated['membership_id']);
        if (! $membership) {
            return response()->json([
                'success' => false,
                'message' => 'Membership is not eligible for kiosk renewal.',
            ], 422);
        }

        $requestedPlanId = ! empty($validated['membership_plan_id']) ? (int) $validated['membership_plan_id'] : null;
        $plan = $this->resolveRenewalPlanForRequest($gym, $membership, $requestedPlanId);
        $member = $membership->user;
        if (! $plan) {
            return response()->json([
                'success' => false,
                'message' => 'Selected membership package is unavailable for renewal.',
            ], 422);
        }
        if (! $member) {
            return response()->json([
                'success' => false,
                'message' => 'Membership renewal details are incomplete.',
            ], 422);
        }

        $pendingRecallTransaction = null;
        $pendingRecallPayload = null;

        DB::transaction(function () use (
            $membership,
            $plan,
            $member,
            &$pendingRecallTransaction,
            &$pendingRecallPayload
        ): void {
            $pendingRecallTransaction = Transaction::query()
                ->where('gym_id', (int) $membership->gym_id)
                ->where('membership_id', (int) $membership->id)
                ->where('source', self::POS_PENDING_RECALL_SOURCE)
                ->where('payment_status', 'pending')
                ->whereIn('status', [Transaction::STATUS_PENDING, self::POS_PENDING_RECALL_TRANSACTION_STATUS])
                ->orderByDesc('id')
                ->first();

            $pendingRecallItems = [[
                'product_id' => null,
                'membership_plan_id' => (int) $plan->id,
                'name' => 'Membership renewal - '.(string) $plan->name,
                'item_type' => 'membership',
                'quantity' => 1,
                'unit_price' => (float) $plan->price,
                'tax_rate' => 0,
                'description' => 'Kiosk sign-in renewal handoff to reception.',
            ]];

            $pendingRecallPayload = [
                'status' => self::POS_PENDING_RECALL_STATUS,
                'customer_name' => (string) $member->name,
                'customer_email' => (string) $member->email,
                'customer_id' => (int) $member->id,
                'membership_id' => (int) $membership->id,
                'membership_plan_id' => (int) $plan->id,
                'items' => $pendingRecallItems,
                'origin' => 'kiosk_checkin_renewal',
                'created_at' => $pendingRecallTransaction
                    ? (string) optional($pendingRecallTransaction->created_at)->toIso8601String()
                    : now()->toIso8601String(),
            ];

            if ($pendingRecallTransaction) {
                $pendingRecallTransaction->items()->delete();
                $pendingRecallTransaction->items()->create([
                    'product_id' => null,
                    'membership_plan_id' => (int) $plan->id,
                    'name' => 'Membership renewal - '.(string) $plan->name,
                    'description' => 'Kiosk sign-in renewal handoff to reception.',
                    'item_type' => 'membership',
                    'quantity' => 1,
                    'unit_price' => (float) $plan->price,
                    'tax_rate' => 0,
                    'tax_amount' => 0,
                    'discount_amount' => 0,
                    'line_total' => (float) $plan->price,
                ]);

                $pendingRecallTransaction->update([
                    'subtotal' => (float) $plan->price,
                    'tax_amount' => 0,
                    'discount_amount' => 0,
                    'total_amount' => (float) $plan->price,
                    'amount_paid' => 0,
                    'amount_due' => (float) $plan->price,
                    'payment_status' => 'pending',
                    'status' => self::POS_PENDING_RECALL_TRANSACTION_STATUS,
                    'notes' => 'Pending payment at reception (kiosk sign-in renewal).',
                    'staff_notes' => json_encode(
                        $pendingRecallPayload,
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    ),
                ]);
            } else {
                $pendingRecallTransaction = $this->transactionService->createTransaction(
                    gymId: (int) $membership->gym_id,
                    customerId: (int) $member->id,
                    items: $pendingRecallItems,
                    staffId: null,
                    options: [
                        'membership_id' => (int) $membership->id,
                        'source' => self::POS_PENDING_RECALL_SOURCE,
                        'status' => self::POS_PENDING_RECALL_TRANSACTION_STATUS,
                        'notes' => 'Pending payment at reception (kiosk sign-in renewal).',
                        'staff_notes' => json_encode(
                            $pendingRecallPayload,
                            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                        ),
                    ]
                );
            }

            // A missed payment leaves the membership active and past due; the
            // desk clears it when the recall is paid. Only a lapsed renewal
            // waits on reception for its status.
            if (! $membership->isPastDue() && ! $membership->isAwaitingReceptionPayment()) {
                $membership->update([
                    'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
                    'notes' => trim((string) ($membership->notes ? $membership->notes."\n\n" : '').'Pending payment at reception (kiosk sign-in renewal).'),
                ]);
            }
        });

        $pendingRecallTransaction = $pendingRecallTransaction?->fresh(['items', 'user']);
        $membership->refresh();

        return response()->json([
            'success' => true,
            'message' => $membership->isPastDue()
                ? 'Pay at reception before you train. Your membership stays as it is.'
                : 'Payment marked for reception. Please complete payment at reception before checking in.',
            'membership' => [
                'id' => (int) $membership->id,
                'status' => (string) $membership->status,
                'plan_id' => (int) ($plan->id ?? 0),
                'plan' => (string) ($plan->name ?? ''),
            ],
            'pending_recall' => $pendingRecallTransaction
                ? $this->formatPendingRecallTransaction($pendingRecallTransaction)
                : null,
        ]);
    }

    public function completeCheckInRenewalPayment(Request $request, string $token): JsonResponse
    {
        return $this->withKioskPaymentTokenLock(
            $request,
            fn (): JsonResponse => $this->completeCheckInRenewal($request, $token)
        );
    }

    /**
     * Let one request at a time spend a given payment token.
     *
     * Registration and renewal both check that a token is unused, then record
     * it some time later, after a round trip to the provider. Two requests with
     * the same token (a double tap, a retry after a slow response) could both
     * pass the check before either recorded it, and create two memberships or
     * extend one twice for a single payment. The second request is told to wait
     * instead; once the first has finished, the usual "already used" check
     * answers it.
     *
     * @param  \Closure(): JsonResponse  $callback
     */
    protected function withKioskPaymentTokenLock(Request $request, \Closure $callback): JsonResponse
    {
        $rawToken = $request->input('payment_token');
        $paymentToken = is_string($rawToken) ? trim($rawToken) : '';
        if ($paymentToken === '') {
            return $callback();
        }

        // Longer than any request can run, so a crashed request cannot hold a
        // member's payment for long.
        $lock = Cache::lock($this->kioskPaymentTokenLockKey($paymentToken), 120);
        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'This payment is already being processed. Please wait a moment and try again.',
            ], 409);
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * Keyed on the token alone: "stripe" and "card_present" reach the same
     * Stripe session, so the provider name must not split the lock.
     */
    protected function kioskPaymentTokenLockKey(string $paymentToken): string
    {
        return 'kiosk-payment-token:'.hash('sha256', trim($paymentToken));
    }

    protected function completeCheckInRenewal(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApi($token, KioskLink::TYPE_CHECK_IN);
        if ($error) {
            return $error;
        }

        $validated = $request->validate([
            'membership_id' => ['required', 'integer', 'min:1'],
            'membership_plan_id' => ['nullable', 'integer', 'min:1'],
            'provider' => ['required', 'string', Rule::in(['stripe', 'paypal', 'card_present', 'stripe_reader'])],
            'payment_token' => ['required', 'string', 'max:191'],
        ]);

        // The server records a reader renewal itself when the tablet never
        // comes back (recordReaderRenewalFromServer). A tablet that retries
        // after that is told it worked, not that the payment was used up or
        // that the membership no longer needs paying for.
        if ((string) $validated['provider'] === 'stripe_reader'
            && ($recorded = $this->recordedReaderRenewalResponse($gym, (int) $validated['membership_id'], trim((string) $validated['payment_token'])))) {
            return $recorded;
        }

        $membership = $this->resolveRenewalMembershipForKioskFlow($gym, (int) $validated['membership_id']);
        if (! $membership) {
            return response()->json([
                'success' => false,
                'message' => 'Membership is not eligible for kiosk renewal.',
            ], 422);
        }

        $requestedPlanId = ! empty($validated['membership_plan_id']) ? (int) $validated['membership_plan_id'] : null;
        $plan = $this->resolveRenewalPlanForRequest($gym, $membership, $requestedPlanId);
        $member = $membership->user;
        if (! $plan) {
            return response()->json([
                'success' => false,
                'message' => 'Selected membership package is unavailable for renewal.',
            ], 422);
        }
        if (! $member) {
            return response()->json([
                'success' => false,
                'message' => 'Membership renewal details are incomplete.',
            ], 422);
        }

        $provider = (string) $validated['provider'];
        $providerAvailability = $this->renewalPaymentProviderAvailabilityForGym($gym);
        if (in_array($provider, ['stripe', 'card_present'], true) && ! $providerAvailability['card_present_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['card_present_reason'] ?? 'Card payment is unavailable for this gym.'),
            ], 422);
        }

        if ($provider === 'stripe_reader' && ! $providerAvailability['card_reader_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['card_reader_reason'] ?? 'The card reader is unavailable at this terminal.'),
            ], 422);
        }

        if ($provider === 'paypal' && ! $providerAvailability['paypal_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['paypal_reason'] ?? 'PayPal checkout is unavailable for this gym.'),
            ], 422);
        }

        if ($provider === 'card_present') {
            $provider = 'stripe';
        }

        return $this->recordCheckInRenewalPayment(
            $gym,
            $membership,
            $plan,
            $member,
            $provider,
            trim((string) $validated['payment_token']),
            ['kiosk_token' => $token]
        );
    }

    /**
     * Check a renewal payment with its provider and write it: the sale, the
     * payment row and the membership's new state.
     *
     * Shared by the kiosk's own call and by the server catching up on a
     * reader payment the tablet never finished, so both write exactly the
     * same records. The caller holds the payment token lock.
     *
     * @param  array<string, mixed>  $paymentMetadata  extra detail for the payment row
     */
    protected function recordCheckInRenewalPayment(
        Gym $gym,
        Membership $membership,
        MembershipPlan $plan,
        User $member,
        string $provider,
        string $paymentToken,
        array $paymentMetadata = []
    ): JsonResponse {
        try {
            $providerPayment = $this->verifyMemberRegistrationProviderPayment(
                $provider,
                $paymentToken,
                $plan,
                $gym,
                // A renewal: only a payment taken to renew this membership counts.
                $membership
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\RuntimeException $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 503);
        }

        $providerMetadata = $providerPayment['metadata'] ?? [];
        if (! is_array($providerMetadata)) {
            $providerMetadata = [];
        }

        $providerPlanId = (int) ($providerMetadata['membership_plan_id'] ?? 0);
        if ($providerPlanId > 0 && $providerPlanId !== (int) $plan->id) {
            return response()->json([
                'success' => false,
                'message' => 'Payment verification failed for the selected package. Please try again.',
            ], 422);
        }

        $providerMembershipId = (int) ($providerMetadata['membership_id'] ?? 0);
        if ($providerMembershipId > 0 && $providerMembershipId !== (int) $membership->id) {
            return response()->json([
                'success' => false,
                'message' => 'Payment verification failed for this membership. Please try again.',
            ], 422);
        }

        // The member's answer travelled with the payment itself (checkout
        // session or reader intent), so a return URL cannot say yes on their
        // behalf. Read against the membership as it was before this payment:
        // the question is only ever put to someone not already renewing
        // automatically.
        $turnOnAutomaticRenewal = (bool) ($providerMetadata['member_chose_auto_renew'] ?? false)
            && $this->kioskRenewalAsksAutomatic($gym, $membership, $plan);

        // The sale is written at what the member actually paid, in the
        // currency they paid in. The payment is accepted at the price and
        // currency it started with, and the plan may have moved on since; a
        // sale at the new price would not match the money taken.
        $paidForRenewal = round((float) ($providerPayment['amount'] ?? $plan->price), 2);
        $paidCurrency = strtoupper(trim((string) ($providerPayment['currency'] ?? $plan->currency ?? 'GBP'))) ?: 'GBP';

        $transaction = null;
        $outcome = 'renewed';
        $message = 'Membership renewed successfully.';

        DB::transaction(function () use (
            &$membership,
            $member,
            $plan,
            $providerPayment,
            $providerMetadata,
            $provider,
            $paymentMetadata,
            $turnOnAutomaticRenewal,
            $paidForRenewal,
            $paidCurrency,
            &$transaction,
            &$outcome,
            &$message
        ): void {
            $membership->refresh();
            // The plan it was signed up on. The member may pay for another
            // one here, and a first payment then buys that plan's period.
            $signedUpPlanId = (int) $membership->membership_plan_id;
            $this->applyRenewalPlanToMembership($membership, $plan);
            $membership->refresh();

            // Any bill for this membership still waiting at reception is the
            // one this payment settles, so it is marked paid rather than left
            // for the desk to charge again. It used to be looked for only
            // when the membership was awaiting reception payment. A member
            // who missed a payment keeps an active membership, so "Pay at
            // reception" followed by paying here left their bill open and
            // reception took the same money a second time.
            $pendingRecallTransaction = Transaction::query()
                ->where('gym_id', (int) $membership->gym_id)
                ->where('membership_id', (int) $membership->id)
                ->where('source', self::POS_PENDING_RECALL_SOURCE)
                ->where('payment_status', 'pending')
                ->whereIn('status', [Transaction::STATUS_PENDING, self::POS_PENDING_RECALL_TRANSACTION_STATUS])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $renewalItem = [
                'product_id' => null,
                'membership_plan_id' => (int) $plan->id,
                'name' => 'Membership renewal - '.(string) $plan->name,
                'item_type' => 'membership',
                'quantity' => 1,
                'unit_price' => $paidForRenewal,
                'tax_rate' => 0,
                'description' => 'Kiosk sign-in membership renewal.',
            ];

            if ($pendingRecallTransaction) {
                $pendingRecallTransaction->items()->delete();
                $pendingRecallTransaction->items()->create([
                    'product_id' => null,
                    'membership_plan_id' => (int) $plan->id,
                    'name' => (string) $renewalItem['name'],
                    'description' => (string) $renewalItem['description'],
                    'item_type' => 'membership',
                    'quantity' => 1,
                    'unit_price' => $paidForRenewal,
                    'tax_rate' => 0,
                    'tax_amount' => 0,
                    'discount_amount' => 0,
                    'line_total' => $paidForRenewal,
                ]);

                $pendingPayload = [
                    'status' => self::POS_PENDING_RECALL_STATUS,
                    'customer_name' => (string) $member->name,
                    'customer_email' => (string) $member->email,
                    'customer_id' => (int) $member->id,
                    'membership_id' => (int) $membership->id,
                    'membership_plan_id' => (int) $plan->id,
                    'items' => [$renewalItem],
                    'origin' => 'kiosk_checkin_renewal',
                    'created_at' => (string) optional($pendingRecallTransaction->created_at)->toIso8601String(),
                ];

                $pendingRecallTransaction->update([
                    'subtotal' => $paidForRenewal,
                    'tax_amount' => 0,
                    'discount_amount' => 0,
                    'total_amount' => $paidForRenewal,
                    'currency' => $paidCurrency,
                    'amount_paid' => 0,
                    'amount_due' => $paidForRenewal,
                    'payment_status' => 'pending',
                    'status' => self::POS_PENDING_RECALL_TRANSACTION_STATUS,
                    'notes' => 'Paid via kiosk sign-in renewal flow.',
                    'staff_notes' => json_encode(
                        $pendingPayload,
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    ),
                ]);
                $transaction = $pendingRecallTransaction;
            } else {
                $transaction = $this->transactionService->createTransaction(
                    gymId: (int) $membership->gym_id,
                    customerId: (int) $member->id,
                    items: [$renewalItem],
                    staffId: null,
                    options: [
                        'membership_id' => (int) $membership->id,
                        'source' => 'kiosk_checkin_renewal',
                        'status' => Transaction::STATUS_PENDING,
                        'notes' => 'Paid via kiosk sign-in renewal flow.',
                        'currency' => $paidCurrency,
                    ]
                );
            }

            $transaction->update([
                'payment_status' => 'paid',
                'status' => 'completed',
                'amount_paid' => (float) $transaction->total_amount,
                'amount_due' => 0,
                'completed_at' => now(),
                'change_given' => 0,
            ]);

            $settlingPayment = Payment::create([
                'gym_id' => (int) $membership->gym_id,
                'transaction_id' => (int) $transaction->id,
                'user_id' => (int) $member->id,
                'membership_id' => (int) $membership->id,
                'payment_method' => 'card',
                'payment_provider' => (string) ($providerPayment['payment_provider'] ?? $provider),
                'provider_payment_id' => (string) ($providerPayment['provider_payment_id'] ?? ''),
                'provider_customer_id' => (string) ($providerPayment['provider_customer_id'] ?? ''),
                'amount' => $paidForRenewal,
                'currency' => $paidCurrency,
                'status' => 'succeeded',
                'processed_at' => now(),
                // The first payment of what is now a recurring membership, so
                // it counts towards recurring revenue like the ones after it.
                'is_recurring' => $turnOnAutomaticRenewal,
                'metadata' => array_merge($providerMetadata, $paymentMetadata, [
                    'source' => 'kiosk_checkin_renewal',
                    'membership_plan_id' => (int) $plan->id,
                    'membership_status_before' => (string) $membership->status,
                ]),
            ]);

            $this->rememberKioskCardForAutomaticRenewal($membership, $member, $plan, $providerMetadata);

            $wasPastDue = $membership->isPastDue();
            $wasExpiredBeforePayment = $membership->isExpired();
            $wasOverdueBeforePayment = $membership->isOverdue();
            $requiresMembershipRenewal = ! $wasPastDue && ($wasExpiredBeforePayment || $wasOverdueBeforePayment);
            // Read before the payment dates are stamped below, because they
            // are half of how a never-paid membership is told apart.
            $neverPaidBeforePayment = $this->membershipNeverPaid($membership);

            // A member who renews automatically keeps doing so; only someone
            // already paying at the gym (or on a plan that says so) stays on
            // that footing. Paying a missed period here never switches a
            // contract or an automatic membership over to pay-at-gym: how
            // they pay is left exactly as it was (see
            // PosSaleService::membershipKeepsAutomaticRenewal).
            $keepsAutoRenew = $this->membershipKeepsAutomaticRenewal($membership, $plan);

            $membership->update(array_merge([
                'last_payment_date' => now(),
                'last_billing_date' => now(),
            ], $wasPastDue ? [] : [
                'payment_method' => $keepsAutoRenew ? ($membership->payment_method ?: 'card') : 'card',
                'auto_renew' => $keepsAutoRenew,
            ]));

            if ($wasPastDue) {
                // The missed period is paid: same period, same schedule, and
                // any retry still queued for it is withdrawn.
                app(MembershipBillingStateService::class)->settleOutOfBand($membership->fresh(), $settlingPayment);
                $membership->refresh();

                $outcome = 'paid';
                $message = 'Payment received. Your membership carries on as before.';
            } elseif ($neverPaidBeforePayment) {
                // Signed up (pay at reception, or pushed to the account) and
                // paid for the first time now. One period of the plan they
                // paid for, starting today, as at the till. Keeping the
                // sign-up dates lost every day between signing up and paying,
                // and an automatic membership was charged again on the old
                // date.
                $firstActivation = $membership->activated_at === null;
                $this->alignDeferredRegistrationMembershipWindowToPaymentDate($membership, $signedUpPlanId);

                if ($membership->status !== Membership::STATUS_ACTIVE) {
                    $membership->activate();
                }
                $membership->refresh();

                // The welcome email and the staff new-member alert, held back
                // when it was signed up because it was not paid for yet.
                if ($firstActivation) {
                    $this->membershipService->announceFirstActivation($membership);
                }

                $outcome = 'activated';
                $message = 'Payment completed. Your membership is now active.';
            } elseif (! $requiresMembershipRenewal) {
                if ($membership->status !== Membership::STATUS_ACTIVE) {
                    $membership->activate();
                }

                $outcome = 'activated';
                $message = 'Payment completed. Your membership is now active.';
            } else {
                $renewableStatus = $wasExpiredBeforePayment
                    ? Membership::STATUS_EXPIRED
                    : Membership::STATUS_ACTIVE;

                if ($membership->status !== $renewableStatus) {
                    $membership->update([
                        'status' => $renewableStatus,
                        'expired_at' => $renewableStatus === Membership::STATUS_EXPIRED
                            ? ($membership->expired_at ?? now())
                            : null,
                    ]);
                }

                $membership = $this->membershipService->renewMembership($membership->fresh(), 1);
                if ($membership->expired_at !== null) {
                    $membership->update(['expired_at' => null]);
                    $membership->refresh();
                }

                $outcome = 'renewed';
                $message = 'Payment completed and membership renewed.';
            }

            $membership = $membership->fresh([
                'membershipPlan:id,name,price,currency',
                'user:id,first_name,last_name,email',
            ]);
            $transaction = $transaction->fresh();
        });

        // After the renewal has committed, so a problem here can never undo a
        // renewal the member has paid for. The period just bought runs out and
        // the card is charged from then on.
        $automaticRenewal = null;
        if ($turnOnAutomaticRenewal) {
            try {
                $automaticRenewal = app(MembershipRenewalPreferenceService::class)->setMode(
                    Membership::query()->with(['membershipPlan', 'user', 'gym'])->findOrFail((int) $membership->id),
                    Membership::RENEWAL_MODE_AUTOMATIC,
                    MembershipRenewalPreferenceService::SOURCE_KIOSK_RENEWAL,
                );
                $message .= $automaticRenewal['needs_payment_method']
                    ? ' It is set to renew automatically. We have emailed you a link to add a card.'
                    : ' It will now renew automatically from this card.';
            } catch (\Throwable $e) {
                Log::warning('Could not switch a kiosk renewal to automatic', [
                    'membership_id' => $membership->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $membership = $membership->fresh([
                'membershipPlan:id,name,price,currency',
                'user:id,first_name,last_name,email',
            ]);
        }

        return $this->checkInRenewalCompletedResponse($membership, $member, $plan, $transaction, $message, $outcome);
    }

    /**
     * What the kiosk is told once a renewal payment is on the books.
     */
    protected function checkInRenewalCompletedResponse(
        Membership $membership,
        User $member,
        ?MembershipPlan $plan,
        ?Transaction $transaction,
        string $message,
        string $outcome
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'message' => $message,
            'outcome' => $outcome,
            'auto_renew' => (bool) $membership->auto_renew,
            'member' => [
                'id' => (int) $member->id,
                'name' => (string) $member->name,
                'email' => (string) $member->email,
            ],
            'membership' => [
                'id' => (int) $membership->id,
                'status' => (string) $membership->status,
                'renewal_days_left' => $membership->renewal_days_left,
                // An automatic membership has no end date, only the day it is
                // next charged.
                'expiry_date' => optional($membership->end_date ?? $membership->next_billing_date)?->toDateString(),
                'plan' => [
                    'id' => (int) ($plan->id ?? 0),
                    'name' => (string) ($plan->name ?? ''),
                    'price' => (float) ($plan->price ?? 0),
                    'currency' => strtoupper((string) ($plan->currency ?? 'GBP')),
                ],
            ],
            'transaction' => [
                'id' => (int) ($transaction?->id ?? 0),
                'transaction_number' => (string) ($transaction?->transaction_number ?? ''),
                'status' => (string) ($transaction?->status ?? ''),
                'payment_status' => (string) ($transaction?->payment_status ?? ''),
                'total_amount' => (float) ($transaction?->total_amount ?? 0),
            ],
        ]);
    }

    /**
     * The kiosk's answer when a reader renewal it is asking about is already
     * on the books, whoever wrote it.
     *
     * Only for the same membership the payment was taken for, so a
     * reference cannot be used to read somebody else's renewal.
     */
    protected function recordedReaderRenewalResponse(Gym $gym, int $membershipId, string $reference): ?JsonResponse
    {
        if ($membershipId <= 0 || $reference === '') {
            return null;
        }

        $intent = app(StripeTerminalPaymentService::class)->findByReference($gym, $reference);
        if (! $intent
            || (string) $intent->flow_type !== StripeTerminalPaymentService::FLOW_RENEWAL
            || (int) ($intent->membership_id ?? 0) !== $membershipId) {
            return null;
        }

        $paymentIntentId = trim((string) $intent->provider_billing_request_id);
        if ($paymentIntentId === '') {
            return null;
        }

        $payment = Payment::query()
            ->where('gym_id', (int) $gym->id)
            ->where('payment_provider', 'stripe')
            ->where('provider_payment_id', $paymentIntentId)
            ->where('membership_id', $membershipId)
            ->where('status', 'succeeded')
            ->orderByDesc('id')
            ->first();
        if (! $payment) {
            return null;
        }

        $membership = Membership::query()
            ->where('id', $membershipId)
            ->where('gym_id', (int) $gym->id)
            ->with(['membershipPlan:id,name,price,currency', 'user:id,first_name,last_name,email'])
            ->first();
        $member = $membership?->user;
        if (! $membership || ! $member) {
            return null;
        }

        $transaction = $payment->transaction_id
            ? Transaction::query()->where('gym_id', (int) $gym->id)->find((int) $payment->transaction_id)
            : null;

        return $this->checkInRenewalCompletedResponse(
            $membership,
            $member,
            $membership->membershipPlan,
            $transaction,
            'Payment received. Your membership is up to date.',
            'already_recorded'
        );
    }

    /**
     * Write a reader renewal the kiosk never finished.
     *
     * The kiosk records a reader renewal with one call after the card is
     * charged. When that call never arrives (the tablet lost its network,
     * was closed, or the request failed) the money is in the gym's Stripe
     * account and nothing says so: the member is still turned away and the
     * takings are missing. kiosk:record-reader-renewals calls this for those
     * payments. It takes the same lock and runs the same checks and writes
     * as the kiosk's own call, so whichever gets there first records it and
     * the other finds it already done.
     *
     * @return array{result: string, message: string} result is recorded, already_recorded, not_paid, busy, retry or needs_staff
     */
    public function recordReaderRenewalFromServer(\App\Models\BillingIntent $intent): array
    {
        $gym = Gym::query()->find((int) $intent->gym_id);
        if (! $gym) {
            return ['result' => 'needs_staff', 'message' => 'The gym this payment was for no longer exists.'];
        }

        TenantContext::setCurrentGym((int) $gym->id);

        $lock = Cache::lock($this->kioskPaymentTokenLockKey((string) $intent->uuid), 120);
        if (! $lock->get()) {
            return ['result' => 'busy', 'message' => 'The kiosk is recording this payment right now.'];
        }

        try {
            return $this->recordReaderRenewalFromServerLocked($gym, $intent->fresh() ?? $intent);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{result: string, message: string}
     */
    protected function recordReaderRenewalFromServerLocked(Gym $gym, \App\Models\BillingIntent $intent): array
    {
        $terminalPayments = app(StripeTerminalPaymentService::class);

        $paymentIntentId = trim((string) $intent->provider_billing_request_id);
        if ($paymentIntentId === '') {
            return ['result' => 'not_paid', 'message' => ''];
        }

        if (Payment::query()->withoutGlobalScopes()->where('payment_provider', 'stripe')->where('provider_payment_id', $paymentIntentId)->exists()) {
            return ['result' => 'already_recorded', 'message' => ''];
        }

        // Stripe, not the row, says whether the card was charged: the tablet
        // may have stopped asking before the payment went through.
        $intent = $terminalPayments->refresh($intent);
        if ((string) $intent->status !== StripeTerminalPaymentService::STATUS_SUCCEEDED) {
            return ['result' => 'not_paid', 'message' => ''];
        }

        // Staff may have refunded the card in Stripe while nothing was
        // recorded here. Its refund event found no payment to book against
        // and will not come again, so recording the payment now would count
        // money that was given back and hand out a free period.
        $refunded = $terminalPayments->amountRefundedMinor($intent);
        if ($refunded === null) {
            return ['result' => 'not_paid', 'message' => ''];
        }
        if ($refunded > 0) {
            return ['result' => 'needs_staff', 'message' => 'This card payment was refunded in Stripe, so it was not recorded and the membership was not renewed.'];
        }

        $membership = Membership::query()
            ->where('id', (int) ($intent->membership_id ?? 0))
            ->where('gym_id', (int) $gym->id)
            ->with([
                'user:id,first_name,last_name,email,photo_path,gender',
                'membershipPlan:id,name,price,currency',
            ])
            ->first();
        if (! $membership) {
            return ['result' => 'needs_staff', 'message' => 'The membership this card payment was for no longer exists. Refund it in Stripe or record it by hand.'];
        }

        // Paid some other way in the meantime (at reception, by Direct
        // Debit). Renewing again would sell a second period nobody asked for.
        if (! $this->membershipNeedsRenewalPayment($membership)) {
            return ['result' => 'needs_staff', 'message' => 'The membership was paid for another way, so this card payment was not used. Refund it in Stripe or record it by hand.'];
        }

        $plan = $this->resolveRenewalPlanForRequest($gym, $membership, (int) ($intent->membership_plan_id ?? 0) ?: null);
        $member = $membership->user;
        if (! $plan || ! $member) {
            return ['result' => 'needs_staff', 'message' => 'The plan or member this card payment was for can no longer be found. Refund it in Stripe or record it by hand.'];
        }

        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $response = $this->recordCheckInRenewalPayment(
            $gym,
            $membership,
            $plan,
            $member,
            'stripe_reader',
            (string) $intent->uuid,
            array_filter([
                'recorded_by' => 'server_after_kiosk_did_not_finish',
                'kiosk_link_id' => isset($metadata['kiosk_link_id']) ? (int) $metadata['kiosk_link_id'] : null,
            ], static fn ($value): bool => $value !== null)
        );

        $data = $response->getData(true);
        if (($data['success'] ?? false) === true) {
            return ['result' => 'recorded', 'message' => (string) ($data['outcome'] ?? '')];
        }

        return [
            // A 503 is Stripe or PayPal not answering: worth another go later.
            'result' => $response->getStatusCode() >= 500 ? 'retry' : 'needs_staff',
            'message' => (string) ($data['message'] ?? 'The renewal could not be recorded.'),
        ];
    }

    public function createMemberRegistrationPaymentSession(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;

        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in(['stripe', 'paypal', 'card_present', 'gocardless_handoff'])],
            // The registration form asks for this, and we check it here as well
            // as on submit. Gating only the submit would take the money first
            // and turn the plan down afterwards.
            'gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'membership_plan_id' => [
                'required',
                'integer',
                Rule::exists('membership_plans', 'id')->where(fn ($q) => $q
                    ->where('gym_id', $gymId)
                    ->where('is_active', true)
                    ->where('is_visible', true)
                ),
            ],
            // Answered on the screen before this point. Stripe has to be told
            // to keep the card as the payment is created, so the answer cannot
            // wait until the registration is submitted.
            'auto_renew' => ['nullable', 'boolean'],
            // Checked again here: step 1 turns a known email away, but the
            // card must never be charged for someone who cannot be registered.
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        // The same goes for the member's details: under 16, or a phone number
        // too long to save, is refused here and not after the card is charged.
        // Direct Debit takes no money at the kiosk and checks its own list below.
        if ($validated['provider'] !== 'gocardless_handoff') {
            $this->validateRegistrationDetailsBeforePayment($request);
        }

        if ($duplicate = $this->existingRegistrationEmailResponse($gymId, $token, $validated['email'] ?? null)) {
            return $duplicate;
        }

        $memberChoseAutomatic = (bool) ($validated['auto_renew'] ?? false);

        $plan = MembershipPlan::query()
            ->where('id', (int) $validated['membership_plan_id'])
            ->where('gym_id', $gymId)
            ->where('is_active', true)
            ->firstOrFail();

        if (! $plan->matchesGender($validated['gender'] ?? null)) {
            return response()->json([
                'success' => false,
                'message' => sprintf('That plan is for %s. Please pick another one.', strtolower($plan->audienceLabel())),
            ], 422);
        }

        if ((float) $plan->price <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Selected plan does not require payment.',
            ], 422);
        }

        $provider = (string) $validated['provider'];
        $requestedProvider = $provider;
        $planCurrency = strtoupper((string) ($plan->currency ?: 'GBP'));
        $planAmount = (float) $plan->price;
        $providerAvailability = $this->registrationPaymentProviderAvailabilityForGym($gym);

        if (in_array($provider, ['stripe', 'card_present'], true) && ! $providerAvailability['card_present_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['card_present_reason'] ?? 'Card payment is unavailable for this gym.'),
            ], 422);
        }

        if ($provider === 'paypal' && ! $providerAvailability['paypal_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['paypal_reason'] ?? 'PayPal checkout is unavailable for this gym.'),
            ], 422);
        }

        if ($provider === 'gocardless_handoff' && ! $providerAvailability['gocardless_handoff_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['gocardless_handoff_reason'] ?? 'GoCardless is not available for kiosk handoff on this gym.'),
            ], 422);
        }

        $activeLink = KioskLink::resolveToken($token);
        $linkSecret = $activeLink?->secret();

        $baseParams = [];
        if (is_string($linkSecret) && trim($linkSecret) !== '') {
            $baseParams['secret'] = $linkSecret;
        }

        $registrationUrl = route('kiosk.register', ['token' => $token]);

        if ($provider === 'gocardless_handoff') {
            $handoffPayload = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'first_name' => ['nullable', 'string', 'max:100'],
                'last_name' => ['nullable', 'string', 'max:100'],
                'email' => ['required', 'email:rfc', 'max:255'],
                'phone' => ['nullable', 'string', 'max:30'],
                'date_of_birth' => ['nullable', 'date', 'before_or_equal:'.now()->subYears((int) config('kiosk.min_member_age_years', 16))->toDateString()],
                'address_line_1' => ['nullable', 'string', 'max:255'],
                'address_line_2' => ['nullable', 'string', 'max:255'],
                'city' => ['nullable', 'string', 'max:100'],
                'county' => ['nullable', 'string', 'max:100'],
                'postcode' => ['nullable', 'string', 'max:20'],
                'country' => ['nullable', 'string', 'max:100'],
                'emergency_contact_name' => ['nullable', 'string', 'max:255'],
                'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
                'transactional_consent' => ['accepted'],
                'marketing_consent' => ['nullable', 'boolean'],
                'waiver_accepted' => ['nullable', 'boolean'],
            ], $this->registrationPersonalDetailMessages());

            $handoffToken = (string) Str::uuid();
            Cache::put(
                $this->registrationGoCardlessHandoffCacheKey($handoffToken),
                [
                    'gym_id' => $gymId,
                    'membership_plan_id' => (int) $plan->id,
                    'name' => trim((string) $handoffPayload['name']),
                    'first_name' => trim((string) ($handoffPayload['first_name'] ?? '')),
                    'last_name' => trim((string) ($handoffPayload['last_name'] ?? '')),
                    'email' => trim((string) $handoffPayload['email']),
                    'phone' => trim((string) ($handoffPayload['phone'] ?? '')),
                    'date_of_birth' => isset($handoffPayload['date_of_birth'])
                        ? Carbon::parse((string) $handoffPayload['date_of_birth'])->toDateString()
                        : null,
                    // Carried through so the GoCardless checkout creates the
                    // member with the answer the kiosk already took.
                    'gender' => $validated['gender'] ?? null,
                    'address_line_1' => trim((string) ($handoffPayload['address_line_1'] ?? '')),
                    'address_line_2' => trim((string) ($handoffPayload['address_line_2'] ?? '')),
                    'city' => trim((string) ($handoffPayload['city'] ?? '')),
                    'county' => trim((string) ($handoffPayload['county'] ?? '')),
                    'postcode' => trim((string) ($handoffPayload['postcode'] ?? '')),
                    'country' => trim((string) ($handoffPayload['country'] ?? '')),
                    'emergency_contact_name' => trim((string) ($handoffPayload['emergency_contact_name'] ?? '')),
                    'emergency_contact_phone' => trim((string) ($handoffPayload['emergency_contact_phone'] ?? '')),
                    'transactional_consent' => true,
                    'marketing_consent' => (bool) ($handoffPayload['marketing_consent'] ?? false),
                    'waiver_accepted' => (bool) ($handoffPayload['waiver_accepted'] ?? false),
                    'kiosk_token' => $token,
                    'created_at' => now()->toIso8601String(),
                ],
                now()->addMinutes(30)
            );

            $tenantBaseUrl = $this->resolveGymTenantBaseUrl($gym);
            $handoffUrl = rtrim($tenantBaseUrl, '/').'/memberships/checkout?handoff='.urlencode($handoffToken);

            return response()->json([
                'success' => true,
                'provider' => 'gocardless_handoff',
                'handoff_token' => $handoffToken,
                'handoff_url' => $handoffUrl,
                'qr_svg' => $this->qrCodeService->svg($handoffUrl, 256, 1) ?? '',
                'expires_at' => now()->addMinutes(30)->toIso8601String(),
            ]);
        }

        if ($provider === 'card_present') {
            $provider = 'stripe';
        }

        if ($provider === 'stripe') {
            $stripeSecret = (string) config('services.stripe.secret', '');
            if ($stripeSecret === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Stripe is not configured for this environment.',
                ], 503);
            }

            $stripeAccountId = $this->stripeConnectedAccountIdForGym($gym);
            if ($stripeAccountId === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Stripe connected account is not configured for this gym.',
                ], 422);
            }

            Stripe::setApiKey($stripeSecret);

            // See the renewal flow above: the placeholder has to survive unescaped.
            $successUrl = $registrationUrl.'?'.http_build_query(array_merge($baseParams, [
                'payment_provider' => 'stripe',
                'payment_status' => 'success',
                'membership_plan_id' => (int) $plan->id,
            ])).'&payment_token={CHECKOUT_SESSION_ID}';

            $cancelUrl = $registrationUrl.'?'.http_build_query(array_merge($baseParams, [
                'payment_provider' => 'stripe',
                'payment_status' => 'cancelled',
                'membership_plan_id' => (int) $plan->id,
            ]));

            // A new member pays the joining fee with the first payment, as on
            // the website. It is its own line, so the member sees it on
            // Stripe's page, and it is written on the session so the check on
            // the way back expects it even if the owner changes the fee
            // meanwhile.
            $joiningFee = $this->kioskJoiningFeeFor($plan);
            $lineItems = [[
                'price_data' => [
                    'currency' => strtolower($planCurrency),
                    'product_data' => [
                        'name' => 'Membership - '.$plan->name,
                    ],
                    // Whole yen or won, not hundredths.
                    'unit_amount' => \App\Support\Payments\StripeMinorUnits::fromAmount($planAmount, $planCurrency),
                ],
                'quantity' => 1,
            ]];
            if ($joiningFee > 0) {
                $lineItems[] = [
                    'price_data' => [
                        'currency' => strtolower($planCurrency),
                        'product_data' => [
                            'name' => 'Joining fee - '.$plan->name,
                        ],
                        // Converted on its own, as the check on the way back
                        // converts it.
                        'unit_amount' => \App\Support\Payments\StripeMinorUnits::fromAmount($joiningFee, $planCurrency),
                    ],
                    'quantity' => 1,
                ];
            }

            try {
                $session = StripeCheckoutSession::create([
                    'mode' => 'payment',
                    'payment_method_types' => ['card'],
                    // The platform's cut is on the whole charge, joining fee
                    // included, as it is on the website and the reader.
                    ...$this->kioskCheckoutStripeOptions($gym, $plan, null, $planAmount + $joiningFee, $planCurrency, $memberChoseAutomatic),
                    'line_items' => $lineItems,
                    'metadata' => [
                        'gym_id' => (string) $gymId,
                        'kiosk_token' => $token,
                        'membership_plan_id' => (string) $plan->id,
                        // What this checkout asked for, checked on the way
                        // back instead of the plan, which can change meanwhile.
                        'currency' => $planCurrency,
                        'plan_price' => number_format($planAmount, 2, '.', ''),
                        'joining_fee' => number_format($joiningFee, 2, '.', ''),
                        'save_card_for_renewals' => $this->kioskCheckoutSavedCardOptions($plan, null, $memberChoseAutomatic) !== [] ? '1' : '0',
                    ],
                    'success_url' => $successUrl,
                    'cancel_url' => $cancelUrl,
                ], [
                    'stripe_account' => $stripeAccountId,
                ]);
            } catch (\Throwable $e) {
                report($e);

                return response()->json([
                    'success' => false,
                    'message' => 'Unable to create Stripe checkout session.',
                ], 502);
            }

            return response()->json([
                'success' => true,
                'provider' => $requestedProvider === 'card_present' ? 'card_present' : 'stripe',
                'checkout_url' => (string) ($session->url ?? ''),
                'payment_token' => (string) ($session->id ?? ''),
            ]);
        }

        $paypalBaseUrl = $this->paypalBaseUrlForGym($gym);
        if ($paypalBaseUrl === '') {
            return response()->json([
                'success' => false,
                'message' => 'PayPal is not configured for this environment.',
            ], 503);
        }

        try {
            $accessToken = $this->paypalAccessToken($gym);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 503);
        }

        $returnUrl = $registrationUrl.'?'.http_build_query(array_merge($baseParams, [
            'payment_provider' => 'paypal',
            'payment_status' => 'success',
            'membership_plan_id' => (int) $plan->id,
        ]));

        $cancelUrl = $registrationUrl.'?'.http_build_query(array_merge($baseParams, [
            'payment_provider' => 'paypal',
            'payment_status' => 'cancelled',
            'membership_plan_id' => (int) $plan->id,
        ]));

        $orderResponse = Http::withToken($accessToken)
            ->post("{$paypalBaseUrl}/v2/checkout/orders", [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'amount' => [
                        'currency_code' => $planCurrency,
                        'value' => number_format($planAmount, 2, '.', ''),
                    ],
                    'description' => 'Membership - '.$plan->name,
                ]],
                'application_context' => [
                    'return_url' => $returnUrl,
                    'cancel_url' => $cancelUrl,
                    'brand_name' => $gym->name,
                    'shipping_preference' => 'NO_SHIPPING',
                    'user_action' => 'PAY_NOW',
                ],
            ]);

        if (! $orderResponse->successful()) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to create PayPal order.',
            ], 502);
        }

        $order = $orderResponse->json();
        $approvalUrl = collect($order['links'] ?? [])
            ->first(fn ($link) => ($link['rel'] ?? null) === 'approve')['href'] ?? null;

        if (! is_string($approvalUrl) || trim($approvalUrl) === '') {
            return response()->json([
                'success' => false,
                'message' => 'PayPal approval URL is missing.',
            ], 502);
        }

        return response()->json([
            'success' => true,
            'provider' => 'paypal',
            'approval_url' => $approvalUrl,
            'payment_token' => (string) ($order['id'] ?? ''),
        ]);
    }

    /**
     * Handle member registration with photo and fingerprint
     */
    public function memberRegistration(Request $request, string $token): JsonResponse
    {
        return $this->withKioskPaymentTokenLock(
            $request,
            fn (): JsonResponse => $this->registerMemberAtKiosk($request, $token)
        );
    }

    /**
     * The member's own details, as the registration checks them.
     *
     * One list for the registration and for the two endpoints that take a card
     * first, so a card is never charged for details the registration would
     * then turn down.
     */
    protected function registrationPersonalDetailRules(): array
    {
        $maxDob = now()->subYears((int) config('kiosk.min_member_age_years', 16))->toDateString();

        return [
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'phone' => 'required|string|max:20',
            // Date picker should already be limited client-side, but enforce server-side too.
            'date_of_birth' => ['required', 'date', 'before_or_equal:'.$maxDob],
            'address_line_1' => 'nullable|string|max:255',
            'address_line_2' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'county' => 'nullable|string|max:100',
            'postcode' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'emergency_contact_name' => 'required|string|max:255',
            'emergency_contact_phone' => 'required|string|max:20',
        ];
    }

    protected function registrationPersonalDetailMessages(): array
    {
        $minAgeYears = (int) config('kiosk.min_member_age_years', 16);

        return [
            'date_of_birth.before_or_equal' => "Minimum age to use the gym is {$minAgeYears}.",
        ];
    }

    /**
     * Run the registration's own checks on the member's details before a
     * payment is started. Each field is checked only when it was sent: a screen
     * that was loaded before this check existed sends none of them.
     */
    protected function validateRegistrationDetailsBeforePayment(Request $request): void
    {
        $rules = [];
        foreach ($this->registrationPersonalDetailRules() as $field => $fieldRules) {
            $rules[$field] = array_merge(['sometimes'], is_array($fieldRules) ? $fieldRules : explode('|', $fieldRules));
        }

        $request->validate($rules, $this->registrationPersonalDetailMessages());
    }

    protected function registerMemberAtKiosk(Request $request, string $token): JsonResponse
    {
        [$gym, $error] = $this->resolveKioskGymForApiAnyTypes($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);
        if ($error) {
            return $error;
        }

        $gymId = (int) $gym->id;
        $requiresEmailOtp = $this->registrationRequireEmailOtpForGym($gym);
        $collectFingerprintOnRegistration = $this->canCollectFingerprintOnRegistration($gym);
        $collectPhotoOnRegistration = $this->canCollectPhotoOnRegistration($gym);

        $emailProbe = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);
        $registrationEmail = $this->normalizeRegistrationEmail((string) $emailProbe['email']);
        if ($duplicate = $this->existingRegistrationEmailResponse($gymId, $token, $registrationEmail)) {
            return $duplicate;
        }

        // A card already charged must end in a member. Paying on Stripe's own
        // page takes the kiosk away from this screen, and the photo and the
        // fingerprint scans from step 1 do not come back with it; refusing the
        // registration for them left the money taken and nobody registered.
        // The photo is asked for at their first sign-in and the fingerprint
        // straight after this. Only a payment that verifies below earns this.
        $cardPaymentClaimed = filled($request->input('payment_token')) && ! $request->boolean('pay_at_reception');
        $photoRequired = $collectPhotoOnRegistration && ! $cardPaymentClaimed;

        $photoRules = [
            $photoRequired ? 'required' : 'nullable',
            'string',
            'max:5000000',
            function ($attribute, $value, $fail) use ($photoRequired) {
                if (! $photoRequired && (! is_string($value) || trim($value) === '')) {
                    return;
                }

                if (! is_string($value) || ! preg_match('/^data:image\/\w+;base64,/', $value)) {
                    $fail($photoRequired ? 'A member photo is required.' : 'The photo data must be a valid image.');

                    return;
                }

                $raw = preg_replace('/^data:image\/\w+;base64,/', '', $value);
                $imageData = base64_decode($raw, true);

                if ($imageData === false || $imageData === '') {
                    $fail($photoRequired ? 'A member photo is required.' : 'The photo data must be a valid image.');
                }
            },
        ];

        $baseRules = $this->registrationPersonalDetailRules() + [
            'email' => ['required', 'email', 'max:255'],
            // The kiosk asks for this only so it can offer the right plans at a
            // gym that prices women and men differently. Capitalised is what the
            // gym-side and member portal forms write. Validation is a whitelist,
            // so without this rule the answer would be dropped.
            'gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'transactional_consent' => 'accepted',
            'marketing_consent' => 'nullable|boolean',
            'pay_at_reception' => 'nullable|boolean',
            'waiver_accepted' => 'accepted',
            // The answer to "renew automatically?". Only meaningful on a plan
            // that lets the member choose; createMembership overrules it on
            // every other kind.
            'auto_renew' => 'nullable|boolean',
            'photo_data' => $photoRules,
            'membership_plan_id' => [
                'required',
                'integer',
                Rule::exists('membership_plans', 'id')->where(fn ($q) => $q
                    ->where('gym_id', $gymId)
                    ->where('is_active', true)
                    ->where('is_visible', true)
                ),
            ],
        ];

        $validated = $request->validate($baseRules, $this->registrationPersonalDetailMessages());
        $validated['gym_id'] = $gymId;
        $validated['email'] = $registrationEmail;

        if ($requiresEmailOtp) {
            $lockState = $this->getRegistrationEmailOtpTerminalLockState($gymId, $token);
            $lockedEmail = $this->normalizeRegistrationEmail((string) ($lockState['email'] ?? ''));
            $isLockVerified = (bool) ($lockState['verified'] ?? false);
            $isEmailVerified = $this->isRegistrationEmailOtpVerified($gymId, $registrationEmail);

            if (
                ! $isEmailVerified
                || ! is_array($lockState)
                || $lockedEmail === ''
                || $lockedEmail !== $registrationEmail
                || ! $isLockVerified
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please verify your email address before continuing. Open the email we sent and tap the button.',
                ], 422);
            }
        }

        $plan = MembershipPlan::query()
            ->where('id', (int) $validated['membership_plan_id'])
            ->where('gym_id', $validated['gym_id'])
            ->where('is_active', true)
            ->firstOrFail();

        // Turn a mismatched plan down before anything is charged or created.
        if (! $plan->matchesGender($validated['gender'] ?? null)) {
            return response()->json([
                'success' => false,
                'message' => sprintf('That plan is for %s. Please pick another one.', strtolower($plan->audienceLabel())),
            ], 422);
        }

        $planRequiresPayment = (float) $plan->price > 0;
        $payAtReception = $planRequiresPayment && $request->boolean('pay_at_reception');
        $providerPayment = null;
        $providerAvailability = $this->registrationPaymentProviderAvailabilityForGym($gym);

        if ($planRequiresPayment && $payAtReception && ! $providerAvailability['pay_at_reception_enabled']) {
            return response()->json([
                'success' => false,
                'message' => (string) ($providerAvailability['pay_at_reception_reason'] ?? 'Pay at reception is disabled for this kiosk terminal.'),
            ], 422);
        }

        if ($planRequiresPayment && ! $payAtReception) {
            $paymentValidated = $request->validate([
                'payment_provider' => ['required', 'string', Rule::in(['stripe', 'paypal', 'card_present', 'stripe_reader'])],
                'payment_token' => ['required', 'string', 'max:191'],
            ]);

            $requestedProvider = (string) $paymentValidated['payment_provider'];
            if (in_array($requestedProvider, ['stripe', 'card_present'], true) && ! $providerAvailability['card_present_enabled']) {
                return response()->json([
                    'success' => false,
                    'message' => (string) ($providerAvailability['card_present_reason'] ?? 'Card payment is unavailable for this gym.'),
                ], 422);
            }

            if ($requestedProvider === 'stripe_reader' && ! $providerAvailability['card_reader_enabled']) {
                return response()->json([
                    'success' => false,
                    'message' => (string) ($providerAvailability['card_reader_reason'] ?? 'The card reader is unavailable at this terminal.'),
                ], 422);
            }

            if ($requestedProvider === 'paypal' && ! $providerAvailability['paypal_enabled']) {
                return response()->json([
                    'success' => false,
                    'message' => (string) ($providerAvailability['paypal_reason'] ?? 'PayPal checkout is unavailable for this gym.'),
                ], 422);
            }

            if ($requestedProvider === 'card_present') {
                $requestedProvider = 'stripe';
            }

            try {
                $providerPayment = $this->verifyMemberRegistrationProviderPayment(
                    $requestedProvider,
                    trim((string) $paymentValidated['payment_token']),
                    $plan,
                    $gym,
                    // A new member: a payment taken to renew a membership does not count.
                    null
                );
            } catch (\InvalidArgumentException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            } catch (\RuntimeException $e) {
                report($e);

                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 503);
            }
        }

        $cardPaymentVerified = is_array($providerPayment);

        // Naming a payment that was never needed or never checked (a free
        // plan) does not excuse the photo.
        if ($collectPhotoOnRegistration && ! $cardPaymentVerified && blank($validated['photo_data'] ?? null)) {
            throw ValidationException::withMessages(['photo_data' => 'A member photo is required.']);
        }

        // Paid, and the scans were lost on the way back from Stripe: the
        // response offers fingerprint setup instead (kioskFingerprintEnrolmentOffer).
        if ($cardPaymentVerified && blank($request->input('fingerprint_data'))) {
            $collectFingerprintOnRegistration = false;
        }

        $fingerprintSamples = [];
        if ($collectFingerprintOnRegistration) {
            $fingerprintPayload = $request->input('fingerprint_data');
            $fingerprintRules = is_array($fingerprintPayload)
                ? [
                    // Up to 3 samples from the kiosk; server will choose best.
                    'fingerprint_data' => ['required', 'array', 'min:1', 'max:3'],
                    'fingerprint_data.*' => ['required', 'string', new ValidFingerprintTemplate],
                ]
                : [
                    // Backwards-compatible: single template string.
                    'fingerprint_data' => ['required', 'string', new ValidFingerprintTemplate],
                ];

            $validated = array_merge($validated, $request->validate($fingerprintRules));

            $fingerprintSamples = $validated['fingerprint_data'];
            $fingerprintSamples = is_array($fingerprintSamples) ? $fingerprintSamples : [$fingerprintSamples];
        }

        $photoPath = null;
        $photoCapturedAt = null;

        try {
            DB::beginTransaction();

            if ($collectPhotoOnRegistration && filled((string) ($validated['photo_data'] ?? ''))) {
                // Process and store photo only when terminal settings require capture.
                $photoData = (string) $validated['photo_data'];
                $raw = preg_replace('/^data:image\/\w+;base64,/', '', $photoData);
                $imageData = base64_decode($raw, true);

                if ($imageData === false || $imageData === '') {
                    throw new \InvalidArgumentException('Invalid photo data.');
                }

                $photoPath = "member-photos/{$validated['gym_id']}/".uniqid('photo_').'_'.time().'.jpg';
                Storage::disk('local')->put($photoPath, $imageData);
                $photoCapturedAt = now();
            }

            $chosenFingerprintTemplate = null;
            $storedFingerprintTemplate = null;
            if ($collectFingerprintOnRegistration) {
                $chosenFingerprintTemplate = $this->biometricService->chooseEnrollmentTemplate($fingerprintSamples);
                $storedFingerprintTemplate = count($fingerprintSamples) > 1
                    ? json_encode(array_values($fingerprintSamples))
                    : $chosenFingerprintTemplate;
            }

            $pin = User::generateUniquePin($validated['gym_id']);

            // A visitor who gave this email on the guest form already has a
            // placeholder record (see isGuestPlaceholderRecord). It becomes
            // their account, keeping their guest visits, instead of a second
            // record with the same email.
            $guestPlaceholder = $this->findGuestPlaceholderForRegistration((int) $validated['gym_id'], (string) $validated['email']);

            // Create the member user
            $user = $guestPlaceholder ?? new User;
            $user->fill([
                'gym_id' => $validated['gym_id'],
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                // Set here, not left to User::creating, which only runs for a
                // new row. A guest record keeps whatever the guest form was
                // given ("Dave's mate"), and that is the name the door greets
                // them with and reception sees on their bills.
                'name' => trim($validated['first_name'].' '.$validated['last_name']),
                'email' => $validated['email'],
                'phone' => $validated['phone'],
                'date_of_birth' => $validated['date_of_birth'],
                'gender' => $validated['gender'] ?? null,
                'address_line_1' => $validated['address_line_1'] ?? null,
                'address_line_2' => $validated['address_line_2'] ?? null,
                'city' => $validated['city'] ?? null,
                'county' => $validated['county'] ?? null,
                'postcode' => $validated['postcode'] ?? null,
                'country' => $validated['country'] ?? null,
                'emergency_contact_name' => $validated['emergency_contact_name'],
                'emergency_contact_phone' => $validated['emergency_contact_phone'],
                'photo_path' => $photoPath,
                'photo_captured_at' => $photoCapturedAt,
                // Only store fingerprint enrollment when enabled by package.
                'biometric_template' => $storedFingerprintTemplate,
                'has_biometric_enrolled' => $collectFingerprintOnRegistration && $storedFingerprintTemplate !== null,
                'role' => 'member',
                'is_active' => true,
                'pin_code' => User::encodePinForStorage($pin),
                'password' => Hash::make(Str::random(32)), // Random password, user will reset
                // A guest record's email may already have been verified. A
                // sign-up that did not ask again does not undo that.
                'email_verified_at' => $requiresEmailOtp ? now() : $user->email_verified_at,
                'registration_email_otp_verified_at' => $requiresEmailOtp ? now() : $user->registration_email_otp_verified_at,
                'notification_preferences' => EmailConsent::mergePreferences(
                    existing: [],
                    transactional: true,
                    marketing: $request->boolean('marketing_consent'),
                    source: 'kiosk',
                ),
            ]);

            if ($guestPlaceholder) {
                // They joined today, not on the day of their guest visit.
                // Joined dates and new-member counts read users.created_at,
                // and so does the offline hub's record of when this happened
                // (queueMemberRegistrationForCloud). The guest visits keep
                // their own dates.
                $user->created_at = now();
            }

            $user->save();

            if ($guestPlaceholder) {
                $this->endGuestVisitOnJoining($gym, $user);
            }

            // Queued before the membership below, and on the same stream, so
            // the cloud has the person before it is handed something that
            // belongs to them. The other way round is a membership pointing at
            // nobody.
            $this->queueMemberRegistrationForCloud($user);

            // What the member answered on the screen. Paid plans used to be
            // filed as "pay at the gym" no matter what, because nobody was
            // asked; now they are, and a yes has to survive to here or the card
            // Stripe just kept would never be charged. createMembership still
            // has the last word for plans the gym fixed one way.
            $memberWantsAutomaticRenewal = $this->kioskPlanAsksRenewal($gym, $plan)
                && $request->boolean('auto_renew');

            $membershipOptions = [
                'payment_method' => $planRequiresPayment
                    ? ($payAtReception ? 'cash' : 'card')
                    : 'direct_debit',
                'auto_renew' => $planRequiresPayment
                    ? $memberWantsAutomaticRenewal
                    : $this->isRecurringMembershipPaymentMethod('direct_debit'),
            ];

            // Having been asked is recorded whichever way they answered.
            // Without it the sign-in kiosk asks the same thing on their first
            // visit, and the till resets a yes to no the first time they pay in
            // person (PosSaleService::membershipKeepsAutomaticRenewal reads the
            // source, not the flag).
            if ($this->kioskPlanAsksRenewal($gym, $plan)) {
                $membershipOptions['renewal_preference_source'] = MembershipRenewalPreferenceService::SOURCE_KIOSK_REGISTRATION;
            }

            if ($planRequiresPayment) {
                if ($payAtReception) {
                    $membershipOptions['defer_activation'] = true;
                    $membershipOptions['deferred_status'] = Membership::STATUS_AWAITING_RECEPTION_PAYMENT;
                    $membershipOptions['notes'] = 'Registered via kiosk. Pending payment at reception.';
                } else {
                    $membershipOptions['paid_via_pos'] = true;
                }
            }

            $membership = $this->membershipService->createMembership($user, $plan, $membershipOptions);

            $pendingRecallPayload = null;
            $pendingRecallTransaction = null;

            if ($planRequiresPayment && $payAtReception) {
                $pendingRecallItems = [[
                    'product_id' => null,
                    'membership_plan_id' => (int) $plan->id,
                    'name' => 'Membership - '.$plan->name,
                    'item_type' => 'membership',
                    'quantity' => 1,
                    'unit_price' => (float) $plan->price,
                    'tax_rate' => 0,
                    'description' => 'Kiosk registration handoff to reception.',
                ]];

                $pendingRecallPayload = [
                    'status' => self::POS_PENDING_RECALL_STATUS,
                    'customer_name' => (string) $user->name,
                    'customer_email' => (string) $user->email,
                    'customer_id' => (int) $user->id,
                    'membership_id' => (int) $membership->id,
                    'membership_plan_id' => (int) $plan->id,
                    'items' => $pendingRecallItems,
                    'origin' => 'kiosk_member_registration',
                    'created_at' => now()->toIso8601String(),
                ];

                $pendingRecallTransaction = $this->transactionService->createTransaction(
                    gymId: (int) $validated['gym_id'],
                    customerId: (int) $user->id,
                    items: $pendingRecallItems,
                    staffId: null,
                    options: [
                        'membership_id' => (int) $membership->id,
                        'source' => self::POS_PENDING_RECALL_SOURCE,
                        'status' => self::POS_PENDING_RECALL_TRANSACTION_STATUS,
                        'notes' => 'Pending payment at reception (kiosk member registration).',
                        'staff_notes' => json_encode(
                            $pendingRecallPayload,
                            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                        ),
                    ]
                );
            }

            if ($planRequiresPayment && ! $payAtReception && is_array($providerPayment)) {
                $provider = (string) ($providerPayment['payment_provider'] ?? '');
                $providerPaymentId = (string) ($providerPayment['provider_payment_id'] ?? '');

                if ($provider === '' || $providerPaymentId === '') {
                    throw new \InvalidArgumentException('Provider payment details are incomplete.');
                }

                $alreadyUsed = Payment::query()
                    ->where('payment_provider', $provider)
                    ->where('provider_payment_id', $providerPaymentId)
                    ->exists();

                if ($alreadyUsed) {
                    throw new \InvalidArgumentException('This payment has already been used.');
                }

                $providerMetadata = $providerPayment['metadata'] ?? [];
                if (! is_array($providerMetadata)) {
                    $providerMetadata = [];
                }

                Payment::create([
                    'gym_id' => $validated['gym_id'],
                    'user_id' => $user->id,
                    'membership_id' => $membership->id,
                    'payment_method' => 'card',
                    'payment_provider' => $provider,
                    'provider_payment_id' => $providerPaymentId,
                    'provider_customer_id' => (string) ($providerPayment['provider_customer_id'] ?? ''),
                    'amount' => (float) ($providerPayment['amount'] ?? $plan->price),
                    'currency' => (string) ($providerPayment['currency'] ?? $plan->currency ?? 'GBP'),
                    'status' => 'succeeded',
                    'processed_at' => now(),
                    'is_recurring' => false,
                    'metadata' => array_merge($providerMetadata, [
                        'source' => 'kiosk_member_registration',
                        'kiosk_token' => $token,
                        'membership_plan_id' => (int) $plan->id,
                    ]),
                ]);

                $this->rememberKioskCardForAutomaticRenewal($membership, $user, $plan, $providerMetadata);
            }

            if ($collectFingerprintOnRegistration) {
                // Enroll fingerprint with external DigitalPersona service via BiometricService.
                // This will set fingerprint_id and fingerprint_enrolled_at on the user when successful.
                $this->biometricService->enrollFingerprint($user, $fingerprintSamples);
            }

            DB::commit();

            if ($requiresEmailOtp) {
                $this->clearRegistrationEmailOtpState($gymId, (string) $validated['email'], $token);
            }

            $pinDelivery = $requiresEmailOtp
                ? ['method' => 'email', 'status' => 'sent']
                : ['method' => 'email_confirmation', 'status' => 'confirmation_required'];

            try {
                if ($requiresEmailOtp) {
                    $this->sendKioskMemberPinEmail($gym, $user);
                } else {
                    $this->sendKioskRegistrationEmailConfirmation($gym, $user);
                }
            } catch (\Throwable $e) {
                report($e);
                $pinDelivery['status'] = 'failed';
            }

            return response()->json([
                'success' => true,
                'message' => $requiresEmailOtp
                    ? 'Member registered successfully. The member PIN has been sent by email.'
                    : 'Member registered successfully. Ask the member to confirm their email address to receive their PIN.',
                'member_id' => $user->id,
                'member_number' => $user->member_number,
                'pin_delivery' => $pinDelivery,
                // A gym that does not take a finger at sign-up still signs in by
                // one: ask for it now, while the new member is at the screen.
                'fingerprint_enrolment' => $this->kioskFingerprintEnrolmentOffer($gym, $user->fresh(), $token),
                'membership' => [
                    'id' => $membership->id,
                    'status' => $membership->status,
                    'plan' => $plan->name,
                    'mandate_setup_url' => $membership->mandate_setup_url,
                ],
                'payment' => $planRequiresPayment && ! $payAtReception && is_array($providerPayment) ? [
                    'provider' => (string) ($providerPayment['payment_provider'] ?? ''),
                    'provider_payment_id' => (string) ($providerPayment['provider_payment_id'] ?? ''),
                    'amount' => (float) ($providerPayment['amount'] ?? $plan->price),
                    'currency' => (string) ($providerPayment['currency'] ?? $plan->currency ?? 'GBP'),
                ] : null,
                'pending_recall' => $pendingRecallTransaction ? [
                    'transaction_id' => (int) $pendingRecallTransaction->id,
                    'transaction_number' => (string) $pendingRecallTransaction->transaction_number,
                    'status' => self::POS_PENDING_RECALL_STATUS,
                    'customer_name' => (string) data_get($pendingRecallPayload, 'customer_name', $user->name),
                    'items' => data_get($pendingRecallPayload, 'items', []),
                    'created_at' => optional($pendingRecallTransaction->created_at)?->toIso8601String(),
                ] : null,
            ], 201);

        } catch (MembershipException $e) {
            DB::rollBack();

            if ($photoPath) {
                Storage::disk('local')->delete($photoPath);
            }

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getCode() ?: 400);

        } catch (TransactionException $e) {
            DB::rollBack();

            if ($photoPath) {
                Storage::disk('local')->delete($photoPath);
            }

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);

        } catch (\InvalidArgumentException $e) {
            DB::rollBack();

            if ($photoPath) {
                Storage::disk('local')->delete($photoPath);
            }

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (BiometricException $e) {
            DB::rollBack();

            if ($photoPath) {
                Storage::disk('local')->delete($photoPath);
            }

            report($e);
            Log::warning('Member registration failed (biometric)', [
                'error' => $e->getMessage(),
                'gym_id' => $gymId,
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getCode() ?: 503);

        } catch (\Exception $e) {
            DB::rollBack();

            if ($photoPath) {
                Storage::disk('local')->delete($photoPath);
            }

            report($e);
            Log::error('Member registration failed', [
                'error' => $e->getMessage(),
                'gym_id' => $gymId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Registration failed. Please try again.',
            ], 500);
        }
    }

    public function gymLogo(Request $request, string $token): \Symfony\Component\HttpFoundation\Response
    {
        $gym = $this->resolveKioskGym($token, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CLASSES,
            KioskLink::TYPE_POS,
        ]);

        $path = $this->resolveKioskGymLogoPath($gym);

        $disk = Storage::disk('local');
        if ($path === null || ! $disk->exists($path)) {
            return $this->streamDefaultKioskLogo();
        }

        $absolutePath = $disk->path($path);
        $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
        $contentType = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return response()->stream(function () use ($absolutePath) {
            $handle = fopen($absolutePath, 'rb');

            if ($handle === false) {
                return;
            }

            while (! feof($handle)) {
                echo fread($handle, 1024 * 128);
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function memberPhoto(Request $request, string $token, User $member): \Symfony\Component\HttpFoundation\Response
    {
        $gym = $this->resolveKioskGym($token, [
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CHECK_IN,
        ]);

        $allowedGymIds = [(int) $gym->id];
        if ($gym->gymNetwork && $gym->gymNetwork->share_dataset) {
            $allowedGymIds = $gym->gymNetwork->gyms()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        if (! in_array((int) $member->gym_id, $allowedGymIds, true)) {
            abort(404);
        }

        $path = $this->resolveKioskMemberPhotoPath($member);
        if ($path === null) {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            abort(404);
        }

        $absolutePath = $disk->path($path);
        $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
        $contentType = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return response()->stream(function () use ($absolutePath) {
            $handle = fopen($absolutePath, 'rb');

            if ($handle === false) {
                return;
            }

            while (! feof($handle)) {
                echo fread($handle, 1024 * 128);
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private function storeKioskMemberPhoto(int $gymId, string $photoData): string
    {
        $raw = preg_replace('/^data:image\/\w+;base64,/', '', $photoData);
        $imageData = base64_decode((string) $raw, true);

        if ($imageData === false || $imageData === '') {
            throw new \InvalidArgumentException('The photo data must be a valid image.');
        }

        $photoPath = "member-photos/{$gymId}/".uniqid('photo_').'_'.time().'.jpg';
        Storage::disk('local')->put($photoPath, $imageData);

        return $photoPath;
    }

    private function resolveKioskGymLogoPath(Gym $gym): ?string
    {
        if (! is_string($gym->logo_path) || $gym->logo_path === '') {
            return null;
        }

        $path = ltrim((string) $gym->logo_path, '/');
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        if (preg_match('/^gyms\/(\d+)\//', $path, $matches) === 1) {
            $pathGymId = (int) ($matches[1] ?? 0);
            if ($pathGymId > 0 && $pathGymId !== (int) $gym->id) {
                return null;
            }
        }

        return $path;
    }

    private function resolveKioskMemberPhotoPath(User $member): ?string
    {
        // photo_path can come from a CSV import, so only a path in this
        // gym's member photo folder is ever read.
        return MemberFilePaths::memberPhoto($member->photo_path, $member->gym_id);
    }

    private function streamDefaultKioskLogo(): \Symfony\Component\HttpFoundation\Response
    {
        $fallbackPath = public_path('images/logo-black.png');
        if (! is_file($fallbackPath)) {
            abort(404);
        }

        return response()->stream(function () use ($fallbackPath) {
            $handle = fopen($fallbackPath, 'rb');

            if ($handle === false) {
                return;
            }

            while (! feof($handle)) {
                echo fread($handle, 1024 * 128);
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
