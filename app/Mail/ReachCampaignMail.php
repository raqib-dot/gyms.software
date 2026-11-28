<?php

namespace App\Mail;

use App\Services\EmailRecipientComplianceService;
use Illuminate\Mail\Mailable;
use Symfony\Component\Mime\Email;

class ReachCampaignMail extends Mailable
{
    public function __construct(
        public string $subjectLine,
        public string $htmlContent,
        public ?string $unsubscribeUrl = null,
    ) {}

    public function build(): self
    {
        $mail = $this->subject($this->subjectLine)
            ->view('emails.reach.raw', [
                'html' => $this->htmlWithUnsubscribeFooter(),
            ])
            // Marks this as bulk mail that an unsubscribe stops, even when no
            // unsubscribe link was given and after it is relayed.
            ->withSymfonyMessage(function (Email $message): void {
                if (! $message->getHeaders()->has(EmailRecipientComplianceService::BULK_HEADER)) {
                    $message->getHeaders()->addTextHeader(EmailRecipientComplianceService::BULK_HEADER, '1');
                }
            });

        if ($this->unsubscribeUrl !== null && trim($this->unsubscribeUrl) !== '') {
            $mail->withSymfonyMessage(function (Email $message): void {
                $headers = $message->getHeaders();
                if (! $headers->has('List-Unsubscribe')) {
                    $headers->addTextHeader('List-Unsubscribe', '<'.$this->unsubscribeUrl.'>');
                }

                if (! $headers->has('List-Unsubscribe-Post')) {
                    $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
                }
            });
        }

        return $mail;
    }

    private function htmlWithUnsubscribeFooter(): string
    {
        if ($this->unsubscribeUrl === null || trim($this->unsubscribeUrl) === '') {
            return $this->htmlContent;
        }

        $safeUrl = htmlspecialchars($this->unsubscribeUrl, ENT_QUOTES, 'UTF-8');
        $footer = <<<HTML
<div style="margin:24px auto 0;max-width:600px;padding:16px 0 0;border-top:1px solid #e5e7eb;color:#6b7280;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;">
  You are receiving this because you have an account or relationship with Gyms Software or this gym.
  <a href="{$safeUrl}" style="color:#2563eb;text-decoration:underline;">Unsubscribe</a>
</div>
HTML;

        if (preg_match('/<\/body>/i', $this->htmlContent)) {
            return preg_replace('/<\/body>/i', $footer.'</body>', $this->htmlContent, 1) ?? ($this->htmlContent.$footer);
        }

        return $this->htmlContent.$footer;
    }
}
