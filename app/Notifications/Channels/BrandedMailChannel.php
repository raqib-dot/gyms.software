<?php

namespace App\Notifications\Channels;

use App\Services\EmailBranding;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;

class BrandedMailChannel extends MailChannel
{
    public function send($notifiable, Notification $notification)
    {
        $message = $notification->toMail($notifiable);

        if (! $notifiable->routeNotificationFor('mail', $notification) && ! $message instanceof Mailable) {
            return;
        }

        if ($message instanceof Mailable) {
            return $message->send($this->mailer);
        }

        $brand = app(EmailBranding::class)->forView(array_merge($message->viewData, [
            '__laravel_notification' => $notification,
            'notifiable' => $notifiable,
        ]));
        $message->viewData['emailBrand'] = $brand;

        // Preserve custom views/Markdown and all Laravel delivery hooks. Only
        // the framework's default notification template needs replacement.
        if (! $message->view && $message->markdown === 'notifications::email') {
            $message->view(['html' => 'emails.notification', 'text' => 'emails.notification-text'], $message->viewData);
        }

        return $this->mailer->mailer($message->mailer ?? null)->send(
            $this->buildView($message),
            array_merge($message->data(), $this->additionalMessageData($notification)),
            $this->messageBuilder($notifiable, $notification, $message)
        );
    }
}
