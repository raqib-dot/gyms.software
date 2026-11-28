<?php

namespace App\Exceptions;

/**
 * A till refund refused before anything was asked of the payment provider,
 * so no money moved.
 *
 * The till's refund endpoint tells these apart from every other failure. A
 * manager's approval used for a refund that never started is handed back, so
 * the cashier does not have to fetch the manager again. Any other failure
 * may have come after the money went back, and there the approval stays used.
 *
 * It is a RuntimeException so the till still shows the message as written.
 */
class RefundNotStartedException extends \RuntimeException {}
