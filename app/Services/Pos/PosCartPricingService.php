<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Exceptions\TransactionException;
use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\Product;
use App\Models\User;

/**
 * What a cart costs.
 *
 * The till shows its own running total while the cashier works, but it never
 * decides the price: this class reloads every product from the database and
 * ignores whatever the browser said a thing costs. A membership line is priced
 * from its plan the same way. Only a one-off charge a cashier typed in, with
 * nothing behind it at all, takes its price from the request.
 *
 * MONEY IS WORKED OUT IN WHOLE PENCE, in App\Services\Pos\PosMoney. Pounds only
 * reappear at the end, on the way into the decimal(10,2) columns. That is what
 * makes the figures exact rather than merely close: three GBP 34.99 tubs come
 * to GBP 104.97, every time, at any quantity.
 *
 * Each line is worked out in its OWN money, which the product decides:
 *
 *   - priced tax-inclusive → the native amount is the GROSS. Quantity times
 *     the shelf price, discounts off that, then the VAT is dug out of what is
 *     left. Nothing is rounded before the multiply, so a quantity can never
 *     multiply a rounding error.
 *   - priced tax-exclusive → the native amount is the NET. Quantity times the
 *     net price, discounts off that, then the tax goes on top.
 *
 * Discounts always come off the native amount, before the tax is derived, so
 * the till and the receipt take the discount off the same number.
 *
 * Order matters and is fixed:
 *   1. per-line discount, amount beats percent, never more than the line
 *   2. whole-cart discount, shared across the lines in proportion to what is
 *      left of each, with the last line taking the rounding remainder so the
 *      lines always add back up to the header
 *   3. tax on what is left
 *
 * resources/js/pos-register/store/slices/cart.slice.js does the same
 * arithmetic on the device, so the cashier's running total and this one agree
 * to the penny. They have to: a cart the server prices differently is a sale
 * the till cannot make.
 */
class PosCartPricingService
{
    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $options  customer, discount{type,value}, tip_amount, allow_negative_stock
     * @return array{currency: string, lines: array<int, array<string, mixed>>, totals: array<string, float>}
     */
    public function price(Gym $gym, array $items, array $options = []): array
    {
        // A line with nothing on it is not a sale. The register drops a line
        // the moment its quantity reaches zero and its running total skips it,
        // so a replayed or hand-built payload has to be treated the same way
        // here or the two sides ring up different money.
        $items = array_values(array_filter(
            $items,
            static fn ($item): bool => is_array($item) && (int) ($item['quantity'] ?? 1) >= 1
        ));

        if ($items === []) {
            throw new \RuntimeException('Add something to the sale first.');
        }

        $customer = $options['customer'] ?? null;
        $customer = $customer instanceof User ? $customer : null;
        $allowNegativeStock = (bool) ($options['allow_negative_stock'] ?? false);

        $products = $this->loadProducts($gym, $items);
        $plans = $this->loadPlans($gym, $items);
        $lines = [];

        if (! $allowNegativeStock) {
            $this->assertEnoughStock($items, $products);
        }

        foreach ($items as $item) {
            $lines[] = $this->buildLine($item, $products, $plans, $customer);
        }

        $lines = $this->applyCartDiscount($lines, $options['discount'] ?? null);

        $lineDiscountMinor = 0;
        $cartDiscountMinor = 0;
        $taxMinor = 0;
        $totalMinor = 0;

        foreach ($lines as $index => $line) {
            // What is left of the line's own money once both discounts are off.
            $nativeMinor = max(0, $line['native_minor'] - $line['discount_minor']);
            $rate = (float) $line['tax_rate'];

            if ($line['price_includes_tax']) {
                $lineTaxMinor = PosMoney::taxFromGross($nativeMinor, $rate);
                $lineTotalMinor = $nativeMinor;
            } else {
                $lineTaxMinor = PosMoney::taxOnNet($nativeMinor, $rate);
                $lineTotalMinor = $nativeMinor + $lineTaxMinor;
            }

            $lines[$index]['tax_amount'] = PosMoney::toMajor($lineTaxMinor);
            $lines[$index]['line_total'] = PosMoney::toMajor($lineTotalMinor);

            $lineDiscountMinor += $line['line_discount_minor'];
            $cartDiscountMinor += $line['cart_discount_minor'];
            $taxMinor += $lineTaxMinor;
            $totalMinor += $lineTotalMinor;

            // The pence are done with; drop them rather than ship them.
            unset(
                $lines[$index]['native_minor'],
                $lines[$index]['discount_minor'],
                $lines[$index]['line_discount_minor'],
                $lines[$index]['cart_discount_minor'],
            );
        }

        $discountMinor = $lineDiscountMinor + $cartDiscountMinor;

        // THE ONE DEFINITION OF SUBTOTAL, used by the register, this service
        // and both receipts:
        //
        //     subtotal = total + every discount - every tax
        //
        // so the rows a person reads always close:
        //
        //     subtotal - discount_total + tax_total = total
        //
        // On an undiscounted sale that is exactly the net value of the goods.
        // Discounted, it is the net value with the discounts added back at the
        // money they were taken off — gross on a tax-inclusive line, net on a
        // tax-exclusive one — which is the only figure the identity holds for
        // when a cart mixes the two. It is a figure to reconcile with, not a
        // base to charge a percentage on: a percentage tip is taken on the
        // total, which is what the customer actually pays.
        $subtotalMinor = $totalMinor + $discountMinor - $taxMinor;
        $tipMinor = max(0, PosMoney::toMinor($options['tip_amount'] ?? 0));

        $totals = [
            'subtotal' => PosMoney::toMajor($subtotalMinor),
            'line_discount_total' => PosMoney::toMajor($lineDiscountMinor),
            'cart_discount' => PosMoney::toMajor($cartDiscountMinor),
            'discount_total' => PosMoney::toMajor($discountMinor),
            'tax_total' => PosMoney::toMajor($taxMinor),
            'total' => PosMoney::toMajor($totalMinor),
            'tip_amount' => PosMoney::toMajor($tipMinor),
            'grand_total' => PosMoney::toMajor($totalMinor + $tipMinor),
        ];

        return [
            'currency' => strtoupper(trim((string) ($gym->currency ?: 'GBP'))),
            'lines' => $lines,
            'totals' => $totals,
        ];
    }

    /**
     * Every product in the cart, read once, constrained to this gym.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, Product>
     */
    private function loadProducts(Gym $gym, array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            $id = (int) ($item['product_id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        if ($ids === []) {
            return [];
        }

        // Explicit gym_id, never the ambient tenant scope: a software admin has
        // no tenant bound, so the scope would apply nothing and a product id
        // from another gym would resolve.
        return Product::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->whereIn('id', array_values($ids))
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * Every membership plan in the cart, read once, constrained to this gym.
     *
     * Only for lines with no product behind them: a product line is priced
     * from the product, whatever else it carries.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, MembershipPlan>
     */
    private function loadPlans(Gym $gym, array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if ((int) ($item['product_id'] ?? 0) > 0) {
                continue;
            }

            $id = (int) ($item['membership_plan_id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        if ($ids === []) {
            return [];
        }

        // Explicit gym_id for the same reason as loadProducts(). Not limited
        // to plans on sale: a member renewing a plan that has since come off
        // sale still renews it, and ringUp() reads the plan the same way.
        return MembershipPlan::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->whereIn('id', array_values($ids))
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * Refuse a cart that wants more of a product than the shelf holds.
     *
     * Counted across the whole cart, not line by line: the register opens a
     * second line for a product when the first has its own discount, and two
     * lines of one each passed a shelf with one left. The stock move then
     * refused the sale with a message that never mentioned stock.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, Product>  $products
     */
    private function assertEnoughStock(array $items, array $products): void
    {
        $wanted = [];
        foreach ($items as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            if ($productId > 0 && isset($products[$productId])) {
                // The same quantity buildLine() prices.
                $wanted[$productId] = ($wanted[$productId] ?? 0) + max(1, (int) ($item['quantity'] ?? 1));
            }
        }

        foreach ($wanted as $productId => $quantity) {
            $product = $products[$productId];
            if (! $product->hasStock($quantity)) {
                throw TransactionException::insufficientStock((string) $product->name);
            }
        }
    }

    /**
     * One line, in its own money.
     *
     * `unit_price` is the price a receipt has to show — the shelf price for a
     * product priced tax-inclusive, the net price for one priced net — and
     * `native_minor` is that price times the quantity, exactly, in pence.
     *
     * @param  array<int, Product>  $products
     * @param  array<int, MembershipPlan>  $plans
     * @return array<string, mixed>
     */
    private function buildLine(array $item, array $products, array $plans, ?User $customer): array
    {
        $quantity = max(1, (int) ($item['quantity'] ?? 1));
        $productId = (int) ($item['product_id'] ?? 0);

        if ($productId > 0) {
            $product = $products[$productId] ?? null;
            if (! $product instanceof Product) {
                throw new \RuntimeException('One of the items is no longer on sale. Remove it and try again.');
            }

            $taxRate = round((float) $product->tax_rate, 2);
            $includesTax = (bool) $product->price_includes_tax;

            $listUnitMinor = PosMoney::toMinor((float) $product->price);
            $chargedUnitMinor = $customer
                ? PosMoney::toMinor((float) $product->getPriceForUser($customer))
                : $listUnitMinor;

            $nativeMinor = $listUnitMinor * $quantity;

            // A member price is recorded as a discount off the list price, so
            // the receipt shows the member what they saved.
            $memberSavingMinor = max(0, ($listUnitMinor - $chargedUnitMinor) * $quantity);

            $line = [
                'product_id' => $product->id,
                'membership_plan_id' => null,
                'class_booking_id' => null,
                'name' => (string) $product->name,
                'sku' => $product->sku ? (string) $product->sku : null,
                'description' => $product->description ? (string) $product->description : null,
                'item_type' => 'product',
                'quantity' => $quantity,
                'unit_price' => PosMoney::toMajor($listUnitMinor),
                'tax_rate' => $taxRate,
                'price_includes_tax' => $includesTax,
                'notes' => isset($item['notes']) ? (string) $item['notes'] : null,
                'native_minor' => $nativeMinor,
                'member_discount' => PosMoney::toMajor($memberSavingMinor),
                'member_discount_minor' => $memberSavingMinor,
            ];
        } else {
            // A typed-in charge — a membership, a one-off fee, a line recalled
            // from the kiosk — has no product row to ask, so the line itself
            // says whether the price already has the tax inside it. Nothing
            // said means a net price, which is how these have always arrived.
            $unitMinor = PosMoney::toMinor($item['unit_price'] ?? 0);
            $planId = (int) ($item['membership_plan_id'] ?? 0);

            // A membership costs what its plan costs, not what the request
            // says: otherwise anyone who can post to the till could sell a
            // year's membership for a penny. Money off a membership is a
            // cashier discount like any other, and the till only lets that
            // through for someone allowed to give one.
            if ($planId > 0) {
                $plan = $plans[$planId] ?? null;
                if (! $plan instanceof MembershipPlan) {
                    throw new \RuntimeException('That membership is no longer on sale. Remove it and try again.');
                }

                $unitMinor = PosMoney::toMinor((float) $plan->price);
            }

            $customIncludesTax = filter_var(
                $item['price_includes_tax'] ?? false,
                FILTER_VALIDATE_BOOL
            );
            $line = [
                'product_id' => null,
                'membership_plan_id' => $planId > 0 ? $planId : null,
                'class_booking_id' => isset($item['class_booking_id']) && $item['class_booking_id']
                    ? (int) $item['class_booking_id']
                    : null,
                'name' => trim((string) ($item['name'] ?? 'Item')) ?: 'Item',
                'sku' => null,
                'description' => isset($item['description']) ? (string) $item['description'] : null,
                'item_type' => (string) ($item['item_type'] ?? 'custom'),
                'quantity' => $quantity,
                'unit_price' => PosMoney::toMajor($unitMinor),
                // A membership carries no tax (PosSnapshotService::membershipPlans),
                // so the plan price stands whole whatever tax the request sends;
                // otherwise a posted 20% "included" rate would split it.
                'tax_rate' => $planId > 0 ? 0.0 : round((float) ($item['tax_rate'] ?? 0), 2),
                'price_includes_tax' => $planId > 0 ? false : $customIncludesTax,
                'notes' => isset($item['notes']) ? (string) $item['notes'] : null,
                'native_minor' => $unitMinor * $quantity,
                'member_discount' => 0.0,
                'member_discount_minor' => 0,
            ];
        }

        $cashierDiscountMinor = $this->lineDiscount(
            $item,
            $line['native_minor'] - $line['member_discount_minor']
        );
        $lineDiscountMinor = min($line['native_minor'], $line['member_discount_minor'] + $cashierDiscountMinor);

        $line['line_discount_minor'] = $lineDiscountMinor;
        $line['cart_discount_minor'] = 0;
        $line['discount_minor'] = $lineDiscountMinor;
        $line['line_discount'] = PosMoney::toMajor($lineDiscountMinor);
        $line['cart_discount'] = 0.0;
        $line['discount_amount'] = PosMoney::toMajor($lineDiscountMinor);
        $line['tax_amount'] = 0.0;
        $line['line_total'] = 0.0;

        unset($line['member_discount_minor']);

        return $line;
    }

    /**
     * A discount the cashier typed on one line, in pence.
     *
     * An amount beats a percentage — if both arrive, the amount is what the
     * cashier last touched. Both are stripped to digits first, so a minus sign
     * cannot turn a discount into a surcharge, and neither can take more off
     * the line than the line is worth.
     */
    private function lineDiscount(array $item, int $remainingMinor): int
    {
        $remainingMinor = max(0, $remainingMinor);

        $amount = $this->positiveNumber($item['discount_amount'] ?? null);
        if ($amount > 0) {
            return min(PosMoney::toMinor($amount), $remainingMinor);
        }

        $percent = min(100.0, $this->positiveNumber($item['discount_percent'] ?? null));
        if ($percent > 0) {
            return min(PosMoney::percentOf($remainingMinor, $percent), $remainingMinor);
        }

        return 0;
    }

    /**
     * Share a whole-cart discount across the lines.
     *
     * Each line takes its share of what is left of it after its own discount,
     * shared out by PosMoney::allocate, which never gives a line more than it
     * can absorb and hands the leftovers to the lines that still have room. So
     * the per-line figures add back up to the header exactly — otherwise
     * transactions.discount_amount stops matching
     * SUM(transaction_items.discount_amount) and the sale never reconciles.
     *
     * A discount bigger than the whole cart is capped at the cart, and what is
     * reported is what actually came off the bill rather than what the cashier
     * typed.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function applyCartDiscount(array $lines, mixed $discount): array
    {
        if (! is_array($discount)) {
            return $lines;
        }

        $type = (string) ($discount['type'] ?? 'fixed');
        $value = $this->positiveNumber($discount['value'] ?? null);
        if ($value <= 0) {
            return $lines;
        }

        $remaining = [];
        $remainingTotal = 0;
        foreach ($lines as $index => $line) {
            $left = max(0, $line['native_minor'] - $line['line_discount_minor']);
            $remaining[$index] = $left;
            $remainingTotal += $left;
        }

        if ($remainingTotal <= 0) {
            return $lines;
        }

        $cartDiscountMinor = $type === 'percentage'
            ? PosMoney::percentOf($remainingTotal, min(100.0, $value))
            : PosMoney::toMinor($value);

        $cartDiscountMinor = min($cartDiscountMinor, $remainingTotal);
        if ($cartDiscountMinor <= 0) {
            return $lines;
        }

        $shares = PosMoney::allocate($remaining, $cartDiscountMinor);

        foreach ($lines as $index => $line) {
            $share = $shares[$index] ?? 0;

            $lines[$index]['cart_discount_minor'] = $share;
            $lines[$index]['cart_discount'] = PosMoney::toMajor($share);
            $lines[$index]['discount_minor'] = $line['line_discount_minor'] + $share;
            $lines[$index]['discount_amount'] = PosMoney::toMajor($line['line_discount_minor'] + $share);
        }

        return $lines;
    }

    private function positiveNumber(mixed $value): float
    {
        if (is_numeric($value)) {
            return max(0.0, (float) $value);
        }

        $cleaned = preg_replace('/[^0-9.]/', '', (string) $value);

        return is_numeric($cleaned) ? max(0.0, (float) $cleaned) : 0.0;
    }
}
