<?php

namespace App\Exceptions\Sms;

use RuntimeException;
use Throwable;

/**
 * Twilio accepted the message and the credit was taken, but saving the
 * message row failed afterwards. The text did go out, so a caller that
 * depends on the member receiving it (a verification code) can carry on.
 * It keeps the original error's message so existing callers see no change.
 */
class SmsSentButNotRecordedException extends RuntimeException
{
    public function __construct(
        public readonly string $twilioSid,
        Throwable $previous,
    ) {
        parent::__construct($previous->getMessage(), (int) $previous->getCode(), $previous);
    }
}
