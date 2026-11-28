<?php

namespace App\Exceptions;

/**
 * The member already has a paused membership, so another one is not sold
 * until staff resume or cancel it. A paused membership comes back by itself
 * on its resume date and restarts its Direct Debit, so a second one billed
 * the member twice.
 *
 * It is a MembershipException so staff screens show the message as before.
 * It is its own class so the public website checkout can tell a buyer what
 * to do instead of saying checkout is unavailable.
 */
class MemberHasPausedMembershipException extends MembershipException
{
    public static function make(): self
    {
        return new self("This member's membership is paused. Resume it or cancel it before starting a new one.", 400);
    }
}
