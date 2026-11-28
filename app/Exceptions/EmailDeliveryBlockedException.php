<?php

namespace App\Exceptions;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * An email stopped on purpose before it was sent, which a retry would stop
 * again: every address on it is unsubscribed, suppressed or unverified, or
 * the gym has used its monthly email allowance.
 *
 * It is still a TransportException, so code that already catches failed
 * sends keeps working. Code that retries failed sends should give up on
 * this one at once.
 */
class EmailDeliveryBlockedException extends TransportException
{
}
