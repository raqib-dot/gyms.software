<?php

namespace Tests\Unit;

use App\Mail\ReachConversationReplyMail;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReachConversationReplyMailTest extends TestCase
{
    public function test_it_stamps_the_reply_subject_for_cluster_relay_sends(): void
    {
        config()->set('mail.default', 'array');

        app(MailManager::class)->forgetMailers();

        Mail::to('member@example.com')->send(
            new ReachConversationReplyMail(
                'Re: hi are you a real gym',
                '<p>reply body</p>',
                'reply body'
            )
        );

        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        /** @var \Symfony\Component\Mailer\SentMessage $sent */
        $sent = $messages->first();
        /** @var \Symfony\Component\Mime\Email $message */
        $message = $sent->getOriginalMessage();

        $this->assertSame('Re: hi are you a real gym', $message->getSubject());
        $this->assertSame(
            'Re: hi are you a real gym',
            (string) $message->getHeaders()->getHeaderBody('X-Gym-Software-Relay-Subject')
        );
    }
}
