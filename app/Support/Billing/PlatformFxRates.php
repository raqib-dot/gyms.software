<?php

namespace App\Support\Billing;

/**
 * Today's exchange rates against sterling, for working the platform price
 * list out from its GBP prices. The production implementation is
 * {@see StripeFxQuoteRates}; tests bind a fake.
 */
interface PlatformFxRates
{
    /**
     * How many pounds one unit of each currency is worth, keyed by upper-case
     * ISO code. A currency the source has no rate for is left out.
     *
     * @param  array<int, string>  $currencies
     * @return array<string, float>
     */
    public function gbpPerUnit(array $currencies): array;
}
