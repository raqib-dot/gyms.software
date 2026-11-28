<?php

namespace App\Providers;

use App\Events\ClassAttendanceRecorded;
use App\Events\FeedbackReceived;
use App\Events\MemberCheckedIn;
use App\Events\MembershipCancelled;
use App\Events\MembershipCreated;
use App\Events\MembershipExpiring;
use App\Events\PaymentFailed;
use App\Events\PaymentSucceeded;
use App\Listeners\DropSwitchedOffEmailJob;
use App\Listeners\EnsureOutgoingEmailSubject;
use App\Listeners\EnforceEmailNotificationSettings;
use App\Listeners\EnforceGymEmailLimit;
use App\Listeners\EnforceEmailRecipientCompliance;
use App\Listeners\InlineOutgoingEmailImages;
use App\Listeners\LogOutgoingEmail;
use App\Listeners\LogReachConversationMessage;
use App\Listeners\QueueReachWelcomeNewMemberAutomation;
use App\Listeners\RecordGymEmailUsage;
use App\Listeners\ResolveGymOutgoingSender;
use App\Listeners\SendFeedbackReceivedNotification;
use App\Listeners\SendMemberCheckedInNotification;
use App\Listeners\SendMembershipCancelledStaffNotification;
use App\Listeners\SendMembershipExpiringStaffNotification;
use App\Listeners\SendNewMemberRegisteredNotification;
use App\Listeners\SendPaymentFailedNotification;
use App\Listeners\SendPaymentSucceededNotification;
use App\Listeners\SendTrainerClassAttendanceNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobExceptionOccurred;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, list<class-string>>
     */
    protected $listen = [
        MemberCheckedIn::class => [
            SendMemberCheckedInNotification::class,
        ],
        MembershipCreated::class => [
            QueueReachWelcomeNewMemberAutomation::class,
            SendNewMemberRegisteredNotification::class,
        ],
        MembershipExpiring::class => [
            SendMembershipExpiringStaffNotification::class,
        ],
        MembershipCancelled::class => [
            SendMembershipCancelledStaffNotification::class,
        ],
        ClassAttendanceRecorded::class => [
            SendTrainerClassAttendanceNotification::class,
        ],
        FeedbackReceived::class => [
            SendFeedbackReceivedNotification::class,
        ],
        PaymentSucceeded::class => [
            SendPaymentSucceededNotification::class,
        ],
        PaymentFailed::class => [
            SendPaymentFailedNotification::class,
        ],
        MessageSending::class => [
            EnforceEmailNotificationSettings::class,
            EnforceEmailRecipientCompliance::class,
            EnforceGymEmailLimit::class,
            ResolveGymOutgoingSender::class,
            EnsureOutgoingEmailSubject::class,
            InlineOutgoingEmailImages::class,
        ],
        MessageSent::class => [
            RecordGymEmailUsage::class,
            LogOutgoingEmail::class,
            LogReachConversationMessage::class,
        ],
        JobExceptionOccurred::class => [
            DropSwitchedOffEmailJob::class,
        ],
    ];
}
