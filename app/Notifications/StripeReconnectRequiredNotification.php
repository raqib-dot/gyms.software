<?php

namespace App\Notifications;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Gym;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Asks a gym owner to run the Stripe Connect flow again after the platform
 * reset their stale connection (for example when the platform Stripe keys or
 * partner sandbox changed).
 *
 * Mail only: database notifications written on the admin node are invisible
 * to owners whose gym lives on a client node. Sent from the platform, so a
 * reply reaches us and not the gym's own mailbox.
 */
class StripeReconnectRequiredNotification extends Notification implements ForcesPlatformMailSender
{
    use Queueable;

    public function __construct(public readonly Gym $gym)
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $gymName = trim((string) $this->gym->name) ?: 'your gym';

        return (new MailMessage)
            ->subject('Reconnect Stripe for '.$gymName)
            ->greeting('Hello '.($notifiable->first_name ?? $notifiable->name).',')
            ->line('The Stripe connection for '.$gymName.' no longer works, so member payments through Stripe are paused until you reconnect.')
            ->line('Reconnecting takes about a minute: click the button below, sign in to Stripe and approve the connection. Your Stripe account and its data are unchanged.')
            ->action('Reconnect Stripe', $this->integrationsUrl())
            ->line('If you have already reconnected, you can ignore this email.');
    }

    /**
     * The gym's own integrations page, on whichever host serves that gym.
     */
    public function integrationsUrl(): string
    {
        return rtrim($this->gymBaseUrl(), '/').'/settings/integrations';
    }

    private function gymBaseUrl(): string
    {
        $customDomain = strtolower(trim($this->normalizeHostValue((string) ($this->gym->custom_domain ?? '')), '.'));
        if ($customDomain !== '') {
            return 'https://'.$customDomain;
        }

        $subdomain = strtolower(trim((string) ($this->gym->subdomain ?: $this->gym->slug ?: ''), '.'));
        $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', 'gyms.software'), '.'));
        if ($subdomain !== '' && $baseDomain !== '') {
            return 'https://'.$subdomain.'.'.$baseDomain;
        }

        return rtrim((string) config('app.url', 'https://gyms.software'), '/');
    }

    private function normalizeHostValue(string $host): string
    {
        $host = trim($host);

        if ($host === '') {
            return '';
        }

        if (str_contains($host, '://')) {
            $parsed = parse_url($host, PHP_URL_HOST);

            return is_string($parsed) ? $parsed : '';
        }

        return explode('/', preg_replace('#^https?://#i', '', $host) ?? $host, 2)[0];
    }
}
