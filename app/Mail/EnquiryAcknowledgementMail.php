<?php

namespace App\Mail;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Enquiry;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Sent to whoever filled in the gyms.software contact form, so they know the
 * message landed and roughly when to expect an answer.
 *
 * Anyone can type any address into the form, so this email carries nothing
 * the visitor wrote: no name and no copy of the message. Otherwise the form
 * would let a stranger send their own words, from us, to any inbox.
 *
 * Always from the platform: when the address belongs to a gym owner, the
 * owner's gym mailbox must not become the sender.
 */
class EnquiryAcknowledgementMail extends Mailable implements ForcesPlatformMailSender
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly Enquiry $enquiry,
    ) {}

    public function build(): self
    {
        $replyTo = trim((string) config('services.enquiries.reply_to'));

        // A registration waitlist entry has no message and nobody will reply
        // until registration opens, so the usual wording would be wrong.
        $isRegistrationWaitlist = $this->enquiry->topic === Enquiry::TOPIC_REGISTRATION_WAITLIST;

        $mail = $this
            ->subject(($isRegistrationWaitlist ? 'We will email you when registration opens' : 'We have your enquiry')
                . ' (' . $this->enquiry->reference() . ')')
            ->view('emails.enquiry-acknowledgement', [
                'enquiry' => $this->enquiry,
                'topicLabel' => Enquiry::topicLabel($this->enquiry->topic),
                'replyTo' => $replyTo,
                'isRegistrationWaitlist' => $isRegistrationWaitlist,
            ]);

        if ($replyTo !== '') {
            $mail->replyTo($replyTo, (string) config('app.name', 'Gyms Software'));
        }

        return $mail;
    }
}
