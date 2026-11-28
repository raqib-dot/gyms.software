<?php

namespace App\Models;

use App\Services\StripeTerminalSplashScreenService;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A card reader a gym has registered with Stripe.
 *
 * The row is a pointer, not a copy: Stripe owns the device, and everything the
 * gym sees here beyond the label is whatever the last sync read back. Payments
 * are addressed to stripe_reader_id, which is the only field a reader cannot be
 * found by any other way.
 */
class StripeTerminalReader extends Model
{
    use BelongsToGym, HasFactory;

    /**
     * The reader models the S700 pairing flow can produce. Stripe adds device
     * types faster than the SDK constants follow, so these are compared as
     * plain strings and an unknown one is shown rather than rejected.
     */
    public const DEVICE_TYPE_S700 = 'stripe_s700';

    public const DEVICE_TYPE_SIMULATED_S700 = 'simulated_stripe_s700';

    /**
     * Handheld readers that reach Stripe through the device beside them rather
     * than over a network of their own.
     */
    public const DEVICE_TYPE_WISEPAD3 = 'bbpos_wisepad3';

    public const DEVICE_TYPE_CHIPPER2X = 'bbpos_chipper2x';

    public const DEVICE_TYPE_M2 = 'stripe_m2';

    public const DEVICE_TYPE_TAP_TO_PAY = 'mobile_phone_reader';

    /**
     * Countertop readers other than the S700. They all run Stripe's reader
     * software, so they register with a pairing code exactly as an S700 does.
     */
    public const DEVICE_TYPE_S710 = 'stripe_s710';

    public const DEVICE_TYPE_WISEPOS_E = 'bbpos_wisepos_e';

    public const DEVICE_TYPE_VERIFONE_P630 = 'verifone_p630';

    public const DEVICE_TYPE_VERIFONE_M425 = 'verifone_m425';

    public const DEVICE_TYPE_VERIFONE_UX700 = 'verifone_ux700';

    public const DEVICE_TYPE_VERIFONE_V660P = 'verifone_v660p';

    /**
     * The reader shows a pairing code and the gym types it into Settings.
     */
    public const CONNECTION_PAIRING_CODE = 'pairing_code';

    /**
     * The reader has no code to show. The tablet beside it finds it over
     * Bluetooth, by the serial number the gym typed into Settings.
     */
    public const CONNECTION_BLUETOOTH = 'bluetooth';

    /**
     * Every reader a gym can add from Settings, in the order the model
     * dropdown lists them, and how each one gets connected.
     *
     * Tap to Pay is left out on purpose. It is a phone acting as the reader,
     * not a device with a model number, and it needs an NFC tablet plus a part
     * of the Terminal SDK the kiosk app does not carry.
     *
     * @var array<string, array{group: string, connection: string}>
     */
    private const CONNECTABLE_MODELS = [
        self::DEVICE_TYPE_S700 => ['group' => 'Countertop', 'connection' => self::CONNECTION_PAIRING_CODE],
        self::DEVICE_TYPE_S710 => ['group' => 'Countertop', 'connection' => self::CONNECTION_PAIRING_CODE],
        self::DEVICE_TYPE_WISEPOS_E => ['group' => 'Countertop', 'connection' => self::CONNECTION_PAIRING_CODE],
        self::DEVICE_TYPE_VERIFONE_P630 => ['group' => 'Countertop', 'connection' => self::CONNECTION_PAIRING_CODE],
        self::DEVICE_TYPE_VERIFONE_M425 => ['group' => 'Countertop', 'connection' => self::CONNECTION_PAIRING_CODE],
        self::DEVICE_TYPE_VERIFONE_UX700 => ['group' => 'Countertop', 'connection' => self::CONNECTION_PAIRING_CODE],
        self::DEVICE_TYPE_VERIFONE_V660P => ['group' => 'Countertop', 'connection' => self::CONNECTION_PAIRING_CODE],
        self::DEVICE_TYPE_WISEPAD3 => ['group' => 'Handheld (Bluetooth)', 'connection' => self::CONNECTION_BLUETOOTH],
        self::DEVICE_TYPE_M2 => ['group' => 'Handheld (Bluetooth)', 'connection' => self::CONNECTION_BLUETOOTH],
        self::DEVICE_TYPE_CHIPPER2X => ['group' => 'Handheld (Bluetooth)', 'connection' => self::CONNECTION_BLUETOOTH],
    ];

    /**
     * What the Terminal SDK on a tablet calls a model, against what Stripe's
     * API calls the same one. The SDK's enum names differ from the API's
     * device_type strings, and only the API's are stored.
     */
    private const SDK_DEVICE_TYPE_ALIASES = [
        'wisepad_3' => self::DEVICE_TYPE_WISEPAD3,
        'wisepad3' => self::DEVICE_TYPE_WISEPAD3,
        'chipper_2x' => self::DEVICE_TYPE_CHIPPER2X,
        'chipper2x' => self::DEVICE_TYPE_CHIPPER2X,
        'm2' => self::DEVICE_TYPE_M2,
        'wisepos_e' => self::DEVICE_TYPE_WISEPOS_E,
        'tap_to_pay_device' => self::DEVICE_TYPE_TAP_TO_PAY,
        'cots_device' => self::DEVICE_TYPE_TAP_TO_PAY,
    ];

    /**
     * Readers Stripe will not take a payment command for.
     *
     * These have no connection of their own: they pair over Bluetooth to the
     * Terminal SDK running on the till or kiosk beside them, and that SDK is
     * the only thing that can put an amount on them. Every other reader Stripe
     * sells is driven from the server, so this is an allowlist rather than a
     * denylist — a model released after this was written keeps the
     * server-driven path, which is the one that works for internet readers.
     */
    public const MOBILE_DEVICE_TYPES = [
        self::DEVICE_TYPE_WISEPAD3,
        self::DEVICE_TYPE_CHIPPER2X,
        self::DEVICE_TYPE_M2,
        self::DEVICE_TYPE_TAP_TO_PAY,
    ];

    /**
     * Laravel pushes the amount and Stripe shows it on the reader.
     */
    public const COLLECTION_MODE_SERVER = 'server_driven';

    /**
     * Laravel only creates the payment. The Terminal SDK on the till or kiosk
     * collects the card and confirms it.
     */
    public const COLLECTION_MODE_NATIVE_SDK = 'native_sdk';

    public const STATUS_ONLINE = 'online';

    public const STATUS_OFFLINE = 'offline';

    /**
     * What each model is called where somebody has to recognise it. Stripe's
     * own device_type strings do not read as anything on a settings page.
     */
    private const DEVICE_TYPE_NAMES = [
        self::DEVICE_TYPE_S700 => 'Stripe Reader S700',
        self::DEVICE_TYPE_SIMULATED_S700 => 'Simulated Stripe Reader S700',
        self::DEVICE_TYPE_WISEPAD3 => 'BBPOS WisePad 3',
        self::DEVICE_TYPE_CHIPPER2X => 'BBPOS Chipper 2X BT',
        self::DEVICE_TYPE_M2 => 'Stripe Reader M2',
        self::DEVICE_TYPE_TAP_TO_PAY => 'Tap to Pay',
        self::DEVICE_TYPE_WISEPOS_E => 'BBPOS WisePOS E',
        'simulated_wisepos_e' => 'Simulated BBPOS WisePOS E',
        self::DEVICE_TYPE_S710 => 'Stripe Reader S710',
        'simulated_stripe_s710' => 'Simulated Stripe Reader S710',
        self::DEVICE_TYPE_VERIFONE_P630 => 'Verifone P630',
        self::DEVICE_TYPE_VERIFONE_M425 => 'Verifone M425',
        self::DEVICE_TYPE_VERIFONE_UX700 => 'Verifone UX700',
        self::DEVICE_TYPE_VERIFONE_V660P => 'Verifone V660p',
    ];

    /**
     * The readers whose idle screen a gym can replace with its own picture.
     *
     * `width` and `height` are what Stripe wants a still picture to be, to the
     * pixel: it crops nothing, and scales only a GIF. `formats` is what the
     * model will take. `monochrome` marks a screen that draws two colours and
     * no more, so the picture is reduced to black and white here before Stripe
     * ever sees it — a WisePad 3 handed something it cannot draw can stop
     * connecting altogether.
     *
     * @var array<string, array{width: int, height: int, formats: array<int, string>, monochrome: bool}>
     */
    private const SPLASH_SCREENS = [
        self::DEVICE_TYPE_S700 => ['width' => 1080, 'height' => 1920, 'formats' => ['jpg', 'png', 'gif'], 'monochrome' => false],
        self::DEVICE_TYPE_S710 => ['width' => 1080, 'height' => 1920, 'formats' => ['jpg', 'png', 'gif'], 'monochrome' => false],
        self::DEVICE_TYPE_WISEPOS_E => ['width' => 720, 'height' => 1280, 'formats' => ['jpg', 'png', 'gif'], 'monochrome' => false],
        self::DEVICE_TYPE_VERIFONE_V660P => ['width' => 720, 'height' => 1280, 'formats' => ['jpg', 'png', 'gif'], 'monochrome' => false],
        self::DEVICE_TYPE_VERIFONE_UX700 => ['width' => 720, 'height' => 1280, 'formats' => ['jpg', 'png', 'gif'], 'monochrome' => false],
        self::DEVICE_TYPE_VERIFONE_P630 => ['width' => 320, 'height' => 480, 'formats' => ['jpg', 'png', 'gif'], 'monochrome' => false],
        self::DEVICE_TYPE_VERIFONE_M425 => ['width' => 1280, 'height' => 700, 'formats' => ['jpg', 'png', 'gif'], 'monochrome' => false],
        self::DEVICE_TYPE_WISEPAD3 => ['width' => 320, 'height' => 240, 'formats' => ['png'], 'monochrome' => true],
    ];

    /**
     * What one model's idle screen takes, or null for a model with no screen
     * of its own to put a picture on.
     *
     * @return array{width: int, height: int, formats: array<int, string>, monochrome: bool}|null
     */
    public static function splashScreenFor(string $deviceType): ?array
    {
        return self::SPLASH_SCREENS[trim($deviceType)] ?? null;
    }

    /**
     * Every model that can show a picture of the gym's own.
     *
     * @return array<int, string>
     */
    public static function splashScreenDeviceTypes(): array
    {
        return array_keys(self::SPLASH_SCREENS);
    }

    /**
     * What a model is called on a settings page.
     */
    public static function modelNameFor(string $deviceType): string
    {
        $type = trim($deviceType);

        return self::DEVICE_TYPE_NAMES[$type] ?? ($type !== '' ? $type : 'Card reader');
    }

    /**
     * The models a gym can pick when adding a reader, grouped as the dropdown
     * shows them.
     *
     * @return array<string, array<string, array{name: string, connection: string}>>
     */
    public static function connectableModels(): array
    {
        $grouped = [];

        foreach (self::CONNECTABLE_MODELS as $deviceType => $model) {
            $grouped[$model['group']][$deviceType] = [
                'name' => self::DEVICE_TYPE_NAMES[$deviceType] ?? $deviceType,
                'connection' => $model['connection'],
            ];
        }

        return $grouped;
    }

    /**
     * How a model gets connected, or null for one a gym cannot add.
     */
    public static function connectionFor(string $deviceType): ?string
    {
        return self::CONNECTABLE_MODELS[trim($deviceType)]['connection'] ?? null;
    }

    /**
     * A model name as Stripe's API spells it.
     *
     * A tablet reports the reader it paired with in the Terminal SDK's words,
     * and the SDK says `wisepad_3` where the API says `bbpos_wisepad3`. Left
     * alone, a WisePad 3 would fail the Bluetooth check and be turned away as
     * a countertop reader. Anything unrecognised comes back as it arrived.
     */
    public static function normalizeDeviceType(string $deviceType): string
    {
        $type = strtolower(trim($deviceType));

        return self::SDK_DEVICE_TYPE_ALIASES[$type] ?? $type;
    }

    protected $fillable = [
        'gym_id',
        'stripe_reader_id',
        'stripe_location_id',
        'stripe_account_id',
        'label',
        'device_type',
        'serial_number',
        'status',
        'pairing_state',
        'update_progress',
        'heard_from_at',
        'last_seen_at',
        'last_synced_at',
        'livemode',
        'archived_at',
    ];

    protected static function booted(): void
    {
        // A reader gets the gym's logo as soon as it is enrolled, unless its
        // model already shows the logo or a picture the gym chose. Enrolling
        // can mean a new row, or one brought back after the reader was removed,
        // so both count.
        static::saved(static function (StripeTerminalReader $reader): void {
            $enrolled = $reader->wasRecentlyCreated
                || $reader->wasChanged(['archived_at', 'device_type', 'stripe_account_id']);

            if ($enrolled && $reader->archived_at === null && $reader->gym !== null) {
                StripeTerminalSplashScreenService::applyLogoLater($reader->gym);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'heard_from_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'archived_at' => 'datetime',
            'livemode' => 'boolean',
            'update_progress' => 'integer',
        ];
    }

    /** What the tablet holding a handheld says it is doing. */
    public const PAIRING_STATE_PAIRING = 'pairing';

    public const PAIRING_STATE_UPDATING = 'updating';

    public const PAIRING_STATE_CONNECTED = 'connected';

    /**
     * How long a tablet's word about its reader is worth repeating.
     *
     * A tablet says what it is doing every few seconds while something is
     * happening. Once it stops — the app was closed, the tablet went flat, the
     * reader was carried out of range — the last thing it said stops being
     * true, and showing "updating, 43%" for ever is worse than showing
     * nothing. Three minutes rides out a reload without outliving the truth.
     */
    public const PAIRING_STATE_TTL_SECONDS = 180;

    /**
     * What this reader is doing right now, or '' when nobody has said lately.
     *
     * Only ever about a handheld. A countertop reader talks to Stripe itself,
     * and Stripe's own status is the better answer for one of those.
     */
    public function livePairingState(): string
    {
        if (! $this->isMobile()) {
            return '';
        }

        $state = trim((string) ($this->pairing_state ?? ''));
        if ($state === '' || $this->heard_from_at === null) {
            return '';
        }

        if ($this->heard_from_at->diffInSeconds(now()) > self::PAIRING_STATE_TTL_SECONDS) {
            return '';
        }

        return $state;
    }

    /**
     * Readers are stored in the central DB alongside kiosk_links, which is what
     * assigns them, so the two can be joined in multi_db mode.
     */
    protected function usesTenantConnection(): bool
    {
        return false;
    }

    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Whether Stripe last reported the reader as reachable.
     *
     * Stripe's own guidance is not to block a payment on this — a reader that
     * reports offline can still take one, and a reader that reports online can
     * still be unplugged — so this only ever drives what the owner is shown.
     */
    public function isOnline(): bool
    {
        return $this->status === self::STATUS_ONLINE;
    }

    /**
     * Whether Stripe said the reader was online, recently enough to repeat.
     *
     * A reader that drops off the network keeps its last "online" in this row
     * until somebody reads Stripe again. On a settings page that is a lie that
     * sends an owner looking everywhere but the reader, so a status nobody has
     * confirmed in the last couple of minutes counts as offline.
     */
    public function isConfirmedOnline(int $trustSeconds = 120): bool
    {
        return $this->isOnline()
            && $this->last_synced_at !== null
            && $this->last_synced_at->diffInSeconds(now()) <= $trustSeconds;
    }

    /**
     * Whether this reader pairs to a till or kiosk instead of to Stripe.
     *
     * The whole difference between the two kinds of reader hangs off this: a
     * mobile reader cannot be sent a payment, so the amount has to be handed
     * to the Terminal SDK on the device it is paired with.
     */
    public function isMobile(): bool
    {
        return in_array(trim((string) $this->device_type), self::MOBILE_DEVICE_TYPES, true);
    }

    /**
     * Who collects the card on this reader: the server, or the device's SDK.
     */
    public function collectionMode(): string
    {
        return $this->isMobile()
            ? self::COLLECTION_MODE_NATIVE_SDK
            : self::COLLECTION_MODE_SERVER;
    }

    /**
     * The string a billing intent holds to claim this reader.
     *
     * Two payments must never be open on one device, and this is the value
     * that enforces it. For every reader Stripe knows about it is the tmr_ id,
     * so existing rows are unaffected. A mobile reader gets its serial instead:
     * Stripe does not create one of those until a till first connects to it,
     * and a reader with no id still has to be lockable.
     */
    public function readerKey(): string
    {
        $readerId = trim((string) $this->stripe_reader_id);
        if ($readerId !== '') {
            return $readerId;
        }

        $serial = trim((string) $this->serial_number);

        return $serial !== '' ? 'serial:'.$serial : 'reader-row:'.(int) $this->id;
    }

    /**
     * The model name, for a settings page that has to say which reader is which.
     * An unrecognised device_type is shown as Stripe sent it rather than hidden.
     */
    public function modelName(): string
    {
        return self::modelNameFor((string) $this->device_type);
    }

    /**
     * A simulated reader exists only in a Stripe sandbox. Showing one next to a
     * real reader without saying so is how a gym ends up wondering why a tap
     * never arrives, so the caller needs to be able to tell them apart.
     */
    public function isSimulated(): bool
    {
        return str_starts_with((string) $this->device_type, 'simulated_');
    }

    /**
     * Readers registered against a Stripe account the gym no longer uses must
     * not be offered — the id would resolve to nothing on the new account.
     */
    public function belongsToStripeAccount(string $accountId): bool
    {
        return trim($accountId) !== '' && $this->stripe_account_id === trim($accountId);
    }

    /**
     * How the reader reads on a settings screen: the label the owner gave it,
     * falling back to the serial when they never named it.
     */
    public function displayName(): string
    {
        $label = trim((string) $this->label);
        if ($label !== '') {
            return $label;
        }

        $serial = trim((string) $this->serial_number);

        return $serial !== '' ? $serial : (string) $this->stripe_reader_id;
    }
}
