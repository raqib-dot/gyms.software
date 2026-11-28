<?php

namespace App\Mail;

use App\Services\EmailRecipientComplianceService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;

class ReachAutomationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $subjectLine,
        public string $htmlContent
    ) {}

    public function build()
    {
        return $this->subject($this->subjectLine)
            ->view('emails.reach.raw', [
                'html' => $this->htmlContent,
            ])
            // Marks this as gym bulk mail that an unsubscribe stops, also
            // after it is relayed to the admin node (which never sees the
            // mailable class).
            ->withSymfonyMessage(function (Email $message): void {
                if (! $message->getHeaders()->has(EmailRecipientComplianceService::BULK_HEADER)) {
                    $message->getHeaders()->addTextHeader(EmailRecipientComplianceService::BULK_HEADER, '1');
                }
            });
    }
}
