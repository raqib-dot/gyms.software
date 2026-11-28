<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\PosPrinter;
use App\Models\PosPrintJob;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Support\Facades\Storage;

/**
 * Everything the till needs to work once, in one payload.
 *
 * The register asks for this at boot (and keeps a copy on the device so it
 * still sells when the line is down), so it has to be complete and it has to
 * be cheap: two selects for the catalogue, one for the open shift, a couple of
 * counts for the badges.
 *
 * MONEY: prices go up in the product's own terms. A gym that prices its drinks
 * tax-inclusive gets its shelf prices; a gym that prices them net gets net
 * prices; `price_includes_tax` on each row says which, and the till branches on
 * it the same way PosCartPricingService does. That is what lets three GBP 34.99
 * tubs ring up at GBP 104.97 — the till multiplies the shelf price and digs the
 * VAT out afterwards, instead of multiplying a rounded net price.
 *
 * `unit_price` is the figure the cart multiplies. `gross_price` and `net_price`
 * are the same money viewed each way, for display. `price` is only what the
 * tile prints: net when the till shows a separate tax line, gross when it shows
 * tax-inclusive prices.
 */
class PosSnapshotService
{
    /** A catalogue bigger than this is not a till's catalogue any more. */
    private const MAX_PRODUCTS = 2000;

    /** More plans than any desk sells from; the till shows them as tiles. */
    private const MAX_MEMBERSHIP_PLANS = 200;

    /** Above this the logo is left out rather than embedded in every snapshot. */
    private const MAX_LOGO_BYTES = 262144;

    /**
     * What the till shows on a cart line note chip when the gym has not
     * written its own. Deliberately gym words: the register's own built-in
     * fallback list is a coffee shop's.
     *
     * @var array<int, array{label: string, emoji: string}>
     */
    private const DEFAULT_LINE_NOTE_PRESETS = [
        ['label' => 'Staff purchase', 'emoji' => ''],
        ['label' => 'Gift', 'emoji' => ''],
        ['label' => 'Size exchange', 'emoji' => ''],
        ['label' => 'To collect', 'emoji' => ''],
        ['label' => 'Price checked', 'emoji' => ''],
    ];

    /**
     * The full boot snapshot.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Gym $gym, PosRegister $register): array
    {
        $showTax = $this->showsTaxSeparately($gym, $register);
        $products = $this->products($gym, $showTax);

        return [
            'cursor' => $this->cursor($gym),
            'generated_at' => now()->toIso8601String(),
            'currency' => $this->currency($gym),
            'products' => $products,
            'categories' => $this->categories($gym, $products),
            'membership_plans' => $this->membershipPlans($gym),
            'catalog_version' => $this->catalogVersion($gym),
            'register' => $this->registerBlock($gym, $register, $showTax),
            'gym' => $this->gymBlock($gym),
            'receipt' => $this->receiptBranding($gym, $register, withLogo: true),
            'operations_summary' => $this->operationsSummary($gym),
        ];
    }

    /**
     * How far the device has read. The till sends this back on its next boot
     * so the server can tell whether anything in the shop has changed.
     *
     * It is the moment the catalogue last changed, as a unix timestamp, so it
     * only ever goes forward and any two nodes agree on it.
     */
    public function cursor(Gym $gym): int
    {
        $gymId = (int) $gym->id;

        $latest = 0;

        foreach ([Product::class, ProductCategory::class] as $model) {
            /** @var \Illuminate\Database\Eloquent\Model $model */
            $stamp = $model::query()
                ->withoutGlobalScopes()
                ->where('gym_id', $gymId)
                ->max('updated_at');

            if ($stamp !== null) {
                $latest = max($latest, (int) strtotime((string) $stamp));
            }
        }

        return $latest;
    }

    /**
     * The shop, as the till reads it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function products(Gym $gym, ?bool $showTax = null): array
    {
        $showTax ??= true;

        $rows = Product::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->forPos()
            ->orderBy('display_order')
            ->orderBy('name')
            ->limit(self::MAX_PRODUCTS)
            ->get();

        $currency = $this->currency($gym);

        return $rows->map(function (Product $product) use ($currency, $showTax): array {
            $taxRate = round((float) $product->tax_rate, 2);
            $includesTax = (bool) $product->price_includes_tax;

            // Native money first: a tax-inclusive product's own price IS the
            // shelf price, and the till has to multiply that figure by the
            // quantity untouched. Net and gross are derived from it for
            // display; nothing downstream re-derives the native amount.
            $nativeMinor = PosMoney::toMinor((float) $product->price);
            $grossMinor = $includesTax
                ? $nativeMinor
                : PosMoney::grossFromNet($nativeMinor, $taxRate);
            $netMinor = $includesTax
                ? PosMoney::netFromGross($nativeMinor, $taxRate)
                : $nativeMinor;

            $native = PosMoney::toMajor($nativeMinor);
            $net = PosMoney::toMajor($netMinor);
            $gross = PosMoney::toMajor($grossMinor);

            // The member price is published in the SAME money as unit_price —
            // the product's own, gross on a tax-inclusive product — because
            // that is the figure the server charges a member (see
            // Product::getPriceForUser). Converting it to net here told the
            // till the member paid GBP 24.99 on a sale rung at GBP 29.99.
            $memberPrice = $product->member_price !== null
                ? PosMoney::toMajor(PosMoney::toMinor((float) $product->member_price))
                : null;

            return [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'sku' => (string) ($product->sku ?? ''),
                'barcode' => (string) ($product->barcode ?? ''),
                'description' => (string) ($product->description ?? ''),
                'product_category_id' => $product->product_category_id !== null
                    ? (int) $product->product_category_id
                    : null,
                'display_order' => (int) ($product->display_order ?? 0),

                // What the tile prints. Net when the till shows a separate tax
                // line, gross when it is set to show tax-inclusive prices.
                'price' => $showTax ? $net : $gross,
                // What the cart multiplies by the quantity: the product's own
                // money, gross for a tax-inclusive product and net for a
                // tax-exclusive one. `price_includes_tax` says which, and the
                // till branches on it exactly as PosCartPricingService does.
                'unit_price' => $native,
                'price_includes_tax' => $includesTax,
                'gross_price' => $gross,
                'net_price' => $net,
                'tax_rate' => $taxRate,
                'tax_rate_percent' => $taxRate,

                'member_price' => $memberPrice,
                'member_discount_percentage' => $product->member_discount_percentage !== null
                    ? round((float) $product->member_discount_percentage, 2)
                    : null,
                'eligible_for_member_discount' => (bool) $product->eligible_for_member_discount,

                'track_inventory' => (bool) $product->track_inventory,
                'stock_quantity' => (int) $product->stock_quantity,
                'low_stock_threshold' => (int) $product->low_stock_threshold,
                'allow_backorder' => (bool) $product->allow_backorder,

                'image_url' => $product->image_path
                    ? route('pos.products.image', ['product' => (int) $product->id])
                    : null,
                'currency' => $currency,
                'updated_at' => $product->updated_at?->toIso8601String(),
            ];
        })->all();
    }

    /**
     * The chips above the grid.
     *
     * Only categories that actually have something on sale are sent: a chip
     * that opens onto an empty grid is a dead end for the cashier.
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return array<int, array<string, mixed>>
     */
    public function categories(Gym $gym, array $products = []): array
    {
        $inUse = [];
        foreach ($products as $product) {
            $categoryId = $product['product_category_id'] ?? null;
            if ($categoryId !== null) {
                $inUse[(int) $categoryId] = true;
            }
        }

        if ($inUse === []) {
            return [];
        }

        return ProductCategory::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('is_active', true)
            ->whereIn('id', array_keys($inUse))
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(static fn (ProductCategory $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
                'slug' => (string) ($category->slug ?? ''),
                'color' => (string) ($category->color ?? ''),
                'display_order' => (int) ($category->display_order ?? 0),
            ])
            ->all();
    }

    /**
     * The memberships the desk can sell right now.
     *
     * The same list the kiosk's till tab sells from — active, visible, inside
     * its on-sale dates — less the plans this gym has no way of charging and
     * the ones that are full, because MembershipService::createMembership
     * refuses both and it refuses them after the member has paid.
     *
     * A membership carries no tax, so there is one price and the cart
     * multiplies it as it stands.
     *
     * @return array<int, array<string, mixed>>
     */
    public function membershipPlans(Gym $gym): array
    {
        $currency = $this->currency($gym);

        return MembershipPlan::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            // Dropping the global scopes drops the soft-delete one with them.
            ->whereNull('deleted_at')
            ->available()
            ->sellableBy($gym)
            ->orderBy('display_order')
            ->orderBy('name')
            ->limit(self::MAX_MEMBERSHIP_PLANS)
            ->get()
            ->filter(static fn (MembershipPlan $plan): bool => $plan->hasCapacity())
            ->map(static function (MembershipPlan $plan) use ($currency): array {
                $price = PosMoney::toMajor(PosMoney::toMinor((float) $plan->price));

                return [
                    'id' => (int) $plan->id,
                    'name' => (string) $plan->name,
                    'description' => (string) ($plan->description ?? ''),
                    'price' => $price,
                    'unit_price' => $price,
                    'billing_description' => (string) $plan->billing_description,
                    'audience' => (string) $plan->audience,
                    'audience_label' => $plan->isGendered() ? $plan->audienceLabel() : '',
                    'display_order' => (int) ($plan->display_order ?? 0),
                    'currency' => $currency,
                    'updated_at' => $plan->updated_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * A short stamp that changes whenever what the till sells changes.
     *
     * The till asks for this every few seconds and fetches the catalogue again
     * when the answer is not the one it is holding, which is how a price the
     * owner has just edited reaches a till that has been open since morning.
     *
     * Products and categories are summed up as "newest edit, how many": an
     * edit or a soft delete moves the first, a hard delete moves the second.
     * Memberships are read through membershipPlans() instead, because a plan
     * can come on or off sale without anyone touching it — its dates arrive, or
     * it fills up.
     */
    public function catalogVersion(Gym $gym): string
    {
        $gymId = (int) $gym->id;
        $parts = [];

        foreach ([Product::class, ProductCategory::class] as $model) {
            /** @var \Illuminate\Database\Eloquent\Model $model */
            $row = $model::query()
                ->withoutGlobalScopes()
                ->where('gym_id', $gymId)
                ->selectRaw('MAX(updated_at) as newest, COUNT(*) as total')
                ->toBase()
                ->first();

            $parts[] = (string) ($row->newest ?? '').'#'.(int) ($row->total ?? 0);
        }

        foreach ($this->membershipPlans($gym) as $plan) {
            $parts[] = $plan['id'].'@'.$plan['updated_at'].'@'.$plan['price'];
        }

        return substr(sha1(implode('|', $parts)), 0, 16);
    }

    /**
     * Whether this till shows prices with a separate tax line.
     *
     * The till's own setting wins; 'inherit' hands the decision back to the
     * gym's POS settings, which default to showing tax.
     */
    public function showsTaxSeparately(Gym $gym, PosRegister $register): bool
    {
        return match ($register->taxDisplay()) {
            PosRegister::TAX_DISPLAY_EXCLUSIVE => true,
            PosRegister::TAX_DISPLAY_INCLUSIVE => false,
            default => (bool) data_get($gym->settings ?? [], 'pos.show_tax', true),
        };
    }

    /**
     * What goes at the top and the bottom of a receipt.
     *
     * The till keeps a copy so it can print with no network. The logo is only
     * embedded in the snapshot copy — the page copy would bloat the HTML.
     *
     * @return array<string, mixed>
     */
    public function receiptBranding(Gym $gym, PosRegister $register, bool $withLogo = false): array
    {
        $settings = $gym->settings ?? [];
        $receipt = is_array(data_get($settings, 'pos.receipt')) ? data_get($settings, 'pos.receipt') : [];

        $printer = $this->receiptPrinter($gym, $register);

        $branding = [
            'print_company_details' => (bool) ($receipt['print_company_details'] ?? true),
            'company_name' => trim((string) ($receipt['company_name'] ?? '')) ?: (string) $gym->name,
            'company_address' => trim((string) ($receipt['company_address'] ?? '')) ?: (string) $gym->full_address,
            'company_telephone' => trim((string) ($receipt['company_telephone'] ?? '')) ?: (string) ($gym->phone ?? ''),
            'vat_number' => trim((string) ($receipt['vat_number'] ?? '')),
            'footer_text' => trim((string) ($receipt['footer_text'] ?? '')),
            'print_logo' => (bool) ($receipt['print_logo'] ?? false),
            'logo_data_url' => null,
            'paper_size' => (string) ($printer?->paper_size ?? ($receipt['paper_size'] ?? '80mm')),
            'show_tax' => $this->showsTaxSeparately($gym, $register),
            'currency' => $this->currency($gym),
            // Where the paper comes out. The till app prints straight to the
            // printer, so it needs the address and not only the name.
            'printer' => $this->printTarget($printer),
        ];

        if ($withLogo && $branding['print_logo']) {
            $branding['logo_data_url'] = $this->logoDataUrl($gym, $receipt['logo_path'] ?? null);
        }

        return $branding;
    }

    /**
     * The cart-line note chips this gym uses.
     *
     * Null is never returned: an empty array means the gym cleared the strip
     * on purpose, and the till respects that.
     *
     * @return array<int, array{label: string, emoji: string}>
     */
    public function lineNotePresets(Gym $gym): array
    {
        $saved = data_get($gym->settings ?? [], 'pos.line_note_presets');

        if (! is_array($saved)) {
            return self::DEFAULT_LINE_NOTE_PRESETS;
        }

        $presets = [];
        foreach ($saved as $preset) {
            $label = is_array($preset)
                ? trim((string) ($preset['label'] ?? ''))
                : trim((string) $preset);

            if ($label === '') {
                continue;
            }

            $presets[] = [
                'label' => $label,
                'emoji' => is_array($preset) ? (string) ($preset['emoji'] ?? '') : '',
            ];
        }

        return $presets;
    }

    /**
     * What the till app needs to reach a printer itself, or null when there
     * is nowhere to print.
     *
     * @return array{id: int, name: string, connection_type: string, address: string, paper_size: string}|null
     */
    public function printTarget(?PosPrinter $printer): ?array
    {
        if (! $printer instanceof PosPrinter) {
            return null;
        }

        return [
            'id' => (int) $printer->id,
            'name' => (string) $printer->name,
            'connection_type' => (string) $printer->connection_type,
            'address' => (string) ($printer->address ?? ''),
            'paper_size' => (string) $printer->paper_size,
        ];
    }

    /**
     * The receipt printer this till prints to, if one is picked.
     */
    public function receiptPrinter(Gym $gym, PosRegister $register): ?PosPrinter
    {
        $printerId = $register->receiptPrinterId();

        $query = PosPrinter::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('is_active', true);

        if ($printerId !== null) {
            $picked = (clone $query)->whereKey($printerId)->first();

            if ($picked instanceof PosPrinter) {
                return $picked;
            }
        }

        return $query->where('is_default', true)->orderBy('id')->first();
    }

    /**
     * The badge counts the topbar wakes up with.
     *
     * @return array<string, array<string, int>>
     */
    public function operationsSummary(Gym $gym): array
    {
        $gymId = (int) $gym->id;

        $printJobs = PosPrintJob::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gymId)
            ->selectRaw('status, COUNT(*) as total')
            ->whereIn('status', [PosPrintJob::STATUS_FAILED, PosPrintJob::STATUS_QUEUED])
            ->groupBy('status')
            ->pluck('total', 'status');

        $tracked = Product::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gymId)
            ->forPos()
            ->where('track_inventory', true);

        $out = (clone $tracked)->where('stock_quantity', '<=', 0)->count();
        $low = (clone $tracked)
            ->where('stock_quantity', '>', 0)
            ->where('low_stock_threshold', '>', 0)
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->count();

        return [
            'print_jobs' => [
                'failed' => (int) ($printJobs[PosPrintJob::STATUS_FAILED] ?? 0),
                'pending' => (int) ($printJobs[PosPrintJob::STATUS_QUEUED] ?? 0),
            ],
            'stock_alerts' => [
                'out' => $out,
                'low' => $low,
            ],
        ];
    }

    /**
     * Which tenders this till offers, in the register's own words.
     *
     * Null means nobody ever chose, so the till shows all of them. The gym
     * calls a reader payment `card_present`; the register only knows `card`
     * and picks the reader itself when one is assigned.
     *
     * @return array<int, string>|null
     */
    public function enabledPaymentMethods(PosRegister $register): ?array
    {
        $methods = $register->enabledPaymentMethods();

        if ($methods === null) {
            return null;
        }

        $mapped = [];
        foreach ($methods as $method) {
            $code = $method === 'card_present' ? 'card' : $method;

            if (! in_array($code, $mapped, true)) {
                $mapped[] = $code;
            }
        }

        return $mapped;
    }

    /**
     * @return array<string, mixed>
     */
    private function registerBlock(Gym $gym, PosRegister $register, bool $showTax): array
    {
        $shift = $this->openShift($register);
        $printer = $this->receiptPrinter($gym, $register);

        return [
            'id' => (int) $register->id,
            'uuid' => (string) $register->uuid,
            'name' => (string) $register->name,
            'code' => (string) $register->code,
            'default_float' => round((float) $register->default_float, 2),
            'tax_display' => $register->taxDisplay(),
            'show_tax' => $showTax,
            'cash_confirm_required' => $register->cashConfirmRequired(),
            'enabled_payment_methods' => $this->enabledPaymentMethods($register),
            'line_note_presets' => $this->lineNotePresets($gym),
            'receipt_printer_id' => $printer?->id !== null ? (int) $printer->id : null,
            'receipt_printer_name' => $printer?->name,
            'active_session_id' => $shift?->id !== null ? (int) $shift->id : null,
            'session_user_id' => $shift?->opened_by_user_id !== null ? (int) $shift->opened_by_user_id : null,
            'session_user_name' => $shift?->openedBy?->name,
            'session_opened_at' => $shift?->opened_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function gymBlock(Gym $gym): array
    {
        return [
            'id' => (int) $gym->id,
            'name' => (string) $gym->name,
            'currency' => $this->currency($gym),
            'timezone' => $this->timezone($gym),
            'logo_url' => $gym->logo_path ? route('gyms.logo', ['gym' => (int) $gym->id]) : null,
        ];
    }

    private function openShift(PosRegister $register): ?PosRegisterSession
    {
        return PosRegisterSession::query()
            ->withoutGlobalScopes()
            ->with('openedBy:id,name')
            ->where('gym_id', (int) $register->gym_id)
            ->where('pos_register_id', (int) $register->id)
            ->whereNull('closed_at')
            ->orderByDesc('id')
            ->first();
    }

    public function currency(Gym $gym): string
    {
        return strtoupper(trim((string) ($gym->currency ?: 'GBP')));
    }

    /**
     * The zone the server reads the gym's dates in. Same rule as
     * TenantContext::applyGymTimezone: no zone, or one PHP does not know,
     * means UTC. The till page and the snapshot both send this, so a till
     * that booted from either agrees with the server on which day "today" is.
     */
    public function timezone(Gym $gym): string
    {
        $zone = trim((string) $gym->timezone);

        if ($zone === '') {
            return 'UTC';
        }

        try {
            new \DateTimeZone($zone);
        } catch (\Throwable) {
            return 'UTC';
        }

        return $zone;
    }

    /**
     * The gym's logo as a data: URL, so a till with no network still prints a
     * branded receipt. Skipped when the file is missing or too big to carry.
     */
    private function logoDataUrl(Gym $gym, mixed $logoPath): ?string
    {
        $path = trim((string) ($logoPath ?: $gym->logo_path ?: ''));

        if ($path === '') {
            return null;
        }

        try {
            $disk = Storage::disk('local');

            if (! $disk->exists($path)) {
                return null;
            }

            if ($disk->size($path) > self::MAX_LOGO_BYTES) {
                return null;
            }

            $binary = $disk->get($path);
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($binary) || $binary === '') {
            return null;
        }

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => 'image/jpeg',
        };

        return 'data:'.$mime.';base64,'.base64_encode($binary);
    }
}
