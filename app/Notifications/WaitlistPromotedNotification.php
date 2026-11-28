<?php

namespace App\Notifications;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Services\ClassBookingService;
use App\Support\EmailConsent;
use App\Support\MemberPortal\MemberPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a member that a place came up in a class they were waiting for and
 * is now booked for them. The booking is confirmed (and uses a class credit)
 * without the member doing anything, so without this they did not know to
 * come, lost the credit and could be marked a no-show.
 */
class WaitlistPromotedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected ClassBooking $booking
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // A member who switched off email notifications in the member portal
        // still sees this in the portal, just not by email.
        return EmailConsent::memberTurnedOffOptionalEmails($notifiable)
            ? ['database']
            : ['mail', 'database'];
    }

    /**
     * This goes out from the queue. If the place was cancelled in the
     * meantime (by the member, by staff, or with the whole session), telling
     * the member they have it would send them to a class they are not in.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $status = ClassBooking::query()
            ->withoutGlobalScope('gym')
            ->whereKey($this->booking->getKey())
            ->value('status');

        return $status === 'confirmed';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $schedule = $this->schedule();
        $className = $this->className($schedule);
        $gymName = $schedule?->gym?->name ?? 'Your gym';
        // This runs on the queue, where url() gives the node's own address.
        // Members can only sign in on their gym's host, so link there.
        $bookingsUrl = $schedule?->gym instanceof Gym
            ? MemberPortalUrl::path($schedule->gym, '/member/bookings')
            : url('/member/bookings');
        $trainer = $schedule?->trainer?->full_name ?? 'TBA';
        $startsAt = $schedule?->starts_at?->format('l, F j, Y \a\t g:i A') ?? 'See your bookings';
        $location = trim((string) ($schedule?->location ?? ''));

        $mail = (new MailMessage)
            ->subject("You have a place in {$className}")
            ->greeting("Hello {$notifiable->first_name}!")
            ->line('A place came up in a class you were waiting for, and we have booked it for you.')
            ->line("**Class:** {$className}")
            ->line("**When:** {$startsAt}")
            ->line("**Trainer:** {$trainer}");

        if ($location !== '') {
            $mail->line("**Where:** {$location}");
        }

        // Let in as a drop-in from the waitlist: nothing has been paid yet,
        // and staff will ask for the money at the desk.
        if (ClassBookingService::isUnpaidDropIn($this->booking)) {
            $mail->line('You have not paid for this class yet. Please pay at the desk when you arrive.');
        }

        return $mail
            ->line('If you can no longer come, please cancel the booking so someone else can have the place.')
            ->action('View My Bookings', $bookingsUrl)
            ->salutation("Thanks,\n{$gymName} Team");
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $schedule = $this->schedule();
        $className = $this->className($schedule);

        return [
            'type' => 'class_waitlist_promoted',
            'class_booking_id' => $this->booking->id,
            'class_schedule_id' => $this->booking->class_schedule_id,
            'class_name' => $className,
            'starts_at' => $schedule?->starts_at?->toIso8601String(),
            'message' => "You have a place in {$className}.",
        ];
    }

    private function schedule(): ?ClassSchedule
    {
        if ($this->booking->class_schedule_id === null) {
            return null;
        }

        return ClassSchedule::withTrashed()
            ->withoutGlobalScope('gym')
            // The whole gym row, so MemberPortalUrl can build the gym's own
            // address and tell whether its custom domain is live yet.
            ->with([
                'gymClass:id,name,duration_minutes',
                'trainer:id,first_name,last_name',
                'gym',
            ])
            ->find($this->booking->class_schedule_id);
    }

    /**
     * The class name, even when the class type has since been deleted.
     */
    private function className(?ClassSchedule $schedule): string
    {
        $name = $schedule?->gymClass?->name;

        if (($name === null || $name === '') && $schedule?->gym_class_id !== null) {
            $name = GymClass::withTrashed()
                ->withoutGlobalScope('gym')
                ->whereKey($schedule->gym_class_id)
                ->value('name');
        }

        return is_string($name) && $name !== '' ? $name : 'your class';
    }
}
