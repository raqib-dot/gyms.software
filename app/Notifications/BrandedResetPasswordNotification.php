<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

class BrandedResetPasswordNotification extends Notification implements ShouldQueue
{
    use Queueable;

    // Plain properties with defaults, not promoted ones: a job queued before
    // these existed unserializes without them, and a promoted property would
    // then be uninitialised and throw when read.
    private ?string $rootUrl = null;

    private ?string $accountUuid = null;

    public function __construct(
        private readonly string $token,
        private readonly ?string $surface = null,
        ?string $rootUrl = null,
        ?string $accountUuid = null,
    ) {
        $this->rootUrl = $rootUrl;
        $this->accountUuid = $accountUuid;
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $broker = (string) config('auth.defaults.passwords', 'users');
        $expiryMinutes = (int) config("auth.passwords.{$broker}.expire", 60);
        $expiresAt = Carbon::now()->addMinutes($expiryMinutes);

        $email = method_exists($notifiable, 'getEmailForPasswordReset')
            ? (string) $notifiable->getEmailForPasswordReset()
            : (string) ($notifiable->email ?? '');

        $parameters = [
            'token' => $this->token,
            'email' => $email,
            'surface' => $this->surface !== '' ? $this->surface : null,
            // Several accounts can share an email; this says which one the link resets.
            'account' => $this->accountUuid,
        ];

        // The queue worker has no request, so a plain route() would use
        // APP_URL. Build on the host chosen when the reset was requested.
        $rootUrl = rtrim((string) $this->rootUrl, '/');
        $resetUrl = $rootUrl !== ''
            ? $rootUrl . URL::route('password.reset', $parameters, false)
            : URL::route('password.reset', $parameters);

        return (new MailMessage)
            ->subject('Reset your ' . config('app.name', 'Gyms Software') . ' password')
            ->view('emails.auth.reset-password-link', [
                'notifiable' => $notifiable,
                'resetUrl' => $resetUrl,
                'expiryMinutes' => $expiryMinutes,
                'expiresAt' => $expiresAt,
                'platformName' => config('app.name', 'Gyms Software'),
            ]);
    }
}
