<?php

namespace Tests\Unit;

use App\Listeners\EnsureOutgoingEmailSubject;
use Illuminate\Mail\Events\MessageSending;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class EnsureOutgoingEmailSubjectTest extends TestCase
{
    #[Test]
    public function it_uses_subject_line_data_and_stamps_the_cluster_relay_header(): void
    {
        config()->set('mail.default', 'cluster_relay');

        $listener = new EnsureOutgoingEmailSubject();
        $message = (new Email())
            ->from(new Address('noreply@example.com', 'i4i Gym'))
            ->html('<p>Hello</p>');

        $listener->handle(new MessageSending($message, [
            'subjectLine' => 'Re: My Membership',
        ]));

        $this->assertSame('Re: My Membership', $message->getSubject());
        $this->assertSame(
            'Re: My Membership',
            (string) $message->getHeaders()->getHeaderBody('X-Gym-Software-Relay-Subject')
        );
    }

    #[Test]
    public function it_stamps_existing_subjects_for_cluster_relay_messages(): void
    {
        config()->set('mail.default', 'cluster_relay');

        $listener = new EnsureOutgoingEmailSubject();
        $message = (new Email())
            ->from(new Address('noreply@example.com', 'i4i Gym'))
            ->subject('Re: hi are you a real gym')
            ->html('<p>Hello</p>');

        $listener->handle(new MessageSending($message));

        $this->assertSame(
            'Re: hi are you a real gym',
            (string) $message->getHeaders()->getHeaderBody('X-Gym-Software-Relay-Subject')
        );
    }

    #[Test]
    public function it_does_not_stamp_the_cluster_relay_header_for_non_relay_mailers(): void
    {
        config()->set('mail.default', 'mailcow');

        $listener = new EnsureOutgoingEmailSubject();
        $message = (new Email())
            ->from(new Address('noreply@example.com', 'i4i Gym'))
            ->subject('Re: My Membership')
            ->html('<p>Hello</p>');

        $listener->handle(new MessageSending($message));

        $this->assertFalse($message->getHeaders()->has('X-Gym-Software-Relay-Subject'));
    }
}
