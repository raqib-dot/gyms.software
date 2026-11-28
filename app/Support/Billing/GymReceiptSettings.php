<?php

namespace App\Support\Billing;

use App\Models\Gym;
use App\Services\PosSettingsPayload;
use App\Support\Settings\GymBillingOptions;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * What a gym's member receipts say about the gym, read from its settings.
 *
 * The tax and numbering values are saved under Settings > Payments
 * (payments.tax and payments.billing). The gym's address, phone and VAT
 * number are the ones it gave under POS > Receipts, so a receipt from the
 * member portal and a receipt from the till name the gym the same way. The
 * VAT number can also be set under Settings > Payments, for a gym without
 * the till add-on, and is stored in the same place.
 */
class GymReceiptSettings
{
    public static function automaticReceipts(Gym $gym): bool
    {
        return self::bool($gym, 'payments.billing.automatic_receipts', GymBillingOptions::defaults()['billing']['automatic_receipts']);
    }

    public static function attachPdf(Gym $gym): bool
    {
        return self::bool($gym, 'payments.tax.pdf_receipts', GymBillingOptions::defaults()['tax']['pdf_receipts']);
    }

    public static function taxPercentage(Gym $gym): float
    {
        $value = data_get($gym->settings, 'payments.tax.percentage', GymBillingOptions::defaults()['tax']['percentage']);

        return is_numeric($value) ? max(0.0, min(100.0, round((float) $value, 2))) : 0.0;
    }

    public static function taxLabel(Gym $gym): string
    {
        $label = trim((string) data_get($gym->settings, 'payments.tax.label', ''));

        return $label !== '' ? $label : (string) GymBillingOptions::defaults()['tax']['label'];
    }

    public static function receiptPrefix(Gym $gym): string
    {
        $prefix = strtoupper(trim((string) data_get($gym->settings, 'payments.tax.receipt_prefix', '')));
        $prefix = preg_replace('/[^A-Z0-9-]/', '', $prefix) ?? '';

        return $prefix !== '' ? $prefix : (string) GymBillingOptions::defaults()['tax']['receipt_prefix'];
    }

    /**
     * The number the owner asked the next receipt to have. The sequence in
     * ReceiptNumberService never goes below the last number it gave out, so
     * setting this lower cannot hand out a number twice.
     */
    public static function nextReceiptNumber(Gym $gym): int
    {
        return max(1, (int) data_get($gym->settings, 'payments.tax.next_receipt_number', GymBillingOptions::defaults()['tax']['next_receipt_number']));
    }

    /**
     * The gym's VAT or tax registration number. Empty when the gym has not
     * given one. It is set under Settings > Payments (Tax and receipts), or
     * under POS > Receipts for a gym with the till; both edit this one value.
     */
    public static function taxNumber(Gym $gym): string
    {
        return trim((string) data_get($gym->settings, 'pos.receipt.vat_number', ''));
    }

    /**
     * Whether the owner turned on "Show tax on member receipts". It is off
     * until they do: the 20% rate is only a default, and a gym outside the
     * UK, or one that is not VAT registered, must not be shown charging it.
     */
    public static function showTaxOnReceipts(Gym $gym): bool
    {
        return self::bool($gym, 'payments.tax.show_on_receipts', GymBillingOptions::defaults()['tax']['show_on_receipts']);
    }

    /**
     * When the owner last turned on "Show tax on member receipts", saved by
     * BillingPaymentsController. Null when it is off, or when it was turned
     * on some other way and no time was saved.
     */
    public static function showTaxOnReceiptsSince(Gym $gym): ?Carbon
    {
        $value = trim((string) data_get($gym->settings, 'payments.tax.show_on_receipts_since', ''));
        if ($value === '' || ! self::showTaxOnReceipts($gym)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether the receipt of a payment made at $paidAt may show tax and the
     * gym's tax number. The switch must be on, the gym must have given its
     * number, and the payment must have been made after the switch was
     * turned on: a gym turns it on once it is registered for VAT, and a
     * payment from before then had no VAT in it.
     *
     * Only asked when a receipt is issued (ReceiptNumberService). The answer
     * is stored on the payment, so changing these settings later never
     * rewrites a receipt a member already has.
     */
    public static function showsTaxFor(Gym $gym, ?CarbonInterface $paidAt): bool
    {
        if (! self::showTaxOnReceipts($gym) || self::taxNumber($gym) === '') {
            return false;
        }

        $since = self::showTaxOnReceiptsSince($gym);

        return $since === null || ($paidAt instanceof CarbonInterface && $paidAt->gte($since));
    }

    /**
     * The tax number printed on the receipt of a payment made at $paidAt.
     * Empty for a payment made before "Show tax on member receipts" was
     * turned on, for the same reason as showsTaxFor(). A gym that prints its
     * number without a tax line (the switch is off) prints it on every
     * receipt issued while the number is set.
     */
    public static function taxNumberFor(Gym $gym, ?CarbonInterface $paidAt): string
    {
        $number = self::taxNumber($gym);
        if ($number === '' || ! self::showTaxOnReceipts($gym)) {
            return $number;
        }

        return self::showsTaxFor($gym, $paidAt) ? $number : '';
    }

    /**
     * The address printed on receipts: the one set under POS > Receipts, or
     * the gym's own address lines. The gyms table has no single address
     * column, so reading $gym->address always came back empty.
     */
    public static function address(Gym $gym): string
    {
        $address = trim((string) data_get($gym->settings, 'pos.receipt.company_address', ''));

        return $address !== '' ? $address : PosSettingsPayload::gymAddressLine($gym);
    }

    public static function phone(Gym $gym): string
    {
        $phone = trim((string) data_get($gym->settings, 'pos.receipt.company_telephone', ''));

        return $phone !== '' ? $phone : trim((string) ($gym->phone ?? ''));
    }

    public static function pricesIncludeTax(Gym $gym): bool
    {
        return self::bool($gym, 'payments.tax.inclusive_pricing', GymBillingOptions::defaults()['tax']['inclusive_pricing']);
    }

    /**
     * The tax inside an amount a member paid, or null when the receipt should
     * not show a tax line.
     *
     * Plan prices are charged as they are set; nothing adds tax on top. So
     * there is tax in a payment only when the gym says its prices include
     * it. It is only shown once the owner has turned on "Show tax on member
     * receipts" and given the gym's tax number: most small gyms are not VAT
     * registered, the rate defaults to 20% whatever country the gym is in,
     * and a receipt must not claim tax the gym does not charge.
     *
     * @return array{label: string, percentage: float, amount: float}|null
     */
    public static function includedTax(Gym $gym, float $amountPaid): ?array
    {
        if (! self::showTaxOnReceipts($gym) || self::taxNumber($gym) === '' || ! self::pricesIncludeTax($gym)) {
            return null;
        }

        $percentage = self::taxPercentage($gym);
        if ($percentage <= 0 || $amountPaid <= 0) {
            return null;
        }

        return [
            'label' => self::taxLabel($gym),
            'percentage' => $percentage,
            'amount' => round($amountPaid * $percentage / (100 + $percentage), 2),
        ];
    }

    private static function bool(Gym $gym, string $key, bool $default): bool
    {
        $value = data_get($gym->settings, $key, $default);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
