<?php

namespace App\Mail;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Enquiry;
use App\Models\EnquiryMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * A software admin's answer to an enquiry, sent to the address on the form.
 * The sender has no account, so email is the only way this reaches them.
 * Always from the platform: when the address belongs to a gym owner, the
 * owner's gym mailbox must not become the sender.
 */
class EnquiryReplyMail extends Mailable implements ForcesPlatformMailSender
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly Enquiry $enquiry,
        public readonly EnquiryMessage $enquiryMessage,
    ) {}

    public function build(): self
    {
        $replyTo = trim((string) config('services.enquiries.reply_to'));

        $mail = $this
            ->subject('Re: ' . $this->enquiry->subject . ' (' . $this->enquiry->reference() . ')')
            ->view('emails.enquiry-reply', [
                'enquiry' => $this->enquiry,
                'enquiryMessage' => $this->enquiryMessage,
                'replyTo' => $replyTo,
            ]);

        if ($replyTo !== '') {
            $mail->replyTo($replyTo, (string) config('app.name', 'Gyms Software'));
        }

        return $mail;
    }
}
