<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Http\Middleware\SignInPosTerminal;
use App\Models\Gym;
use App\Models\PosRegister;
use App\Models\PosRegisterUser;
use App\Models\Setting;
use App\Models\StripeTerminalReader;
use App\Models\User;

/**
 * What the register page hands the till at boot.
 *
 * The till reads all of it off `data-pos-*` attributes on the page — nothing
 * is written into a script tag, because the content security policy here has
 * no `unsafe-inline` for scripts and a Blade-written `window.*` global would
 * simply be dropped. Attributes are safe and are what the client already
 * reads (`resources/js/pos-register/bootstrap.js`).
 *
 * Two maps come out of here: one for the mount node and one for `<body>`.
 * Which attribute lives where is fixed by the client, not by us — it reads
 * the offline flag, the theme and the screensaver off the body and everything
 * else off the mount node.
 */
class PosRegisterPagePayload
{
    public function __construct(
        private readonly PosSnapshotService $snapshot,
        private readonly PosOrderNumberService $orderNumbers,
    ) {}

    /**
     * Attributes for `<div id="pos-register-root">`.
     *
     * `$deepLink` is what the link that opened this page asked the till to do
     * — see App\Services\Pos\PosTillDeepLink. Null on an ordinary visit, and
     * then no attribute is written at all, so the till starts where it always
     * does.
     *
     * @param  array<string, mixed>|null  $deepLink
     * @return array<string, string>
     */
    public function mountAttributes(Gym $gym, PosRegister $register, User $staff, ?array $deepLink = null): array
    {
        $registerId = (int) $register->id;

        // Removing a reader archives its row and leaves the assignment alone,
        // and this relation does not filter archived ones — so a till went on
        // reporting the serial of a reader the gym had taken off it, and the
        // tablet went on pairing with it. The kiosk side already reads the
        // assignment through a query that excludes archived readers.
        $reader = $register->cardReader;
        if ($reader instanceof StripeTerminalReader && $reader->isArchived()) {
            $reader = null;
        }
        $printer = $this->snapshot->receiptPrinter($gym, $register);

        $attributes = [
            'data-pos-mode' => 'owner',
            'data-pos-register-id' => (string) $registerId,
            'data-pos-business-id' => (string) $gym->id,
            'data-pos-register-name' => (string) $register->name,
            'data-pos-business-name' => (string) $gym->name,
            'data-pos-register-code' => (string) $register->code,
            'data-pos-cashier-user-id' => (string) $staff->id,

            // The till showed every price in pounds whatever the gym traded
            // in, while the card reader charged the gym's real currency.
            'data-pos-currency' => $this->snapshot->currency($gym),
            // The Z-report opens on today, and the server reads that date in
            // the gym's zone. The browser's UTC date was a day out every
            // evening for a US gym.
            'data-pos-timezone' => $this->snapshot->timezone($gym),

            // Where the day's order numbers have got to. The till carries on
            // from here if it loses the line mid-shift, so a sale rung up
            // offline does not repeat a number already given out.
            'data-pos-latest-sale-id' => (string) $this->orderNumbers->current($gym),

            'data-pos-csrf' => csrf_token(),

            // The three offline endpoints and the token refresh.
            'data-pos-bootstrap-url' => route('pos.register.bootstrap', ['register' => $registerId]),
            'data-pos-sync-url' => route('pos.register.sync', ['register' => $registerId]),
            'data-pos-pull-url' => route('pos.register.pull', ['register' => $registerId]),
            'data-pos-csrf-url' => route('pos.register.csrf', ['register' => $registerId]),

            'data-pos-permissions' => $this->json($this->permissions($staff, $register)),
            // A paired tablet that signed itself in. The till hides "Open
            // shift" there when the account is an owner's or manager's, whose
            // shift PIN is also the PIN that approves at the till.
            'data-pos-terminal-session' => $this->isPairedTablet() ? '1' : '0',
            'data-pos-cash-confirm-required' => $register->cashConfirmRequired() ? '1' : '0',
            'data-pos-show-tax' => $this->snapshot->showsTaxSeparately($gym, $register) ? '1' : '0',
            'data-pos-line-note-presets' => $this->json($this->snapshot->lineNotePresets($gym)),

            // First-paint copy only: no logo, because the logo would sit in
            // the HTML of every page load. The boot snapshot carries the full
            // version and replaces this the moment it lands.
            'data-pos-receipt-branding' => $this->json(
                $this->snapshot->receiptBranding($gym, $register, withLogo: false)
            ),

            // Card payments.
            'data-pos-stripe-publishable-key' => $this->stripePublishableKey(),
            'data-pos-stripe-intent-url' => route('pos.stripe.payment-intents'),
            'data-pos-stripe-terminal-assigned' => $reader !== null ? '1' : '0',
            'data-pos-stripe-terminal-label' => (string) ($reader?->label ?? ''),
            'data-pos-stripe-terminal-reader-id' => (string) ($reader?->stripe_reader_id ?? ''),
            'data-pos-stripe-terminal-reader-db-id' => (string) ($reader?->id ?? ''),
            'data-pos-stripe-terminal-location-id' => (string) ($reader?->stripe_location_id ?? ''),
            // The serial a till tablet pairs with over Bluetooth. Blank for a
            // countertop reader, which the tablet never talks to.
            'data-pos-stripe-terminal-serial-number' => $reader?->isMobile() ? trim((string) $reader->serial_number) : '',
            'data-pos-stripe-terminal-intent-url' => route('pos.stripe.terminal.payment-intents'),
            // The till swaps __INTENT_ID__ for the payment reference it is
            // polling, so this has to go out as a template, not a finished URL.
            'data-pos-stripe-terminal-status-url' => route('pos.stripe.terminal.status', ['reference' => '__INTENT_ID__']),
            'data-pos-stripe-terminal-cancel-url' => route('pos.stripe.terminal.cancel'),
            'data-pos-stripe-terminal-register-status-url' => route('pos.stripe.terminal.register-status'),
            'data-pos-stripe-terminal-available-url' => route('pos.stripe.terminal.available'),
            // Only a Bluetooth reader uses these two: the till fetches a Stripe
            // token on the Terminal SDK's behalf, and reports the reader it
            // connected to, because a handheld has no pairing code to type in.
            'data-pos-stripe-terminal-connection-token-url' => route('pos.stripe.connection-token'),
            'data-pos-stripe-terminal-mobile-readers-url' => route('pos.stripe.terminal.mobile-readers'),
            // What the tablet's handheld is doing, so Gym Settings > Terminals
            // can show a pairing or a firmware update while it is happening.
            'data-pos-stripe-terminal-reader-state-url' => route('pos.stripe.terminal.reader-state'),
            'data-pos-stripe-terminal-take-over-url' => route('pos.stripe.terminal.take-over'),

            // The receipt printer, so the topbar chip names it before the
            // first device check comes back.
            'data-pos-printer-assigned' => $printer !== null ? '1' : '0',
            'data-pos-printer-id' => (string) ($printer?->id ?? ''),
            'data-pos-printer-name' => (string) ($printer?->name ?? ''),
            'data-pos-printer-connection' => (string) ($printer?->connection_type ?? ''),
        ];

        // Left out on purpose when nobody has chosen: an absent attribute is
        // how the till knows to offer every tender. An empty array is a real
        // answer — the owner switched them all off — so that one is sent.
        $methods = $this->snapshot->enabledPaymentMethods($register);
        if ($methods !== null) {
            $attributes['data-pos-enabled-payment-methods'] = $this->json($methods);
        }

        // Also left out when there is nothing to say, for the same reason: the
        // till only runs its deep-link handling when the attribute is there.
        if ($deepLink !== null) {
            $attributes['data-pos-deep-link'] = $this->json($deepLink);
        }

        return $attributes;
    }

    /**
     * Attributes for `<body>`.
     *
     * @return array<string, string>
     */
    public function bodyAttributes(Gym $gym, PosRegister $register): array
    {
        $registerId = (int) $register->id;

        return [
            'data-pos-csrf' => csrf_token(),
            'data-pos-kiosk-mode' => '0',
            'data-pos-offline-enabled' => '1',
            'data-pos-offline-bootstrap' => route('pos.register.bootstrap', ['register' => $registerId]),
            'data-pos-offline-sync' => route('pos.register.sync', ['register' => $registerId]),
            'data-pos-offline-pull' => route('pos.register.pull', ['register' => $registerId]),
            'data-workspace-theme' => 'gym',
            'data-workspace-emphasis' => 'service',
            'data-pos-workflow-mode' => 'service',
            'data-pos-screensaver-enabled' => data_get($gym->settings ?? [], 'pos.screensaver.enabled', false) ? '1' : '0',
            'data-pos-screensaver-timeout' => (string) max(5, min(3600, (int) data_get($gym->settings ?? [], 'pos.screensaver.timeout_seconds', 300))),
            // Shown on the till's dark sign-in panel, so the light logo when there is one.
            'data-pos-screensaver-logo' => (string) ($gym->light_logo_url ?? ''),
        ];
    }

    /**
     * What this member of staff is allowed to do at this till.
     *
     * Advisory only. The till hides buttons with it; the server checks the
     * same things again on every submit, because hiding a button stops nobody
     * who can type a request by hand.
     *
     * @return array<string, bool>
     */
    public function permissions(User $staff, PosRegister $register): array
    {
        $bypasses = PosRegisterUser::roleBypassesPivot($staff->role);
        $access = $bypasses
            ? null
            : PosRegisterUser::query()
                ->withoutGlobalScopes()
                ->where('pos_register_id', (int) $register->id)
                ->where('user_id', (int) $staff->id)
                ->first();

        return [
            'can_discount' => $bypasses || (bool) $access?->can_discount,
            'can_refund' => $bypasses || (bool) $access?->can_refund,
            'can_void' => $bypasses || (bool) $access?->can_refund,
            'can_manage_products' => $staff->hasDashboardCapability('finance.process'),
            'can_manage_settings' => $bypasses,
            'is_manager' => $bypasses,
        ];
    }

    private function isPairedTablet(): bool
    {
        try {
            $request = request();

            return $request->hasSession()
                && (int) $request->session()->get(SignInPosTerminal::SESSION_KEY, 0) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The platform's Stripe publishable key, for the card form in the browser.
     * Blank when Stripe has not been set up — the till then offers the reader
     * and the recorded tenders only.
     */
    private function stripePublishableKey(): string
    {
        return trim((string) (Setting::get('services.stripe.key', config('services.stripe.key', '')) ?? ''));
    }

    /**
     * JSON for an attribute value. Blade escapes it on the way out, and the
     * client parses it back with JSON.parse.
     */
    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
