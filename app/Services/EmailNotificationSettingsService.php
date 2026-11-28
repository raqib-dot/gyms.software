<?php

namespace App\Services;

use App\Models\Setting;

/**
 * System-wide outbound email notification switches, managed from
 * Software Admin → System Settings → Email.
 *
 * Each category maps to the concrete mailable/notification classes that
 * send it. The EnforceEmailNotificationSettings listener cancels sends
 * whose source class belongs to a category that is switched off, and
 * cancels every send while the whole outbound service is disabled.
 *
 * OTP, password-reset and other sign-in emails are deliberately in no
 * category, so they can never be switched off from this page.
 *
 * The switches are stored on the admin node only. Mail from a gym on a
 * client node goes out through the admin node's relay, which applies them
 * with blockReason() before sending.
 */
class EmailNotificationSettingsService
{
    public const SETTING_PREFIX = 'mail.notifications.';

    public const OUTBOUND_DISABLED_KEY = 'mail.outbound.disabled';

    /**
     * @var array<string, array{label: string, description: string, default: bool, classes: list<class-string>}>
     */
    public const CATEGORIES = [
        'new_user_registration' => [
            'label' => 'New User Registration',
            'description' => 'Send welcome email to new users',
            'default' => true,
            'classes' => [
                \App\Mail\GymOwnerWelcomeMail::class,
                \App\Mail\MemberCredentialsMail::class,
                \App\Mail\StaffInvitation::class,
                \App\Notifications\GymWelcomeNotification::class,
                \App\Notifications\NewMemberWelcome::class,
            ],
        ],
        'membership_expiration' => [
            'label' => 'Membership Expiration',
            'description' => 'Send reminder before membership expires',
            'default' => true,
            'classes' => [
                \App\Notifications\MembershipExpiringSoon::class,
            ],
        ],
        'payment_receipts' => [
            'label' => 'Payment Receipts',
            'description' => 'Send email receipts for payments',
            'default' => true,
            // Member receipts only. The "Payment received" email to a gym's
            // owner and managers (PaymentSucceededNotification) is not a
            // receipt: each gym turns it on or off under Settings >
            // Notifications, and switching receipts off here must not stop
            // owners hearing about their money.
            'classes' => [
                \App\Notifications\PaymentSuccessful::class,
            ],
        ],
        'class_reminders' => [
            'label' => 'Class Reminders',
            'description' => 'Send reminders for upcoming classes',
            'default' => true,
            // ClassSessionCancelledNotification is left out on purpose: a
            // member must always be told their class is cancelled, or they
            // travel to the gym for nothing.
            'classes' => [
                \App\Notifications\ClassReminderNotification::class,
                \App\Notifications\ClassBookingConfirmation::class,
            ],
        ],
        'system_alerts' => [
            'label' => 'System Alerts',
            'description' => 'Send critical system alerts via email',
            'default' => true,
            'classes' => [
                \App\Mail\ClusterNodeHeartbeatAlertMail::class,
                \App\Mail\ClusterGymHostingAlertMail::class,
            ],
        ],
        'marketing_emails' => [
            'label' => 'Marketing Emails',
            'description' => 'Allow marketing emails to users',
            'default' => true,
            'classes' => [
                \App\Mail\ReachCampaignMail::class,
                \App\Mail\ReachAutomationMail::class,
            ],
        ],
    ];

    public function enabled(string $category): bool
    {
        $meta = self::CATEGORIES[$category] ?? null;
        if ($meta === null) {
            return true;
        }

        try {
            return filter_var(
                Setting::get(self::SETTING_PREFIX.$category, $meta['default']),
                FILTER_VALIDATE_BOOLEAN
            );
        } catch (\Throwable) {
            return $meta['default'];
        }
    }

    public function setEnabled(string $category, bool $enabled): void
    {
        if (! isset(self::CATEGORIES[$category])) {
            throw new \InvalidArgumentException("Unknown email notification category {$category}.");
        }

        Setting::set(self::SETTING_PREFIX.$category, $enabled, 'boolean');
    }

    public function categoryForClass(?string $sourceClass): ?string
    {
        $sourceClass = ltrim(trim((string) $sourceClass), '\\');
        if ($sourceClass === '') {
            return null;
        }

        foreach (self::CATEGORIES as $key => $meta) {
            if (in_array($sourceClass, $meta['classes'], true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The mailable or notification class behind a send, from the view data
     * Laravel passes to MessageSending.
     *
     * @param  array<string,mixed>  $data
     */
    public static function sourceClassFromMailData(array $data): ?string
    {
        foreach (['__laravel_mailable', '__laravel_notification'] as $key) {
            if (is_string($data[$key] ?? null) && trim($data[$key]) !== '') {
                return $data[$key];
            }
        }

        return null;
    }

    /**
     * Why an email from this class must not go out, or null when it may:
     * 'outbound_disabled' while the whole email service is off, or
     * 'category_disabled' when its category is switched off.
     */
    public function blockReason(?string $sourceClass): ?string
    {
        if ($this->outboundDisabled()) {
            return 'outbound_disabled';
        }

        $category = $this->categoryForClass($sourceClass);
        if ($category !== null && ! $this->enabled($category)) {
            return 'category_disabled';
        }

        return null;
    }

    /**
     * blockReason() in plain words, for code that records why an email was
     * not sent. Gym owners and staff can see it. Null when it may go out.
     */
    public function blockMessage(?string $sourceClass): ?string
    {
        return match ($this->blockReason($sourceClass)) {
            'outbound_disabled' => 'Gyms.Software has paused all outgoing email.',
            'category_disabled' => 'Gyms.Software has paused this type of email.',
            default => null,
        };
    }

    public function outboundDisabled(): bool
    {
        try {
            return filter_var(Setting::get(self::OUTBOUND_DISABLED_KEY, false), FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return false;
        }
    }

    public function setOutboundDisabled(bool $disabled): void
    {
        Setting::set(self::OUTBOUND_DISABLED_KEY, $disabled, 'boolean');
    }

    /**
     * Current state of every category, for the settings page payload.
     *
     * @return array<int, array{key: string, label: string, description: string, enabled: bool}>
     */
    public function states(): array
    {
        $states = [];
        foreach (self::CATEGORIES as $key => $meta) {
            $states[] = [
                'key' => $key,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'enabled' => $this->enabled($key),
            ];
        }

        return $states;
    }
}
