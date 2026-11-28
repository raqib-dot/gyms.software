<?php

namespace App\Exceptions;

/**
 * The admin node refused to send an email from a client node because the
 * Software Admin has switched it off under System Settings > Email: all
 * outgoing email, or this kind of email.
 *
 * On the admin node such email is dropped quietly. A queued job that hits
 * this is deleted, not retried or kept as failed (see
 * DropSwitchedOffEmailJob), so turning the switch back on never sends a
 * backlog of mail that was held during a shutdown.
 */
class EmailSwitchedOffException extends EmailDeliveryBlockedException
{
}
