<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class BillingInvoicePdfService
{
    public const SIGNUP_INITIAL_PAYMENT_KEY = 'signup-initial-payment';

    /**
     * Invoice branding settings, editable from System Settings → Billing.
     * The defaults keep the values that were previously hard-coded here.
     */
    public const COMPANY_NAME_KEY = 'billing.invoice.company_name';

    public const BILLING_EMAIL_KEY = 'billing.invoice.billing_email';

    public const WEBSITE_KEY = 'billing.invoice.website';

    public const COMPANY_NAME_DEFAULT = 'gyms.software';

    public const BILLING_EMAIL_DEFAULT = 'billing@gyms.software';

    public const WEBSITE_DEFAULT = 'gyms.software';

    public function __construct(
        private readonly PackageAddonConfigService $packageAddonConfig,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function signupInitialPaymentInvoice(Gym $gym): ?array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        if ((string) data_get($settings, 'onboarding.initial_payment.status') !== 'paid') {
            return null;
        }

        $amount = (float) data_get($settings, 'onboarding.initial_payment.amount', 0);
        if ($amount <= 0) {
            return null;
        }

        $timezone = $this->invoiceTimezone($gym);
        $issuedAt = $this->timestamp(
            data_get($settings, 'onboarding.initial_payment.paid_at')
                ?: data_get($settings, 'onboarding.initial_payment.created_at'),
            $timezone
        );
        $generatedAt = now()->copy()->timezone($timezone);

        $package = $this->resolvePackage($gym, $settings);
        $packageDetails = $this->packageInvoiceDetails($package, $settings);
        $packageCurrency = strtoupper((string) data_get($packageDetails, 'currency', data_get($settings, 'onboarding.initial_payment.currency', 'GBP')));
        $paymentCurrency = strtoupper((string) data_get($settings, 'onboarding.initial_payment.currency', $packageCurrency));
        $billingPeriod = (string) data_get($packageDetails, 'billing_period', 'monthly');
        $periodLabel = $this->periodLabel($billingPeriod);
        $trialDays = max(1, (int) data_get($settings, 'onboarding.pending_trial_days', 14));
        $trialEndsAt = $gym->paidSignupTrialEndsAt()?->copy()->timezone($timezone)
            ?? $issuedAt->copy()->addDays($trialDays);
        $owner = $gym->owners()->oldest('id')->first();
        // Add-ons are priced in the package's currency and period: Stripe put
        // them on the same subscription, which cannot mix either.
        $addons = $this->addonRows($gym, $settings, $packageCurrency, $billingPeriod);
        $packageMonthlyAmount = (float) data_get($packageDetails, 'price', 0);
        $recurring = $this->recurringTotal($packageMonthlyAmount, $packageCurrency, $billingPeriod, $addons);

        $packageName = trim((string) data_get($packageDetails, 'name', ''));
        $packageName = $packageName !== '' ? $packageName : 'Selected package';
        $invoiceNumber = 'GS-'.$gym->id.'-SIGNUP-'.$issuedAt->format('YmdHis');

        return [
            'invoice' => [
                'key' => self::SIGNUP_INITIAL_PAYMENT_KEY,
                'number' => $invoiceNumber,
                'status' => 'Paid',
                'issued_at' => $issuedAt,
                'issued_at_label' => $this->dateTimeLabel($issuedAt),
                'generated_at' => $generatedAt,
                'generated_at_label' => $this->dateTimeLabel($generatedAt),
                'filename' => $this->filename($gym, $invoiceNumber),
            ],
            'brand' => [
                'name' => $this->brandSetting(self::COMPANY_NAME_KEY, self::COMPANY_NAME_DEFAULT),
                'logo_data_uri' => $this->logoDataUri(),
                'email' => $this->brandSetting(self::BILLING_EMAIL_KEY, self::BILLING_EMAIL_DEFAULT),
                'website' => $this->brandSetting(self::WEBSITE_KEY, self::WEBSITE_DEFAULT),
            ],
            'customer' => [
                'gym_name' => (string) ($gym->name ?: 'Gym'),
                'owner_name' => (string) ($owner?->name ?: 'Gym owner'),
                'owner_email' => (string) ($owner?->email ?: $gym->email),
                'gym_email' => (string) $gym->email,
                'address' => $this->customerAddress($gym),
            ],
            'payment' => [
                'description' => 'Launch trial commitment payment',
                'amount' => $amount,
                'amount_label' => $this->moneyLabel($amount, $paymentCurrency),
                'currency' => $paymentCurrency,
                'stripe_customer_id' => (string) ($gym->stripe_customer_id ?? ''),
                'payment_intent_id' => (string) data_get($settings, 'onboarding.initial_payment.payment_intent_id', ''),
                'payment_method_id' => (string) data_get($settings, 'onboarding.initial_payment.payment_method_id', ''),
            ],
            'trial' => [
                'days' => $trialDays,
                'starts_at_label' => $this->dateTimeLabel($issuedAt),
                'ends_at_label' => $this->dateTimeLabel($trialEndsAt),
            ],
            'package' => [
                'name' => $packageName,
                'code' => (string) data_get($packageDetails, 'code', ''),
                'description' => (string) data_get($packageDetails, 'description', ''),
                'monthly_amount' => $packageMonthlyAmount,
                'monthly_amount_label' => $this->moneyLabel($packageMonthlyAmount, $packageCurrency),
                'billing_period' => $billingPeriod,
                'period_label' => $periodLabel,
                'features' => $package instanceof GymPackage ? $this->featureRows($package) : [],
                'limits' => $package instanceof GymPackage ? $this->limitRows($package, $addons) : [],
            ],
            'addons' => $addons,
            'recurring_items' => $this->recurringRows($packageName, $packageMonthlyAmount, $packageCurrency, $addons),
            'line_items' => [
                [
                    'description' => 'Launch trial commitment payment',
                    'details' => 'Paid today to unlock the '.$trialDays.'-day full access trial.',
                    'quantity' => 1,
                    'unit_amount_label' => $this->moneyLabel($amount, $paymentCurrency),
                    'total_label' => $this->moneyLabel($amount, $paymentCurrency),
                ],
                [
                    'description' => $packageName.' package trial access',
                    'details' => 'Full package access during the trial window.',
                    'quantity' => 1,
                    'unit_amount_label' => $this->moneyLabel(0, $paymentCurrency),
                    'total_label' => $this->moneyLabel(0, $paymentCurrency),
                ],
            ],
            'totals' => [
                'paid_today' => $amount,
                'paid_today_label' => $this->moneyLabel($amount, $paymentCurrency),
                'recurring_monthly' => $recurring['total'],
                'recurring_monthly_label' => $recurring['label'],
                'recurring_period_label' => $periodLabel,
                'recurring_starts_label' => $trialEndsAt->format('F j, Y'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    public function render(array $invoice): string
    {
        if ($this->canUseDompdf()) {
            try {
                return $this->renderWithDompdf($invoice);
            } catch (\Throwable $e) {
                Log::warning('Dompdf invoice rendering failed; using native PDF fallback.', [
                    'invoice_number' => (string) data_get($invoice, 'invoice.number', ''),
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return $this->renderNativePdf($invoice);
    }

    protected function canUseDompdf(): bool
    {
        return class_exists(\Dompdf\Dompdf::class)
            && class_exists(\Dompdf\Options::class);
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function renderWithDompdf(array $invoice): string
    {
        $options = new \Dompdf\Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml(view('billing.invoice-pdf', ['invoice' => $invoice])->render());
        $dompdf->setPaper('a4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function renderNativePdf(array $invoice): string
    {
        $rows = $this->nativePdfRows($invoice);
        $pages = array_chunk($rows, 42);
        if ($pages === []) {
            $pages = [[]];
        }

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
        ];
        $pageIds = [];
        $nextObjectId = 5;

        foreach ($pages as $pageIndex => $pageRows) {
            $contentStream = $this->nativePdfPageStream($pageRows, $pageIndex + 1, count($pages));
            $contentId = $nextObjectId++;
            $pageId = $nextObjectId++;

            $objects[$contentId] = '<< /Length '.strlen($contentStream)." >>\nstream\n".$contentStream."\nendstream";
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $pageIds[] = $pageId.' 0 R';
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $pageIds).'] /Count '.count($pageIds).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objects as $objectId => $body) {
            $offsets[$objectId] = strlen($pdf);
            $pdf .= $objectId." 0 obj\n".$body."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        foreach (array_keys($objects) as $objectId) {
            $pdf .= str_pad((string) $offsets[$objectId], 10, '0', STR_PAD_LEFT)." 00000 n \n";
        }

        $pdf .= "trailer\n<< /Size ".(count($objects) + 1).' /Root 1 0 R >>'."\n";
        $pdf .= "startxref\n".$xrefOffset."\n%%EOF\n";

        return $pdf;
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @return array<int, array{text: string, font: string, size: int, indent: int}>
     */
    private function nativePdfRows(array $invoice): array
    {
        $rows = [];
        $add = function (string $text, string $font = 'F1', int $size = 10, int $indent = 0) use (&$rows): void {
            foreach ($this->wrapNativePdfText($text, $indent) as $line) {
                $rows[] = [
                    'text' => $line,
                    'font' => $font,
                    'size' => $size,
                    'indent' => $indent,
                ];
            }
        };
        $space = function () use (&$rows): void {
            $rows[] = ['text' => '', 'font' => 'F1', 'size' => 6, 'indent' => 0];
        };

        $add($this->nativeValue($invoice, 'brand.name') ?: self::COMPANY_NAME_DEFAULT, 'F2', 22);
        $add('Invoice '.$this->nativeValue($invoice, 'invoice.number').' - '.$this->nativeValue($invoice, 'invoice.status'), 'F2', 14);
        $add('Issued: '.$this->nativeValue($invoice, 'invoice.issued_at_label').' | Generated: '.$this->nativeValue($invoice, 'invoice.generated_at_label'));
        $space();

        $add('Bill To', 'F2', 12);
        $add($this->nativeValue($invoice, 'customer.gym_name'));
        $add($this->nativeValue($invoice, 'customer.owner_name').' <'.$this->nativeValue($invoice, 'customer.owner_email').'>');
        if ($this->nativeValue($invoice, 'customer.address') !== '') {
            $add($this->nativeValue($invoice, 'customer.address'));
        }
        $space();

        $add('Summary', 'F2', 12);
        $add('Paid today: '.$this->nativeValue($invoice, 'totals.paid_today_label'));
        $add('Trial: '.$this->nativeValue($invoice, 'trial.days').' days, ending '.$this->nativeValue($invoice, 'trial.ends_at_label'));
        $add(($this->nativeValue($invoice, 'totals.recurring_period_label') ?: 'Monthly').' after trial: '.$this->nativeValue($invoice, 'totals.recurring_monthly_label').' from '.$this->nativeValue($invoice, 'totals.recurring_starts_label'));
        $space();

        $add('Payment Breakdown', 'F2', 12);
        foreach ((array) data_get($invoice, 'line_items', []) as $item) {
            $item = (array) $item;
            $add(
                $this->nativeValue($item, 'description').' | Qty '.$this->nativeValue($item, 'quantity').' | '.$this->nativeValue($item, 'unit_amount_label').' | '.$this->nativeValue($item, 'total_label'),
                'F1',
                10,
                12
            );
            if ($this->nativeValue($item, 'details') !== '') {
                $add($this->nativeValue($item, 'details'), 'F1', 9, 24);
            }
        }
        $space();

        $add('Upcoming Recurring Breakdown', 'F2', 12);
        foreach ((array) data_get($invoice, 'recurring_items', []) as $item) {
            $item = (array) $item;
            $add(
                $this->nativeValue($item, 'description').' | Qty '.$this->nativeValue($item, 'quantity').' | '.$this->nativeValue($item, 'unit_amount_label').' | '.$this->nativeValue($item, 'monthly_total_label'),
                'F1',
                10,
                12
            );
            if ($this->nativeValue($item, 'details') !== '') {
                $add($this->nativeValue($item, 'details'), 'F1', 9, 24);
            }
        }
        $add(($this->nativeValue($invoice, 'totals.recurring_period_label') ?: 'Monthly').' after trial total: '.$this->nativeValue($invoice, 'totals.recurring_monthly_label').' from '.$this->nativeValue($invoice, 'totals.recurring_starts_label'), 'F1', 10, 12);
        $space();

        $add('Package Selected', 'F2', 12);
        $add($this->nativeValue($invoice, 'package.name').' - '.$this->nativeValue($invoice, 'package.monthly_amount_label').' / '.$this->nativeValue($invoice, 'package.billing_period'), 'F1', 10, 12);

        $add('Package Features', 'F2', 12);
        foreach (array_slice((array) data_get($invoice, 'package.features', []), 0, 12) as $feature) {
            $feature = (array) $feature;
            $add(($this->nativeValue($feature, 'enabled') ? 'Included: ' : 'Not included: ').$this->nativeValue($feature, 'label'), 'F1', 9, 12);
        }

        $add('Package Limits', 'F2', 12);
        foreach (array_slice((array) data_get($invoice, 'package.limits', []), 0, 12) as $limit) {
            $limit = (array) $limit;
            $add($this->nativeValue($limit, 'label').': '.$this->nativeValue($limit, 'value'), 'F1', 9, 12);
        }
        $space();

        $add('Selected Add-ons', 'F2', 12);
        $addons = (array) data_get($invoice, 'addons', []);
        if ($addons === []) {
            $add('No paid software add-ons were selected for this checkout.', 'F1', 10, 12);
        } else {
            foreach ($addons as $addon) {
                $addon = (array) $addon;
                $add(
                    $this->nativeValue($addon, 'title').' | Qty '.$this->nativeValue($addon, 'quantity').' | '.$this->nativeValue($addon, 'unit_amount_label').' | '.$this->nativeValue($addon, 'monthly_total_label').' | '.$this->nativeValue($addon, 'status'),
                    'F1',
                    10,
                    12
                );
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array{text: string, font: string, size: int, indent: int}>  $rows
     */
    private function nativePdfPageStream(array $rows, int $pageNumber, int $pageCount): string
    {
        $commands = [
            '0.06 0.42 1 rg',
            '36 800 523 2 re f',
            '0 0 0 rg',
        ];
        $y = 780;

        foreach ($rows as $row) {
            $text = (string) $row['text'];
            if ($text === '') {
                $y -= 10;

                continue;
            }

            $font = (string) $row['font'];
            $size = (int) $row['size'];
            $x = 36 + (int) $row['indent'];
            $commands[] = 'BT /'.$font.' '.$size.' Tf '.$x.' '.$y.' Td ('.$this->pdfEscape($text).') Tj ET';
            $y -= max(12, $size + 4);
        }

        $commands[] = 'BT /F1 8 Tf 36 30 Td (Generated by gyms.software billing. Page '.$pageNumber.' of '.$pageCount.') Tj ET';

        return implode("\n", $commands);
    }

    /**
     * @return array<int, string>
     */
    private function wrapNativePdfText(string $text, int $indent): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        if ($text === '') {
            return [''];
        }

        $width = max(48, 92 - (int) floor($indent / 6));
        $lines = explode("\n", wordwrap($text, $width, "\n", true));

        return array_values(array_filter($lines, fn (string $line): bool => $line !== ''));
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function nativeValue(array $source, string $key): string
    {
        $value = data_get($source, $key, '');
        if (is_bool($value)) {
            return $value ? 'yes' : '';
        }

        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    private function pdfEscape(string $text): string
    {
        return str_replace(
            ['\\', '(', ')', "\r", "\n"],
            ['\\\\', '\\(', '\\)', ' ', ' '],
            $text
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function resolvePackage(Gym $gym, array $settings): ?GymPackage
    {
        $packageIds = array_filter([
            (int) data_get($settings, 'onboarding.initial_payment.package_id', 0),
            (int) data_get($settings, 'onboarding.selected_package_id', 0),
            (int) ($gym->gym_package_id ?? 0),
        ]);

        foreach (array_unique($packageIds) as $packageId) {
            $package = GymPackage::query()->find($packageId);
            if ($package instanceof GymPackage) {
                return $package;
            }
        }

        try {
            $package = $gym->effectiveGymPackage();
            if ($package instanceof GymPackage) {
                return $package;
            }
        } catch (\Throwable) {
            // Fall through to the direct relation and stored checkout snapshot.
        }

        $package = $gym->relationLoaded('gymPackage') ? $gym->getRelation('gymPackage') : $gym->gymPackage;

        return $package instanceof GymPackage ? $package : null;
    }

    /**
     * The package line as it was sold at signup.
     *
     * The price, currency and period the signup checkout stored are what
     * Stripe bills when the trial ends: a yearly signup pays the annual price,
     * and a gym billed in euros pays the euro price. The package row only
     * holds today's monthly base price. It is used for signups made before
     * those were stored, and is then priced for the currency and period paid.
     *
     * @param  array<string, mixed>  $settings
     * @return array{name: string, code: string, description: string, currency: string, price: float, billing_period: string}
     */
    private function packageInvoiceDetails(?GymPackage $package, array $settings): array
    {
        $initialPayment = data_get($settings, 'onboarding.initial_payment', []);
        $snapshot = data_get($settings, 'onboarding.package_snapshot', []);
        $initialPayment = is_array($initialPayment) ? $initialPayment : [];
        $snapshot = is_array($snapshot) ? $snapshot : [];

        $billingPeriod = $this->normalizePeriod(
            data_get($initialPayment, 'package_billing_period')
                ?: data_get($initialPayment, 'billing_period')
                ?: ($package instanceof GymPackage ? $package->billing_period : null)
                ?: data_get($snapshot, 'billing_period')
        );
        $paidCurrency = strtoupper(trim((string) (data_get($initialPayment, 'package_currency') ?: data_get($initialPayment, 'currency', ''))));
        $storedPrice = data_get($initialPayment, 'package_price');

        if (is_numeric($storedPrice) && $paidCurrency !== '') {
            $price = (float) $storedPrice;
            $currency = $paidCurrency;
        } elseif ($package instanceof GymPackage) {
            $pricing = $package->priceForPeriod($paidCurrency !== '' ? $paidCurrency : null, $billingPeriod);
            if ($pricing === null) {
                // No annual price, so this signup cannot have been billed
                // yearly. Show the monthly price as monthly.
                $pricing = $package->priceFor($paidCurrency !== '' ? $paidCurrency : null);
                $billingPeriod = 'monthly';
            }
            $price = (float) $pricing['price'];
            $currency = (string) $pricing['currency'];
        } else {
            $price = (float) data_get($snapshot, 'price', 0);
            $currency = strtoupper(trim((string) (data_get($snapshot, 'currency') ?: $paidCurrency))) ?: 'GBP';
        }

        $name = $package instanceof GymPackage ? trim((string) $package->name) : '';
        $code = $package instanceof GymPackage ? trim((string) ($package->code ?? '')) : '';
        $description = $package instanceof GymPackage ? trim((string) ($package->description ?? '')) : '';

        return [
            'name' => $name !== '' ? $name : trim((string) (data_get($initialPayment, 'package_name') ?: data_get($snapshot, 'name', ''))),
            'code' => $code !== '' ? $code : trim((string) (data_get($initialPayment, 'package_code') ?: data_get($snapshot, 'code', ''))),
            'description' => $description !== '' ? $description : trim((string) (data_get($initialPayment, 'package_description') ?: data_get($snapshot, 'description', ''))),
            'currency' => strtoupper($currency),
            'price' => $price,
            'billing_period' => $billingPeriod,
        ];
    }

    private function normalizePeriod(mixed $period): string
    {
        $period = strtolower(trim((string) $period));

        if (in_array($period, ['yearly', 'annual', 'annually'], true)) {
            return 'yearly';
        }

        return $period !== '' ? $period : 'monthly';
    }

    private function periodLabel(string $billingPeriod): string
    {
        return $billingPeriod === 'yearly' ? 'Yearly' : 'Monthly';
    }

    /**
     * The recurring charge after the trial: a label, and the part of it in
     * the package's currency and period.
     *
     * A Stripe subscription has one currency and one period, so there is
     * normally one figure. An add-on priced in another currency, or only
     * monthly on a yearly signup (possible only once the catalogue has
     * changed), is shown beside it rather than added in. One total would be
     * a figure nobody is charged.
     *
     * @param  array<int, array<string, mixed>>  $addons
     * @return array{total: float, label: string}
     */
    private function recurringTotal(float $packageAmount, string $packageCurrency, string $billingPeriod, array $addons): array
    {
        $packageCurrency = strtoupper($packageCurrency);
        $mainKey = $packageCurrency.'|'.$billingPeriod;
        $totals = [$mainKey => round($packageAmount, 2)];

        foreach ($addons as $addon) {
            $currency = strtoupper((string) ($addon['currency'] ?? $packageCurrency));
            $period = (string) ($addon['period'] ?? $billingPeriod);
            $key = $currency.'|'.$period;
            $totals[$key] = round(($totals[$key] ?? 0) + (float) ($addon['monthly_total'] ?? 0), 2);
        }

        $labels = [];
        foreach ($totals as $key => $total) {
            [$currency, $period] = explode('|', $key, 2);
            $labels[] = $this->moneyLabel($total, $currency)
                .($period === $billingPeriod ? '' : ($period === 'yearly' ? ' a year' : ' a month'));
        }

        return [
            'total' => (float) $totals[$mainKey],
            'label' => implode(' + ', $labels),
        ];
    }

    /**
     * The add-ons bought at signup.
     *
     * This invoice is for a payment already made, so it lists what the paid
     * checkout chose, priced for the signup's currency and period. Reading
     * today's active add-ons changed an old invoice every time the owner
     * added or removed one. Only a signup that never stored its choice falls
     * back to the active add-ons.
     *
     * @param  array<string, mixed>  $settings
     * @return array<int, array<string, mixed>>
     */
    private function addonRows(Gym $gym, array $settings, string $currency, string $billingPeriod = 'monthly'): array
    {
        $storedAddons = $this->storedSelectedAddons($settings);
        if ($storedAddons !== null) {
            $gymAddons = $this->gymAddonsByKey($gym);
            $gymPeriod = $this->gymBillingPeriod($settings);

            return collect($storedAddons)
                ->map(fn (array $addon): ?array => $this->signupAddonRow(
                    (string) $addon['key'],
                    (int) $addon['quantity'],
                    $currency,
                    $billingPeriod,
                    $gymAddons->get((string) $addon['key']),
                    $gymPeriod,
                ))
                ->filter()
                ->values()
                ->all();
        }

        return $this->activeAddonRows($gym, $currency);
    }

    /**
     * One add-on chosen at signup.
     *
     * Priced from the gym's own add-on row when it has a price: that is the
     * amount and currency Stripe bills, set when the add-on was switched on.
     * The catalogue can have changed since, and it falls back to its base
     * price in dollars when it has no price in the gym's currency, which is
     * an amount Stripe could never have charged. The catalogue is only used
     * when the gym has no price for the add-on, or its row is priced for a
     * different period because the gym changed period after signup.
     *
     * @return array<string, mixed>|null
     */
    private function signupAddonRow(
        string $key,
        int $quantity,
        string $currency,
        string $billingPeriod,
        ?GymPackageAddon $gymAddon = null,
        string $gymPeriod = 'monthly',
    ): ?array {
        $definition = $this->addonDefinition($key);
        if ($definition === null) {
            return null;
        }

        $period = $billingPeriod === 'yearly' ? 'yearly' : 'monthly';

        if ($gymAddon instanceof GymPackageAddon && (int) $gymAddon->unit_amount_pence > 0 && $gymPeriod === $period) {
            $unitMinor = (int) $gymAddon->unit_amount_pence;
            $rowCurrency = strtoupper(trim((string) $gymAddon->currency)) ?: strtoupper($currency);
        } else {
            $price = $this->packageAddonConfig->priceFor($key, $currency, $period);
            if ($price === null && $period === 'yearly') {
                $price = $this->packageAddonConfig->priceFor($key, $currency);
                $period = 'monthly';
            }

            // Use the currency the price is in, not the one asked for: the
            // catalogue falls back to its base price when a currency is missing.
            $unitMinor = (int) ($price['unit_amount_minor'] ?? 0);
            $rowCurrency = strtoupper((string) ($price['currency'] ?? $currency));
        }

        $unitAmount = round($unitMinor / 100, 2);
        $quantity = max(1, $quantity);
        $total = round($unitAmount * $quantity, 2);
        $suffix = $period === 'yearly'
            ? str_replace('/month', '/year', $definition['suffix'])
            : $definition['suffix'];

        return [
            'key' => $key,
            'title' => $definition['title'],
            'description' => $definition['description'],
            'quantity' => $quantity,
            'currency' => $rowCurrency,
            'period' => $period,
            'unit_amount' => $unitAmount,
            'unit_amount_label' => $this->moneyLabel($unitAmount, $rowCurrency).$suffix,
            'monthly_total' => $total,
            'monthly_total_label' => $this->moneyLabel($total, $rowCurrency),
            'status' => 'Selected at signup',
        ];
    }

    /**
     * The gym's own add-on rows, active or not, keyed by add-on.
     *
     * @return \Illuminate\Support\Collection<string, GymPackageAddon>
     */
    private function gymAddonsByKey(Gym $gym): \Illuminate\Support\Collection
    {
        try {
            if (! GymPackageAddon::storageReady()) {
                return collect();
            }

            return GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->get()
                ->keyBy(fn (GymPackageAddon $addon): string => (string) $addon->key);
        } catch (\Throwable) {
            return collect();
        }
    }

    /**
     * The period the gym is billed on now, which the prices on its add-on
     * rows are for (PackageAddonBillingService). Written at checkout and on
     * every period switch.
     *
     * @param  array<string, mixed>  $settings
     */
    private function gymBillingPeriod(array $settings): string
    {
        $period = strtolower(trim((string) data_get($settings, 'billing.billing_period', '')));
        if ($period === '') {
            $period = strtolower(trim((string) data_get($settings, 'onboarding.initial_payment.billing_period', '')));
        }

        return $this->normalizePeriod($period) === 'yearly' ? 'yearly' : 'monthly';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function activeAddonRows(Gym $gym, string $fallbackCurrency): array
    {
        $activeAddons = collect();

        try {
            if (GymPackageAddon::storageReady()) {
                $activeAddons = GymPackageAddon::query()
                    ->where('gym_id', $gym->id)
                    ->where('status', 'active')
                    ->where('quantity', '>', 0)
                    ->get()
                    ->keyBy('key');
            }
        } catch (\Throwable) {
            $activeAddons = collect();
        }

        return $activeAddons
            ->values()
            ->map(function (GymPackageAddon $addon) use ($fallbackCurrency): ?array {
                $key = (string) $addon->key;
                $definition = $this->addonDefinition($key);
                if ($definition === null) {
                    return null;
                }

                $quantity = max(1, (int) $addon->quantity);
                // Resolve the currency before the amount: the catalogue base
                // is USD, so a currencyless lookup would pair a USD amount
                // with the invoice's currency label.
                $currency = strtoupper((string) ($addon->currency ?: $fallbackCurrency));
                $unitAmountPence = (int) $addon->unit_amount_pence > 0
                    ? (int) $addon->unit_amount_pence
                    : $this->packageAddonConfig->unitAmountPence($key, $currency);
                $unitAmount = round($unitAmountPence / 100, 2);
                $monthlyTotal = round($unitAmount * $quantity, 2);

                return [
                    'key' => $key,
                    'title' => $definition['title'],
                    'description' => $definition['description'],
                    'quantity' => $quantity,
                    'currency' => $currency,
                    'unit_amount' => $unitAmount,
                    'unit_amount_label' => $this->moneyLabel($unitAmount, $currency).$definition['suffix'],
                    'monthly_total' => $monthlyTotal,
                    'monthly_total_label' => $this->moneyLabel($monthlyTotal, $currency),
                    'status' => 'Active',
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $addons
     * @return array<int, array<string, mixed>>
     */
    private function recurringRows(string $packageName, float $packageMonthlyAmount, string $currency, array $addons): array
    {
        $rows = [
            [
                'description' => $packageName.' package subscription',
                'details' => 'Starts after the launch trial.',
                'quantity' => 1,
                'unit_amount_label' => $this->moneyLabel($packageMonthlyAmount, $currency),
                'monthly_total' => $packageMonthlyAmount,
                'monthly_total_label' => $this->moneyLabel($packageMonthlyAmount, $currency),
            ],
        ];

        foreach ($addons as $addon) {
            $rows[] = [
                'description' => (string) ($addon['title'] ?? 'Software add-on'),
                'details' => 'Starts after the launch trial.',
                'quantity' => (int) ($addon['quantity'] ?? 1),
                'unit_amount_label' => (string) ($addon['unit_amount_label'] ?? ''),
                'monthly_total' => (float) ($addon['monthly_total'] ?? 0),
                'monthly_total_label' => (string) ($addon['monthly_total_label'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * The add-ons the signup chose, or null when the signup never stored its
     * choice. The paid checkout's own list comes first; an empty list means
     * the owner chose none.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, array{key: string, quantity: int}>|null
     */
    private function storedSelectedAddons(array $settings): ?array
    {
        $stored = data_get($settings, 'onboarding.initial_payment.selected_addons');
        if (! is_array($stored)) {
            $stored = data_get($settings, 'onboarding.selected_addons');
        }

        if (! is_array($stored)) {
            return null;
        }

        $selected = [];
        foreach ($stored as $addon) {
            $key = is_array($addon) ? trim((string) ($addon['key'] ?? '')) : trim((string) $addon);
            if ($this->addonDefinition($key) === null) {
                continue;
            }

            $quantity = is_array($addon) ? (int) ($addon['quantity'] ?? 1) : 1;
            $selected[$key] = [
                'key' => $key,
                'quantity' => $key === PackageAddonConfigService::EXTRA_KIOSK
                    ? max(1, min(999, $quantity))
                    : 1,
            ];
        }

        return $selected;
    }

    /**
     * @return array{title: string, description: string, suffix: string}|null
     */
    private function addonDefinition(string $key): ?array
    {
        return match ($key) {
            PackageAddonConfigService::EXTRA_KIOSK => [
                'title' => 'Extra Kiosks',
                'description' => 'Additional kiosk terminal licences for the selected gym package.',
                'suffix' => '/month/kiosk',
            ],
            PackageAddonConfigService::POS => [
                'title' => 'POS Terminal',
                'description' => 'Point-of-sale terminal access for reception and cashier workflows.',
                'suffix' => '/month',
            ],
            PackageAddonConfigService::QR_ACCESS => [
                'title' => 'QR Access',
                'description' => 'Member check-in using QR codes.',
                'suffix' => '/month',
            ],
            PackageAddonConfigService::FINGERPRINT_ACCESS => [
                'title' => 'Fingerprint Access',
                'description' => 'Fingerprint check-in for supported terminals.',
                'suffix' => '/month',
            ],
            PackageAddonConfigService::RFID_ACCESS => [
                'title' => 'RFID Access',
                'description' => 'RFID card or fob check-in.',
                'suffix' => '/month',
            ],
            PackageAddonConfigService::BRANDED_APP => [
                'title' => 'Branded Android + iOS App',
                'description' => 'A gym-branded mobile app across Android and iOS.',
                'suffix' => '/month',
            ],
            default => null,
        };
    }

    /**
     * @return array<int, array{label: string, enabled: bool}>
     */
    private function featureRows(GymPackage $package): array
    {
        $rows = [];
        foreach ($this->featureLabels() as $key => $label) {
            $rows[] = [
                'label' => $label,
                'enabled' => $this->featureEnabled($package, $key),
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function limitRows(GymPackage $package, array $addons): array
    {
        $rows = [];
        foreach ($this->coreLimitLabels() as $key => $label) {
            $value = $package->limit($key);
            $rows[] = [
                'label' => $label,
                'value' => $this->formatLimitValue($value),
            ];
        }

        $includedKioskLimit = $this->packageAddonConfig->packageIncludedNonPosKioskLimit($package);
        $extraKioskQuantity = $this->addonQuantity($addons, PackageAddonConfigService::EXTRA_KIOSK);
        $rows[] = [
            'label' => 'Shared kiosk limit',
            'value' => $this->formatLimitValue($includedKioskLimit === null ? null : $includedKioskLimit + $extraKioskQuantity),
        ];

        $posLimit = $this->effectivePosTerminalLimit($package, $addons);
        if ($posLimit !== 0) {
            $rows[] = [
                'label' => 'POS terminal licences',
                'value' => $this->formatLimitValue($posLimit),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $addons
     */
    private function addonQuantity(array $addons, string $key): int
    {
        foreach ($addons as $addon) {
            if ((string) ($addon['key'] ?? '') !== $key) {
                continue;
            }

            return max(0, (int) ($addon['quantity'] ?? 0));
        }

        return 0;
    }

    /**
     * @param  array<int, array<string, mixed>>  $addons
     */
    private function effectivePosTerminalLimit(GymPackage $package, array $addons): ?int
    {
        $includedLimit = $package->limit('kiosk_pos_licenses');
        if ($this->packageAddonConfig->packageIncludesPos($package) && $includedLimit === null) {
            return null;
        }

        return max(0, (int) ($includedLimit ?? 0)) + $this->addonQuantity($addons, PackageAddonConfigService::POS);
    }

    private function formatLimitValue(?int $value): string
    {
        return $value === null ? 'Unlimited' : number_format(max(0, $value));
    }

    private function featureEnabled(GymPackage $package, string $featureKey): bool
    {
        $features = is_array($package->features ?? null) ? $package->features : [];
        $isEnabled = (bool) data_get($features, $featureKey, false);

        return match ($featureKey) {
            'kiosk_signin_register_enabled' => $isEnabled && (($package->limit('kiosk_signin_register_licenses') ?? 0) > 0),
            'kiosk_signin_register_plus_enabled' => $isEnabled && (bool) data_get($features, 'kiosk_signin_register_enabled', false),
            'kiosk_signout_enabled' => $isEnabled && (($package->limit('kiosk_signout_licenses') ?? 0) > 0),
            'kiosk_signout_plus_enabled' => $isEnabled && (bool) data_get($features, 'kiosk_signout_enabled', false),
            'kiosk_register_enabled' => $isEnabled && (($package->limit('kiosk_register_licenses') ?? 0) > 0),
            'kiosk_register_plus_enabled' => $isEnabled && (bool) data_get($features, 'kiosk_register_enabled', false),
            'kiosk_pos_enabled' => $isEnabled && (($package->limit('kiosk_pos_licenses') ?? 0) > 0),
            default => $isEnabled,
        };
    }

    /**
     * @return array<string, string>
     */
    private function featureLabels(): array
    {
        return [
            'classes_enabled' => 'Classes & scheduling',
            'kiosk_pos_enabled' => 'POS terminals',
            'reports_enabled' => 'Reports',
            'reach_enabled' => 'Reach campaigns & automations',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function coreLimitLabels(): array
    {
        return [
            'max_members' => 'Max Members',
            'monthly_email_limit' => 'Email Sends / Month',
            'max_classes' => 'Classes',
            'max_trainers' => 'Trainers',
            'max_gyms' => 'Max Gyms (network)',
        ];
    }

    private function customerAddress(Gym $gym): string
    {
        return collect([
            $gym->address_line_1,
            $gym->address_line_2,
            $gym->city,
            $gym->county,
            $gym->postcode,
            $gym->country,
        ])
            ->map(fn (mixed $line): string => trim((string) $line))
            ->filter()
            ->implode(', ');
    }

    private function timestamp(mixed $value, string $timezone): Carbon
    {
        try {
            return is_string($value) && trim($value) !== ''
                ? Carbon::parse($value)->timezone($timezone)
                : now()->copy()->timezone($timezone);
        } catch (\Throwable) {
            return now()->copy()->timezone($timezone);
        }
    }

    private function brandSetting(string $key, string $default): string
    {
        try {
            $value = trim((string) \App\Models\Setting::get($key, $default));
        } catch (\Throwable) {
            $value = '';
        }

        return $value !== '' ? $value : $default;
    }

    private function invoiceTimezone(Gym $gym): string
    {
        $timezone = trim((string) ($gym->timezone ?: config('app.timezone', 'UTC')));

        return in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC';
    }

    private function dateTimeLabel(Carbon $date): string
    {
        return $date->format('F j, Y g:i A T');
    }

    private function moneyLabel(float $amount, string $currency): string
    {
        return strtoupper($currency).' '.number_format($amount, 2);
    }

    private function logoDataUri(): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $path = public_path('images/logo-black.png');
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($contents);
    }

    private function filename(Gym $gym, string $invoiceNumber): string
    {
        $slug = Str::slug((string) ($gym->slug ?: $gym->name ?: 'gym'));

        return Str::lower($slug.'-'.$invoiceNumber.'.pdf');
    }
}
