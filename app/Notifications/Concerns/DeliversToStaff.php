<?php

namespace App\Notifications\Concerns;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * Channel and option plumbing for staff notifications routed through
 * GymStaffNotifier. The notifier calls staffDelivery() with the channels the
 * gym enabled on Settings → Notifications before the notification is sent;
 * without that call the notification behaves as it always has (database only).
 */
trait DeliversToStaff
{
    /** @var array<int, string> */
    public array $staffChannels = ['database'];

    /** @var array<string, mixed> */
    public array $staffOptions = [];

    /**
     * @param  array<int, string>  $channels  Laravel channel names (mail/database)
     * @param  array<string, mixed>  $options
     */
    public function staffDelivery(array $channels, array $options): static
    {
        $this->staffChannels = $channels;
        $this->staffOptions = $options;

        return $this;
    }

    public function via(object $notifiable): array
    {
        return $this->staffChannels;
    }

    protected function includeMemberDetails(): bool
    {
        return (bool) ($this->staffOptions['include_member_details'] ?? true);
    }

    protected function includeSupportContact(): bool
    {
        return (bool) ($this->staffOptions['include_support_contact'] ?? true);
    }

    /**
     * The optional "where to get help" footer for staff emails.
     */
    protected function appendSupportContact(MailMessage $message): MailMessage
    {
        if ($this->includeSupportContact()) {
            $message->line('Need help? Contact platform support from [Support Tickets]('.route('support-tickets.index').').');
        }

        return $message;
    }
}
