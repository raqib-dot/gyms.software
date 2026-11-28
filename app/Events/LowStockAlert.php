<?php

namespace App\Events;

use App\Models\Product;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A tracked product has dropped to or below its low-stock level while still
 * having stock left. Zero is out of stock, which the callers treat separately.
 *
 * ProductService::adjustStock() dispatches it, which is where every POS sale,
 * refund and manual adjustment ends up.
 *
 * Nothing listens for this event yet. The owner alert that exists today is the
 * CheckStockLevels job, which logs and carries its own TODO for a notification.
 */
class LowStockAlert
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Product $product
    ) {
    }
}
