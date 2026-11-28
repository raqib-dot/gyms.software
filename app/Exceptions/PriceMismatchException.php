<?php

namespace App\Exceptions;

/**
 * The till quoted one figure and the server priced another.
 *
 * A sale is only safe to take when both sides agree what it costs. When they
 * did not, the difference was absorbed without a word: the row was written at
 * the server's figure while the cashier collected the till's, and the gap went
 * into change_given as money handed back across the counter. A member's three
 * tubs quoted at 104.97 and priced at 95.97 returned HTTP 200 with 9.00
 * recorded as change that nobody counted out.
 *
 * So the sale is refused instead, before a single row is written. This is a
 * TransactionException because every till already catches those and shows the
 * cashier the message; it is its own class so they can tell it apart from a
 * declined card and say so.
 */
class PriceMismatchException extends TransactionException
{
    public function __construct(
        public readonly float $quotedTotal,
        public readonly float $serverTotal,
        string $message
    ) {
        parent::__construct($message, 409);
    }

    /**
     * What the cashier reads. It names both figures because the next thing
     * they will do is look at the screen and the shelf and work out which one
     * moved. It says the sale was not recorded and nothing about money: on a
     * card sale the card was charged before the sale was sent, and the till
     * adds that itself.
     */
    public static function forSale(float $quotedTotal, float $serverTotal): self
    {
        return new self($quotedTotal, $serverTotal, sprintf(
            'The price of an item changed while this sale was open. The till showed %s and the shop now prices it at %s, '
            .'so the sale was not recorded. Clear the sale, add the items again and take the payment.',
            number_format($quotedTotal, 2),
            number_format($serverTotal, 2)
        ));
    }
}
