<?php

namespace App\Mail;

use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Support\SupportTicketAttachments;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class MemberSupportExternalReplyMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    /**
     * The enquirer has no account, so this email is the only way the files
     * staff add to a reply can reach them. Mail servers turn away very large
     * messages, so files past this total are linked in the email instead.
     */
    private const MAX_ATTACHED_BYTES = SupportTicketAttachments::MAX_KILOBYTES * 1024;

    public function __construct(
        public readonly SupportTicket $ticket,
        public readonly SupportTicketMessage $supportMessage,
    ) {}

    public function build(): self
    {
        $gymName = trim((string) data_get($this->ticket, 'gym.name', 'Your gym'));
        $subject = 'Reply from ' . ($gymName !== '' ? $gymName : 'your gym') . ': #' . $this->ticket->id . ' ' . $this->ticket->subject;

        return $this
            ->subject($subject)
            ->view('emails.member-support-external-reply', [
                'ticket' => $this->ticket,
                'supportMessage' => $this->supportMessage,
                'gymName' => $gymName !== '' ? $gymName : 'Your gym',
                'linkedFiles' => $this->attachReplyFiles(),
            ]);
    }

    /**
     * Attaches the reply's files and returns the ones left out for size.
     *
     * @return array<int, array{name: string, url: string}>
     */
    private function attachReplyFiles(): array
    {
        $linkedFiles = [];
        $attachedBytes = 0;

        foreach ($this->supportMessage->attachments ?? [] as $attachment) {
            $path = is_array($attachment) ? trim((string) ($attachment['path'] ?? '')) : '';
            if ($path === '') {
                continue;
            }

            $disk = (string) ($attachment['disk'] ?? 'public');
            $storage = Storage::disk($disk);
            if (!$storage->exists($path)) {
                continue;
            }

            $name = trim((string) ($attachment['original_name'] ?? ''));
            $name = $name !== '' ? $name : basename($path);
            $size = (int) $storage->size($path);

            if ($attachedBytes + $size <= self::MAX_ATTACHED_BYTES) {
                $this->attachFromStorageDisk($disk, $path, $name);
                $attachedBytes += $size;

                continue;
            }

            $url = (string) ($attachment['url'] ?? '');
            if (preg_match('#^https?://#i', $url) === 1) {
                $linkedFiles[] = ['name' => $name, 'url' => $url];
            }
        }

        return $linkedFiles;
    }
}
