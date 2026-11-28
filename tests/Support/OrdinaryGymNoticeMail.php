<?php

namespace Tests\Support;

use App\Models\Gym;
use Illuminate\Mail\Mailable;

/**
 * An ordinary gym email for tests: not sign-in or account mail, so the
 * monthly email allowance applies to it in full.
 */
class OrdinaryGymNoticeMail extends Mailable
{
    public function __construct(public Gym $gym)
    {
    }

    public function build(): self
    {
        return $this->subject('Your class times have changed')
            ->html('<p>The Monday class now starts at 7pm.</p>');
    }
}
