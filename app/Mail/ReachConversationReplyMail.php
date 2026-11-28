<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Symfony\Component\Mime\Email;

class ReachConversationReplyMail extends Mailable
{
    private const RELAY_SUBJECT_HEADER = 'X-Gym-Software-Relay-Subject';

    public function __construct(
        public string $subjectLine,
        public string $htmlContent,
        public ?string $textContent = null,
    ) {
    }

    public function build(): self
    {
        $mail = $this->subject($this->subjectLine)
            ->view('emails.reach.raw', [
                'html' => $this->htmlContent,
            ])
            ->withSymfonyMessage(function (Email $message): void {
                $message->subject($this->subjectLine);

                $headers = $message->getHeaders();
                if ($headers->has(self::RELAY_SUBJECT_HEADER)) {
                    $headers->remove(self::RELAY_SUBJECT_HEADER);
                }

                $headers->addTextHeader(self::RELAY_SUBJECT_HEADER, $this->subjectLine);
            });

        if (is_string($this->textContent) && trim($this->textContent) !== '') {
            $mail->text('emails.reach.raw-text', [
                'text' => $this->textContent,
            ]);
        }

        return $mail;
    }
}
