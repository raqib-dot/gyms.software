<?php

namespace App\Notifications;

use App\Models\Enquiry;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Tells software admins that someone used the gyms.software contact form.
 *
 * Database only: the queue badge in the sidebar counts unworked enquiries, not
 * notifications, so this exists purely for the admin notification list.
 */
class EnquiryReceivedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly Enquiry $enquiry,
        public readonly string $messageBody,
        public readonly bool $isReply = false,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $name = trim((string) $this->enquiry->full_name);

        $who = $name !== '' ? $name : 'the contact form';

        return [
            'title' => $this->isReply
                ? 'New reply from ' . $who . ' (' . $this->enquiry->reference() . ')'
                : 'New enquiry from ' . $who,
            'message' => Str::limit($this->messageBody, 120),
            'action_url' => route('admin.enquiries.index', ['enquiry' => $this->enquiry->id]),
            'severity' => 'info',
            'entity' => [
                'type' => 'enquiry',
                'id' => $this->enquiry->id,
            ],
            'enquiry_id' => $this->enquiry->id,
        ];
    }
}
