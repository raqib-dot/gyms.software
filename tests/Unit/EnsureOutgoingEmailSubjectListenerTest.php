<?php

namespace Tests\Unit;

use App\Listeners\EnsureOutgoingEmailSubject;
use App\Models\Gym;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class EnsureOutgoingEmailSubjectListenerTest extends TestCase
{
    public function test_it_preserves_an_existing_subject(): void
    {
        $email = (new Email())
            ->from(new Address('noreply@example.com', 'i4i Gym'))
            ->subject('Membership ended');

        $listener = new EnsureOutgoingEmailSubject();
        $listener->handle(new MessageSending($email));

        $this->assertSame('Membership ended', $email->getSubject());
    }

    public function test_it_assigns_a_gym_fallback_subject_when_missing(): void
    {
        $gym = Gym::factory()->make([
            'name' => 'i4i Gym',
        ]);

        $email = (new Email())
            ->from(new Address('noreply@example.com', 'i4i Gym'))
            ->html('<p>Hello</p>');

        $listener = new EnsureOutgoingEmailSubject();
        $listener->handle(new MessageSending($email, [
            'gym' => $gym,
        ]));

        $this->assertSame('Update from i4i Gym', $email->getSubject());
    }
}
