<?php

namespace App\Exceptions;

/**
 * A NodePanel operation that finished as failed or cancelled.
 *
 * Callers tell this apart from a timeout or a network error. The operation is
 * over, and NodePanel replays its Idempotency-Key for 24 hours, so a retry has
 * to send a new key to get new work started. An operation that is still
 * running must keep its key.
 *
 * It is a RuntimeException so existing catch blocks treat it as before.
 */
class NodePanelOperationFailedException extends \RuntimeException {}
