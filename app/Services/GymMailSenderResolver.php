<?php

namespace App\Services;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Gym;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class GymMailSenderResolver
{
    /**
     * View-data flag for one send that speaks for the platform although its
     * class is shared with gym mail, such as a Reach campaign an admin sends
     * to gym owners. Set it with $mailable->with(FORCE_PLATFORM_DATA_KEY, true).
     * Without it the owner's own gym mailbox is found from the recipient,
     * so the owner's replies land in their own inbox and never reach us.
     */
    public const FORCE_PLATFORM_DATA_KEY = '__gym_software_platform_sender';

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function resolve(Email $message, array $data = []): array
    {
        $source = $this->sourceObject($data);

        if (self::speaksForPlatform($data)) {
            return $this->platformSender();
        }

        $gym = AppServiceProvider::currentGym()
            ?? $this->extractGymFromValue($source)
            ?? $this->extractGymFromValue($data)
            ?? $this->resolveGymFromRecipients($message);

        if (! $gym instanceof Gym) {
            return [
                'mode' => 'unchanged',
            ];
        }

        return $this->gymSender($gym) ?? $this->platformSender();
    }

    /**
     * True when this send is the platform speaking, not a gym: its class is
     * marked ForcesPlatformMailSender, or its view data carries
     * FORCE_PLATFORM_DATA_KEY. Such mail goes out from the platform and is
     * not the gym's mail, even when it goes to a gym owner.
     *
     * @param  array<string,mixed>  $data
     */
    public static function speaksForPlatform(array $data): bool
    {
        $source = $data['__laravel_mailable'] ?? $data['__laravel_notification'] ?? null;

        return $source instanceof ForcesPlatformMailSender
            || (is_string($source) && is_subclass_of($source, ForcesPlatformMailSender::class))
            || ($data[self::FORCE_PLATFORM_DATA_KEY] ?? false) === true;
    }

    /**
     * @param  array<string,mixed>  $resolved
     */
    public function apply(Email $message, array $resolved): void
    {
        $mode = (string) ($resolved['mode'] ?? 'unchanged');
        if ($mode === 'unchanged') {
            return;
        }

        $fromEmail = strtolower(trim((string) ($resolved['from_email'] ?? '')));
        if ($fromEmail === '') {
            return;
        }

        $fromName = trim((string) ($resolved['from_name'] ?? ''));
        $replyToEmail = strtolower(trim((string) ($resolved['reply_to_email'] ?? $fromEmail)));
        $existingReplyTo = $message->getReplyTo();

        $headers = $message->getHeaders();
        $headers->remove('From');
        if ($existingReplyTo === []) {
            $headers->remove('Reply-To');
        }

        $fromAddress = $fromName !== ''
            ? new Address($fromEmail, $fromName)
            : new Address($fromEmail);

        $message->from($fromAddress);
        if ($existingReplyTo === []) {
            $message->replyTo($replyToEmail !== '' ? new Address($replyToEmail) : $fromAddress);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function platformSender(): array
    {
        return [
            'mode' => 'platform',
            'from_email' => strtolower(trim((string) config('mail.from.address', ''))),
            'from_name' => trim((string) config('mail.from.name', '')),
            'reply_to_email' => strtolower(trim((string) config('mail.from.address', ''))),
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function gymSender(Gym $gym): ?array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $fromName = trim((string) ($gym->name ?: config('mail.from.name', '')));

        $byodReplyMailbox = strtolower(trim((string) data_get($settings, 'mailcow.provisioning.reply_mailbox', '')));
        if (
            (string) data_get($settings, 'mailcow.provisioning.status') === 'provisioned'
            && filter_var($byodReplyMailbox, FILTER_VALIDATE_EMAIL)
        ) {
            return [
                'mode' => 'gym',
                'from_email' => $byodReplyMailbox,
                'from_name' => $fromName,
                'reply_to_email' => $byodReplyMailbox,
            ];
        }

        $managedSender = strtolower(trim((string) data_get($settings, 'mail.managed_sender.address', '')));
        if (
            (string) data_get($settings, 'mail.managed_sender.status') === 'provisioned'
            && filter_var($managedSender, FILTER_VALIDATE_EMAIL)
        ) {
            return [
                'mode' => 'gym',
                'from_email' => $managedSender,
                'from_name' => $fromName,
                'reply_to_email' => $managedSender,
            ];
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function sourceObject(array $data): mixed
    {
        return $data['__laravel_mailable']
            ?? $data['__laravel_notification']
            ?? null;
    }

    /** Resolve branding from this message, never from a previous tenant request. */
    public function gymForBranding(array $data): ?Gym
    {
        if (self::speaksForPlatform($data)) {
            return null;
        }

        return $this->extractGymFromValue($this->sourceObject($data))
            ?? $this->extractGymFromValue($data);
    }

    private function extractGymFromValue(mixed $value, int $depth = 0): ?Gym
    {
        if ($depth > 3 || $value === null) {
            return null;
        }

        if ($value instanceof Gym) {
            return $value;
        }

        if ($value instanceof User) {
            return $value->gym_id ? $value->gym : null;
        }

        if ($value instanceof Model && $value->relationLoaded('gym')) {
            return $value->getRelation('gym');
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $gym = $this->extractGymFromValue($item, $depth + 1);
                if ($gym instanceof Gym) {
                    return $gym;
                }
            }

            $gymId = data_get($value, 'gym_id');
            if (is_numeric($gymId)) {
                return Gym::find((int) $gymId);
            }

            return null;
        }

        if (! is_object($value)) {
            return null;
        }

        $gymId = $this->extractGymIdFromObject($value);
        if ($gymId !== null) {
            $gym = Gym::find($gymId);
            if ($gym instanceof Gym) {
                return $gym;
            }
        }

        foreach ($this->reflectPropertyValues($value) as $propertyValue) {
            $gym = $this->extractGymFromValue($propertyValue, $depth + 1);
            if ($gym instanceof Gym) {
                return $gym;
            }
        }

        return null;
    }

    private function extractGymIdFromObject(object $value): ?int
    {
        foreach (['gym_id', 'gymId'] as $property) {
            if (isset($value->{$property}) && is_numeric($value->{$property})) {
                return (int) $value->{$property};
            }
        }

        return null;
    }

    /**
     * @return array<int,mixed>
     */
    private function reflectPropertyValues(object $value): array
    {
        $reflection = new ReflectionClass($value);
        $values = [];

        foreach ($reflection->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $property->setAccessible(true);
            if (method_exists($property, 'isInitialized') && ! $property->isInitialized($value)) {
                continue;
            }
            $values[] = $property->getValue($value);
        }

        return $values;
    }

    private function resolveGymFromRecipients(Email $message): ?Gym
    {
        $emails = collect($message->getTo())
            ->map(fn (Address $address): string => strtolower(trim($address->getAddress())))
            ->filter()
            ->unique()
            ->values();

        if ($emails->isEmpty()) {
            return null;
        }

        $gymIds = User::query()
            ->whereIn('email', $emails->all())
            ->whereNotNull('gym_id')
            ->pluck('gym_id')
            ->filter(fn ($gymId): bool => is_numeric($gymId))
            ->map(fn ($gymId): int => (int) $gymId)
            ->unique()
            ->values();

        if ($gymIds->count() !== 1) {
            return null;
        }

        return Gym::find((int) $gymIds->first());
    }
}
