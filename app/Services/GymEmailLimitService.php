<?php

namespace App\Services;

use App\Exceptions\EmailDeliveryBlockedException;
use App\Models\EmailPackage;
use App\Models\EmailPackageAssignment;
use App\Models\Gym;
use App\Models\GymEmailUsageCounter;
use App\Models\GymPackage;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Support\Billing\EmailPackageAllowance;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class GymEmailLimitService
{
    public const TOTAL_LIMIT_KEY = 'monthly_email_limit';

    private const TOTAL_LIMIT_ALIASES = [
        self::TOTAL_LIMIT_KEY,
        'email_sends_monthly',
        'email_sends_per_month',
        'monthly_email_sends',
        'max_email_sends',
        'email_send_limit',
        'email_sends_limit',
    ];

    /**
     * Sign-in and account email: password resets, email checks and one-time
     * codes, kiosk PINs and sign-in details. The monthly allowance never
     * holds these back. A gym that has used its allowance must still be able
     * to sign in, reset a password and let a new member finish joining at the
     * kiosk; blocking them locks people out. They are still counted once
     * sent, like any other gym email. Their content is fixed, so they cannot
     * be used to send anything else.
     *
     * @var list<class-string>
     */
    public const ACCOUNT_ACCESS_CLASSES = [
        \App\Notifications\BrandedResetPasswordNotification::class,
        \Illuminate\Auth\Notifications\ResetPassword::class,
        \Illuminate\Auth\Notifications\VerifyEmail::class,
        \App\Mail\KioskRegistrationEmailVerificationMail::class,
        \App\Mail\KioskRegistrationEmailConfirmationMail::class,
        \App\Mail\KioskRegistrationOtpMail::class,
        \App\Mail\KioskMemberPinMail::class,
        \App\Mail\MemberCredentialsMail::class,
        \App\Mail\GymOwnerRegistrationOtpMail::class,
    ];

    /**
     * Staff invites still go out once the allowance is used, so an owner can
     * add staff, but only this many a day per gym. The owner can rewrite the
     * invite's subject and body in Reach and send it to any address, so
     * without a cap a gym past its allowance could keep mailing whatever it
     * likes, labelled as invites.
     *
     * @var list<class-string>
     */
    public const CAPPED_ACCOUNT_CLASSES = [
        \App\Mail\StaffInvitation::class,
    ];

    public const CAPPED_ACCOUNT_SENDS_PER_DAY = 10;

    /**
     * A member's receipt for a payment. A gym sends one for every payment, so
     * a gym on weekly plans would spend most of its allowance on receipts.
     * Once the allowance ran out, its payment-failed notices, class emails
     * and campaigns would be held back for the rest of the month. Receipts
     * are therefore neither counted nor held back. Only a payment that went
     * through sends one, each payment sends it once, and the gym cannot
     * change what it says.
     *
     * @var list<class-string>
     */
    public const UNMETERED_CLASSES = [
        \App\Notifications\PaymentSuccessful::class,
    ];

    public function assertCanSend(MessageSending $event): void
    {
        if (! $this->storageReady()) {
            return;
        }

        $message = $event->message;
        if (! $message instanceof Email) {
            return;
        }

        $data = is_array($event->data) ? $event->data : [];
        if (self::isAccountAccessMail($data) || self::isUnmeteredMail($data)) {
            return;
        }

        $context = $this->messageContext($message, $data);
        $gym = $context['gym'];
        $recipientCount = $context['recipient_count'];

        if (! $gym instanceof Gym || $recipientCount <= 0) {
            return;
        }

        // A current email-package assignment replaces the SaaS-package
        // baseline. Without either, sends stay ungoverned (legacy behaviour).
        $assignedPackage = $this->currentAssignedEmailPackage($gym);
        if ($assignedPackage instanceof EmailPackage) {
            $totalLimit = $assignedPackage->isUnlimited() ? null : (int) $assignedPackage->monthly_email_limit;
        } else {
            $package = $gym->effectiveGymPackage();
            if (! $package instanceof GymPackage) {
                return;
            }

            $totalLimit = $this->monthlyEmailLimit($package);
        }

        $counter = $this->counterForCurrentPeriod($gym);

        if ($totalLimit !== null && ((int) $counter?->total_sent + $recipientCount) > $totalLimit) {
            if (self::isCappedAccountMail($data) && $this->claimCappedAccountSend($gym, $recipientCount)) {
                return;
            }

            throw new EmailDeliveryBlockedException($this->limitMessage('Monthly email send limit reached', $counter?->total_sent ?? 0, $totalLimit));
        }
    }

    public function recordSent(MessageSent $event): void
    {
        if (! $this->storageReady()) {
            return;
        }

        $message = $event->message;
        if (! $message instanceof Email) {
            return;
        }

        $data = is_array($event->data) ? $event->data : [];
        if (self::isUnmeteredMail($data)) {
            return;
        }

        $context = $this->messageContext($message, $data);
        $gym = $context['gym'];
        $recipientCount = $context['recipient_count'];

        if (! $gym instanceof Gym || $recipientCount <= 0) {
            return;
        }

        if (! $this->reserveMessageUsageRecord($event, $message, $gym)) {
            return;
        }

        $this->incrementUsage($gym, $recipientCount);
    }

    /**
     * @return array{
     *     total: array{used:int, limit:int|null}
     * }
     */
    public function usageSummary(Gym $gym, ?GymPackage $package = null): array
    {
        $counter = $this->storageReady() ? $this->counterForCurrentPeriod($gym) : null;

        $assignedPackage = $this->currentAssignedEmailPackage($gym);
        if ($assignedPackage instanceof EmailPackage) {
            $limit = $assignedPackage->isUnlimited() ? null : (int) $assignedPackage->monthly_email_limit;
        } else {
            $package ??= $gym->effectiveGymPackage();
            $limit = $package instanceof GymPackage ? $this->monthlyEmailLimit($package) : null;
        }

        return [
            'total' => [
                'used' => (int) ($counter?->total_sent ?? 0),
                'limit' => $limit,
            ],
        ];
    }

    public function monthlyEmailLimit(?GymPackage $package): ?int
    {
        return $this->limitFromPackage($package, self::TOTAL_LIMIT_ALIASES);
    }

    /**
     * The email package currently governing a gym's allowance, when one is
     * assigned. Assignments to draft, inactive or archived packages fall
     * back to the SaaS-package baseline; legacy packages keep serving the
     * gyms already on them.
     */
    public function currentAssignedEmailPackage(Gym $gym): ?EmailPackage
    {
        if (! Schema::hasTable('email_package_assignments')) {
            return EmailPackageAllowance::packageFromAdminNode($gym);
        }

        $assignment = EmailPackageAssignment::query()
            ->with('emailPackage')
            ->where('gym_id', $gym->id)
            ->current()
            ->first();

        $package = $assignment?->emailPackage;

        if ($package instanceof EmailPackage && $package->isEnforceable()) {
            return $package;
        }

        // A gym hosted on a client node: assignments are stored on the admin
        // node, and reach this node with the gym sync.
        return EmailPackageAllowance::packageFromAdminNode($gym);
    }

    private function incrementUsage(Gym $gym, int $totalCount): void
    {
        $periodStart = now()->startOfMonth()->toDateString();
        $periodEnd = now()->endOfMonth()->toDateString();

        $counter = GymEmailUsageCounter::query()->firstOrCreate(
            [
                'gym_id' => $gym->id,
                'period_start' => $periodStart,
            ],
            [
                'period_end' => $periodEnd,
                'total_sent' => 0,
            ]
        );

        GymEmailUsageCounter::query()
            ->whereKey($counter->id)
            ->update([
                'period_end' => $periodEnd,
                'total_sent' => DB::raw('total_sent + '.max(0, $totalCount)),
                'updated_at' => now(),
            ]);
    }

    private function reserveMessageUsageRecord(MessageSent $event, Email $message, Gym $gym): bool
    {
        $periodStart = now()->startOfMonth()->toDateString();
        $messageKey = $this->messageUsageDedupeKey($event, $message);
        $cacheKey = 'gym_email_usage:counted:'.sha1($gym->id.'|'.$periodStart.'|'.$messageKey);

        return Cache::add($cacheKey, true, now()->endOfMonth()->addDay());
    }

    private function messageUsageDedupeKey(MessageSent $event, Email $message): string
    {
        try {
            $messageId = $event->sent->getSymfonySentMessage()->getMessageId();
            if (is_string($messageId) && trim($messageId) !== '') {
                return 'message-id:'.trim($messageId);
            }
        } catch (\Throwable) {
            // Fall back below.
        }

        $headers = $message->getHeaders();
        if ($headers->has('Message-ID')) {
            $messageId = trim((string) $headers->getHeaderBody('Message-ID'));
            if ($messageId !== '') {
                return 'header-message-id:'.$messageId;
            }
        }

        return 'runtime:'.spl_object_id($event);
    }

    private function counterForCurrentPeriod(Gym $gym): ?GymEmailUsageCounter
    {
        return GymEmailUsageCounter::query()
            ->where('gym_id', $gym->id)
            ->where('period_start', now()->startOfMonth()->toDateString())
            ->first();
    }

    /**
     * @param  list<string>  $aliases
     */
    private function limitFromPackage(?GymPackage $package, array $aliases): ?int
    {
        if (! $package instanceof GymPackage) {
            return null;
        }

        $limits = is_array($package->limits ?? null) ? $package->limits : [];

        foreach ($aliases as $key) {
            $raw = data_get($limits, $key);
            if ($raw === null || $raw === '') {
                continue;
            }

            if (! is_numeric($raw)) {
                return null;
            }

            $value = (int) $raw;

            return $value > 0 ? $value : null;
        }

        return null;
    }

    /**
     * True when this send is sign-in or account email (see
     * ACCOUNT_ACCESS_CLASSES), which the monthly allowance never blocks.
     *
     * @param  array<string,mixed>  $data
     */
    public static function isAccountAccessMail(array $data): bool
    {
        return self::sourceClassIsOneOf($data, self::ACCOUNT_ACCESS_CLASSES);
    }

    /**
     * True for account email that may pass the allowance a few times a day
     * (see CAPPED_ACCOUNT_CLASSES).
     *
     * @param  array<string,mixed>  $data
     */
    public static function isCappedAccountMail(array $data): bool
    {
        return self::sourceClassIsOneOf($data, self::CAPPED_ACCOUNT_CLASSES);
    }

    /**
     * True for mail the allowance neither counts nor holds back (see
     * UNMETERED_CLASSES).
     *
     * @param  array<string,mixed>  $data
     */
    public static function isUnmeteredMail(array $data): bool
    {
        return self::sourceClassIsOneOf($data, self::UNMETERED_CLASSES);
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  list<class-string>  $classes
     */
    private static function sourceClassIsOneOf(array $data, array $classes): bool
    {
        $sourceClass = EmailNotificationSettingsService::sourceClassFromMailData($data);
        if ($sourceClass === null) {
            return false;
        }

        foreach ($classes as $class) {
            if (is_a($sourceClass, $class, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Take one of today's over-allowance sends for this gym, or say there
     * are none left.
     */
    private function claimCappedAccountSend(Gym $gym, int $recipientCount): bool
    {
        $key = 'gym-email-limit:capped-account:'.$gym->id.':'.now()->toDateString();

        try {
            Cache::add($key, 0, now()->addDay());

            return (int) Cache::increment($key, $recipientCount) <= self::CAPPED_ACCOUNT_SENDS_PER_DAY;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array{gym:?Gym, recipient_count:int}
     */
    private function messageContext(Email $message, array $data): array
    {
        // Mail the platform sends in its own name, such as a billing notice,
        // a support reply or a platform campaign to owners, is not the gym's
        // mail. Counting it against the owner's gym would use up their
        // allowance, and an owner over the limit would never be told their
        // payment failed.
        if (GymMailSenderResolver::speaksForPlatform($data)) {
            return [
                'gym' => null,
                'recipient_count' => count($this->recipientEmails($message)),
            ];
        }

        return [
            'gym' => AppServiceProvider::currentGym()
                ?? $this->extractGymFromValue($data)
                ?? $this->resolveGymFromRecipients($message),
            'recipient_count' => count($this->recipientEmails($message)),
        ];
    }

    /**
     * @return list<string>
     */
    private function recipientEmails(Email $message): array
    {
        $emails = [];

        foreach ([$message->getTo(), $message->getCc(), $message->getBcc()] as $addresses) {
            foreach ($addresses as $address) {
                if (! $address instanceof Address) {
                    continue;
                }

                $email = strtolower(trim($address->getAddress()));
                if ($email !== '') {
                    $emails[$email] = $email;
                }
            }
        }

        return array_values($emails);
    }

    private function extractGymFromValue(mixed $value, int $depth = 0): ?Gym
    {
        if ($depth > 4 || $value === null) {
            return null;
        }

        if ($value instanceof Gym) {
            return $value;
        }

        if ($value instanceof User && is_numeric($value->gym_id)) {
            return Gym::query()->find((int) $value->gym_id);
        }

        if (is_array($value)) {
            $gymId = data_get($value, 'gym_id');
            if (is_numeric($gymId)) {
                $gym = Gym::query()->find((int) $gymId);
                if ($gym instanceof Gym) {
                    return $gym;
                }
            }

            foreach ($value as $item) {
                $gym = $this->extractGymFromValue($item, $depth + 1);
                if ($gym instanceof Gym) {
                    return $gym;
                }
            }
        }

        return null;
    }

    private function resolveGymFromRecipients(Email $message): ?Gym
    {
        $emails = $this->recipientEmails($message);
        if ($emails === []) {
            return null;
        }

        $gymIds = User::query()
            ->whereIn('email', $emails)
            ->whereNotNull('gym_id')
            ->pluck('gym_id')
            ->filter(fn ($gymId): bool => is_numeric($gymId))
            ->map(fn ($gymId): int => (int) $gymId)
            ->unique()
            ->values();

        if ($gymIds->count() !== 1) {
            return null;
        }

        return Gym::query()->find((int) $gymIds->first());
    }

    private function limitMessage(string $prefix, int $used, int $limit): string
    {
        return "{$prefix}. {$used} of {$limit} monthly sends have already been used.";
    }

    private function storageReady(): bool
    {
        return Schema::hasTable('gym_email_usage_counters');
    }
}
