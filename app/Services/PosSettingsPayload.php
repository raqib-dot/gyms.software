<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Gym;
use App\Models\PosPrinter;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\PosRegisterUser;
use App\Models\Product;
use App\Models\StripeTerminalReader;
use App\Models\User;
use App\Support\Geo\CountryLocales;
use Illuminate\Support\Facades\Storage;

/**
 * Everything the POS settings pages (/pos/settings/...) need, in one JSON blob.
 *
 * Four screens share this builder because they share a tab strip and the same
 * gym context: the tills themselves, receipt setup, which tenders each till
 * offers, and printers.
 *
 * Per-gym POS settings live in gyms.settings['pos']. They cannot live in the
 * `settings` table: that table has a unique `key` column and no gym_id, so on a
 * node with two gyms the second one would overwrite the first one's receipts.
 */
class PosSettingsPayload
{
    /** The sections this page can show. */
    public const SECTIONS = ['index', 'registers', 'receipts', 'payment-methods', 'printers'];

    /** Where the receipt logo is kept, per gym. */
    public const LOGO_DIRECTORY = 'pos/receipt-logo';

    /** A logo is inlined into every till's bootstrap, so it has to stay small. */
    public const LOGO_MAX_KILOBYTES = 256;

    /** What each tender is called on a till, in the words a cashier uses. */
    public const PAYMENT_METHOD_LABELS = [
        'cash' => 'Cash',
        'card' => 'Card (typed in)',
        'card_present' => 'Card reader',
        'bank_transfer' => 'Bank transfer',
        'other' => 'Other',
    ];

    public const PAYMENT_METHOD_HELP = [
        'cash' => 'Notes and coins into the drawer.',
        'card' => 'Card details entered on screen.',
        'card_present' => 'Tap or chip on the card reader at the desk.',
        'bank_transfer' => 'Money the member sends to the gym separately.',
        'other' => 'Anything else, written down as a note.',
    ];

    public const TAX_DISPLAY_LABELS = [
        PosRegister::TAX_DISPLAY_INHERIT => 'Follow the gym setting',
        PosRegister::TAX_DISPLAY_EXCLUSIVE => 'Show tax on its own line',
        PosRegister::TAX_DISPLAY_INCLUSIVE => 'Prices include tax, no tax line',
    ];

    public const PAPER_SIZES = ['58mm', '80mm'];

    /**
     * @return array<string, mixed>
     */
    public function build(Gym $gym, User $viewer, string $section): array
    {
        $section = in_array($section, self::SECTIONS, true) ? $section : 'index';
        $staff = $this->staff($gym);

        return [
            'section' => $section,
            'gym' => [
                'id' => (int) $gym->id,
                'name' => (string) $gym->name,
                'currency' => strtoupper((string) ($gym->currency ?: 'GBP')),
                'currencySymbol' => CountryLocales::currencySymbol((string) ($gym->currency ?: 'GBP')),
            ],
            'tabs' => $this->tabs($section),
            'setup' => $this->setup($gym),
            'registers' => $this->registers($gym, array_column($staff, 'id')),
            'staff' => $staff,
            'readers' => $this->readers($gym),
            'printers' => $this->printers($gym),
            'receipt' => $this->receipt($gym, $section === 'receipts'),
            'options' => [
                'paymentMethods' => $this->paymentMethodOptions(),
                'taxDisplay' => $this->taxDisplayOptions(),
                'paperSizes' => self::PAPER_SIZES,
                'connectionTypes' => $this->connectionTypeOptions(),
            ],
            'permissions' => [
                'canManage' => $viewer->can('manage-settings'),
            ],
            'urls' => $this->urls(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tabs(string $section): array
    {
        $tabs = [
            ['key' => 'index', 'label' => 'Overview', 'url' => route('pos.settings.index')],
            ['key' => 'registers', 'label' => 'Tills', 'url' => route('pos.settings.registers')],
            ['key' => 'receipts', 'label' => 'Receipts', 'url' => route('pos.settings.receipts')],
            ['key' => 'payment-methods', 'label' => 'Payment methods', 'url' => route('pos.settings.payment-methods')],
            ['key' => 'printers', 'label' => 'Printers', 'url' => route('pos.settings.printers')],
        ];

        return array_map(
            static fn (array $tab): array => $tab + ['active' => $tab['key'] === $section],
            $tabs
        );
    }

    /**
     * The numbers on the overview: what is set up and what is still missing.
     *
     * @return array<string, mixed>
     */
    private function setup(Gym $gym): array
    {
        $gymId = (int) $gym->id;

        $productsOnSale = Product::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->where('show_on_pos', true)
            ->where('is_active', true)
            ->count();

        $productsTotal = Product::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->count();

        $registers = PosRegister::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->count();

        $activeRegisters = PosRegister::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->where('is_active', true)
            ->count();

        $printers = PosPrinter::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->where('is_active', true)
            ->count();

        $readers = StripeTerminalReader::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->whereNull('archived_at')
            ->count();

        return [
            'productsOnSale' => $productsOnSale,
            'productsTotal' => $productsTotal,
            'registers' => $registers,
            'activeRegisters' => $activeRegisters,
            'printers' => $printers,
            'readers' => $readers,
        ];
    }

    /**
     * The accounts that can be added to a till. Owners and managers are not
     * here because they can already work every till.
     *
     * @return array<int, array<string, mixed>>
     */
    private function staff(Gym $gym): array
    {
        return User::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->whereIn('role', PosRegisterUser::ASSIGNABLE_ROLES)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (User $user): array => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $staffIds
     * @return array<int, array<string, mixed>>
     */
    private function registers(Gym $gym, array $staffIds): array
    {
        $registers = PosRegister::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->orderBy('name')
            ->get();

        if ($registers->isEmpty()) {
            return [];
        }

        $openShifts = PosRegisterSession::query()
            ->withoutGlobalScope('gym')
            ->with('openedBy:id,name')
            ->where('gym_id', (int) $gym->id)
            ->whereNull('closed_at')
            ->whereIn('pos_register_id', $registers->pluck('id')->all())
            ->get()
            ->keyBy(fn (PosRegisterSession $session): int => (int) $session->pos_register_id);

        // Only accounts the form can still offer, so a row left behind by
        // someone who has since left or changed role drops off on the next save.
        $staffRows = PosRegisterUser::query()
            ->withoutGlobalScopes()
            ->whereIn('pos_register_id', $registers->pluck('id')->all())
            ->whereIn('user_id', $staffIds)
            ->orderBy('id')
            ->get()
            ->groupBy(fn (PosRegisterUser $row): int => (int) $row->pos_register_id);

        return $registers->map(function (PosRegister $register) use ($openShifts, $staffRows): array {
            $shift = $openShifts->get((int) $register->id);

            return [
                'id' => (int) $register->id,
                'name' => (string) $register->name,
                'code' => (string) $register->code,
                'isActive' => (bool) $register->is_active,
                'defaultFloat' => (float) $register->default_float,
                'cardReaderId' => $register->stripe_terminal_reader_id === null
                    ? null
                    : (int) $register->stripe_terminal_reader_id,
                'receiptPrinterId' => $register->receiptPrinterId(),
                'enabledPaymentMethods' => $register->enabledPaymentMethods(),
                'cashConfirmRequired' => $register->cashConfirmRequired(),
                'taxDisplay' => $register->taxDisplay(),
                'tillUrl' => route('pos.register', $register->id),
                'staff' => $staffRows->get((int) $register->id, collect())
                    ->map(static fn (PosRegisterUser $row): array => [
                        'userId' => (int) $row->user_id,
                        'canDiscount' => (bool) $row->can_discount,
                        'canRefund' => (bool) $row->can_refund,
                    ])
                    ->values()
                    ->all(),
                'openShift' => $shift === null ? null : [
                    'id' => (int) $shift->id,
                    'openedAt' => optional($shift->opened_at)->toIso8601String(),
                    'openedByName' => (string) ($shift->openedBy?->name ?? 'Someone'),
                ],
            ];
        })->values()->all();
    }

    /**
     * Card readers the gym has registered with Stripe.
     *
     * These rows are a pointer to a device Stripe owns, and `status` is only as
     * fresh as the last sync, so the page says when it was last seen rather
     * than claiming a reader is online right now.
     *
     * @return array<int, array<string, mixed>>
     */
    private function readers(Gym $gym): array
    {
        return StripeTerminalReader::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->whereNull('archived_at')
            ->orderBy('label')
            ->get()
            ->map(static fn (StripeTerminalReader $reader): array => [
                'id' => (int) $reader->id,
                'name' => $reader->displayName(),
                'status' => (string) ($reader->status ?: 'unknown'),
                'isSimulated' => $reader->isSimulated(),
                'lastSeenAt' => optional($reader->last_seen_at)->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function printers(Gym $gym): array
    {
        return PosPrinter::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(static fn (PosPrinter $printer): array => [
                'id' => (int) $printer->id,
                'name' => (string) $printer->name,
                'connectionType' => (string) $printer->connection_type,
                'address' => (string) ($printer->address ?? ''),
                'paperSize' => (string) ($printer->paper_size ?: '80mm'),
                'isDefault' => (bool) $printer->is_default,
                'isActive' => (bool) $printer->is_active,
            ])
            ->values()
            ->all();
    }

    /**
     * The receipt setup form, plus what the gym record would supply if a field
     * is left blank.
     *
     * @return array<string, mixed>
     */
    private function receipt(Gym $gym, bool $withLogo): array
    {
        $stored = self::receiptSettings($gym);

        return [
            'printCompanyDetails' => (bool) $stored['print_company_details'],
            'companyName' => (string) $stored['company_name'],
            'companyAddress' => (string) $stored['company_address'],
            'companyTelephone' => (string) $stored['company_telephone'],
            'vatNumber' => (string) $stored['vat_number'],
            'footerText' => (string) $stored['footer_text'],
            'printLogo' => (bool) $stored['print_logo'],
            'paperSize' => (string) $stored['paper_size'],
            'showTax' => self::showTaxSetting($gym),
            // The logo travels as a data: URL and can be a few hundred KB, so
            // it is only put in when the page showing it asked for it.
            'logoUrl' => $withLogo ? self::logoDataUrl($gym) : null,
            'hasLogo' => self::logoPath($gym) !== null,
            'fallbacks' => [
                'companyName' => (string) $gym->name,
                'companyAddress' => self::gymAddressLine($gym),
                'companyTelephone' => (string) ($gym->phone ?? ''),
            ],
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function paymentMethodOptions(): array
    {
        return array_map(
            static fn (string $method): array => [
                'value' => $method,
                'label' => self::PAYMENT_METHOD_LABELS[$method] ?? $method,
                'help' => self::PAYMENT_METHOD_HELP[$method] ?? '',
            ],
            PosRegister::PAYMENT_METHODS
        );
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function taxDisplayOptions(): array
    {
        $options = [];

        foreach (self::TAX_DISPLAY_LABELS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function connectionTypeOptions(): array
    {
        $labels = [
            'network' => 'Network (IP address)',
            'bluetooth' => 'Bluetooth',
            'usb' => 'USB',
            'browser' => 'Browser print dialog',
            'android_system' => 'Android print service',
        ];

        $options = [];

        foreach (PosPrinter::CONNECTION_TYPES as $type) {
            $options[] = ['value' => $type, 'label' => $labels[$type] ?? $type];
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function urls(): array
    {
        return [
            'till' => route('pos.index'),
            'products' => route('pos.products.index'),
            'overview' => route('pos.settings.index'),
            'registers' => route('pos.settings.registers'),
            'registersStore' => route('pos.settings.registers.store'),
            'registerUpdate' => route('pos.settings.registers.update', ['register' => 0]),
            'registerDestroy' => route('pos.settings.registers.destroy', ['register' => 0]),
            'receipts' => route('pos.settings.receipts'),
            'receiptsUpdate' => route('pos.settings.receipts.update'),
            'paymentMethods' => route('pos.settings.payment-methods'),
            'paymentMethodsUpdate' => route('pos.settings.payment-methods.update'),
            'printers' => route('pos.settings.printers'),
            'printersStore' => route('pos.settings.printers.store'),
            'printerUpdate' => route('pos.settings.printers.update', ['printer' => 0]),
            'printerDestroy' => route('pos.settings.printers.destroy', ['printer' => 0]),
        ];
    }

    // Shared reads. The till's bootstrap and the receipt renderer need the same
    // answers as this page, so they come from here rather than being worked out
    // twice and drifting apart.

    /**
     * The stored receipt setup, with the gym record filling any blanks.
     *
     * @return array<string, mixed>
     */
    public static function receiptSettings(Gym $gym): array
    {
        $stored = data_get($gym->settings ?? [], 'pos.receipt', []);
        $stored = is_array($stored) ? $stored : [];

        $companyName = trim((string) ($stored['company_name'] ?? ''));
        $companyAddress = trim((string) ($stored['company_address'] ?? ''));
        $companyTelephone = trim((string) ($stored['company_telephone'] ?? ''));
        $paperSize = (string) ($stored['paper_size'] ?? '80mm');

        return [
            'print_company_details' => (bool) ($stored['print_company_details'] ?? true),
            'company_name' => $companyName !== '' ? $companyName : (string) $gym->name,
            'company_address' => $companyAddress !== '' ? $companyAddress : self::gymAddressLine($gym),
            'company_telephone' => $companyTelephone !== '' ? $companyTelephone : (string) ($gym->phone ?? ''),
            'vat_number' => trim((string) ($stored['vat_number'] ?? '')),
            'footer_text' => trim((string) ($stored['footer_text'] ?? '')),
            'print_logo' => (bool) ($stored['print_logo'] ?? false),
            'paper_size' => in_array($paperSize, self::PAPER_SIZES, true) ? $paperSize : '80mm',
            'logo_path' => self::logoPath($gym),
        ];
    }

    /**
     * The receipt branding blob the till composes device-local receipts from.
     *
     * The key names are the till's, not ours: resources/js/pos-register/
     * services/receiptComposer.js reads exactly these, so renaming one here
     * silently drops that line off every printed receipt.
     *
     * @return array<string, mixed>
     */
    public static function receiptBranding(Gym $gym, ?PosRegister $register = null): array
    {
        $settings = self::receiptSettings($gym);

        return [
            'company_name' => $settings['company_name'],
            'print_company_details' => $settings['print_company_details'],
            'company_address' => $settings['company_address'],
            'company_telephone' => $settings['company_telephone'],
            'vat_number' => $settings['vat_number'],
            'print_logo' => $settings['print_logo'],
            'logo_data_url' => $settings['print_logo'] ? self::logoDataUrl($gym) : null,
            'footer_text' => $settings['footer_text'],
            'paper_size' => $settings['paper_size'],
            'show_tax' => self::showTax($gym, $register),
        ];
    }

    /**
     * Whether the cart and the receipt show tax on its own line.
     *
     * A till can override the gym; 'inherit' hands the decision back.
     */
    public static function showTax(Gym $gym, ?PosRegister $register = null): bool
    {
        $display = $register?->taxDisplay() ?? PosRegister::TAX_DISPLAY_INHERIT;

        if ($display === PosRegister::TAX_DISPLAY_EXCLUSIVE) {
            return true;
        }

        if ($display === PosRegister::TAX_DISPLAY_INCLUSIVE) {
            return false;
        }

        return self::showTaxSetting($gym);
    }

    /**
     * The gym's own answer, before any till overrides it.
     */
    public static function showTaxSetting(Gym $gym): bool
    {
        $value = data_get($gym->settings ?? [], 'pos.show_tax');

        return $value === null ? true : (bool) $value;
    }

    /**
     * Where this gym's receipt logo is stored on the local disk, if it has one.
     */
    public static function logoPath(Gym $gym): ?string
    {
        $path = trim((string) data_get($gym->settings ?? [], 'pos.receipt.logo_path', ''));

        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        return Storage::disk('local')->exists($path) ? $path : null;
    }

    /**
     * The logo as a data: URL.
     *
     * The till prints from the device, sometimes with no network, so the image
     * has to travel inside the receipt rather than as a link to fetch later.
     */
    public static function logoDataUrl(Gym $gym): ?string
    {
        $path = self::logoPath($gym);

        if ($path === null) {
            return null;
        }

        $binary = Storage::disk('local')->get($path);

        if ($binary === null || $binary === '') {
            return null;
        }

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };

        return 'data:'.$mime.';base64,'.base64_encode($binary);
    }

    /**
     * The gym's address on one line, the way it reads on a receipt.
     */
    public static function gymAddressLine(Gym $gym): string
    {
        $parts = array_filter([
            trim((string) ($gym->address_line_1 ?? '')),
            trim((string) ($gym->address_line_2 ?? '')),
            trim((string) ($gym->city ?? '')),
            trim((string) ($gym->postcode ?? '')),
        ], static fn (string $part): bool => $part !== '');

        return implode(', ', $parts);
    }
}
