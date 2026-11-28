<?php

namespace App\Listeners;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Email;

class EnsureOutgoingEmailSubject
{
    private const RELAY_SUBJECT_HEADER = 'X-Gym-Software-Relay-Subject';

    public function handle(MessageSending $event): void
    {
        if (! $event->message instanceof Email) {
            return;
        }

        $subject = trim((string) ($event->message->getSubject() ?? ''));
        if ($subject === '') {
            $fallback = $this->resolveFallbackSubject(
                $event->message,
                is_array($event->data) ? $event->data : [],
            );

            if ($fallback !== '') {
                $event->message->subject($fallback);
            }
        }

        $this->stampRelaySubjectHeader($event->message);
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function resolveFallbackSubject(Email $message, array $data): string
    {
        foreach (['subjectLine', 'subjectLineOverride', 'subject'] as $key) {
            $candidate = trim((string) ($data[$key] ?? ''));
            if ($candidate !== '') {
                return $candidate;
            }
        }

        $gymName = $this->resolveGymName($data);
        if ($gymName !== '') {
            return 'Update from '.$gymName;
        }

        $from = $message->getFrom();
        $fromName = $from !== [] ? trim((string) ($from[0]->getName() ?? '')) : '';
        if ($fromName !== '') {
            return 'Update from '.$fromName;
        }

        $appName = trim((string) config('app.name', 'Gyms.Software'));

        return $appName !== '' ? $appName.' notification' : 'Notification';
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function resolveGymName(array $data): string
    {
        foreach ($data as $value) {
            if ($value instanceof Gym) {
                return trim((string) ($value->name ?? ''));
            }

            if ($value instanceof User && $value->relationLoaded('gym') && $value->gym instanceof Gym) {
                return trim((string) ($value->gym->name ?? ''));
            }
        }

        return '';
    }

    private function stampRelaySubjectHeader(Email $message): void
    {
        if ((string) config('mail.default', '') !== 'cluster_relay') {
            return;
        }

        $subject = trim((string) ($message->getSubject() ?? ''));
        if ($subject === '') {
            return;
        }

        $headers = $message->getHeaders();
        if ($headers->has(self::RELAY_SUBJECT_HEADER)) {
            $headers->remove(self::RELAY_SUBJECT_HEADER);
        }

        $headers->addTextHeader(self::RELAY_SUBJECT_HEADER, $subject);
    }
}
