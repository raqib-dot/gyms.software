<?php

namespace App\Services;

use App\Mail\MemberCredentialsMail;
use App\Models\Gym;
use App\Models\User;
use App\Support\MemberQrPayload;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Regenerates a member's temporary password + PIN and emails the credentials,
 * rolling both back if the mail fails. Used by the gym member page and the
 * software-admin user page.
 */
class MemberCredentialsEmailService
{
    public function __construct(protected QrCodeService $qrCodeService)
    {
    }

    /**
     * @return array{pin: string, email: string, qr_payload: string}
     *
     * @throws RuntimeException when the member has no email address or the mail fails
     */
    public function send(User $member): array
    {
        $email = is_string($member->email) ? trim($member->email) : '';
        if ($email === '') {
            throw new RuntimeException('This member does not have an email address.');
        }

        // Check before touching the member: a switched-off email is dropped
        // without an error, so the rollback below would never run and the
        // member would lose a password they know for one they never get.
        if ($this->credentialsEmailSwitchedOff()) {
            throw new RuntimeException('Sign-in emails are switched off, so nothing was sent. The member\'s password and PIN have not changed.');
        }

        $gym = Gym::query()->findOrFail((int) $member->gym_id);
        $tempPassword = Str::random(12);
        $pin = User::generateUniquePin($member->gym_id);
        $signInQrPayload = MemberQrPayload::build(
            memberId: (int) $member->id,
            gymId: (int) $member->gym_id,
        );
        $signInQrSvg = $this->qrCodeService->svg($signInQrPayload, 160, 1);

        $originalPassword = $member->password;
        $originalPinCode = $member->pin_code;
        $originalMustChangePassword = (bool) $member->must_change_password;

        $member->update([
            'password' => Hash::make($tempPassword),
            'must_change_password' => true,
            'pin_code' => User::encodePinForStorage($pin),
        ]);

        try {
            Mail::to($email)->send(new MemberCredentialsMail(
                gym: $gym,
                member: $member,
                tempPassword: $tempPassword,
                pinCode: $pin,
                signInQrPayload: $signInQrPayload,
                signInQrSvg: $signInQrSvg,
                loginUrl: $this->resolveGymAuthLoginUrl($gym, 'member')
            ));
        } catch (\Throwable $e) {
            $member->update([
                'password' => $originalPassword,
                'pin_code' => $originalPinCode,
                'must_change_password' => $originalMustChangePassword,
            ]);

            throw new RuntimeException('Failed to send credentials email: ' . $e->getMessage(), 0, $e);
        }

        return [
            'pin' => $pin,
            'email' => $email,
            'qr_payload' => $signInQrPayload,
        ];
    }

    /**
     * Email a newly created member their sign-in details.
     *
     * Unlike send(), this keeps whatever PIN the member already has — staff may
     * have just read it out or written it down, so regenerating would break it.
     * The password is rotated to a fresh temporary one, which is safe because
     * nobody knows the random password the creation flow hashed.
     *
     * Mail failures are logged and swallowed: signup must never fail because
     * the welcome email could not be delivered.
     */
    public function sendWelcome(User $member, ?string $knownPin = null): bool
    {
        $email = is_string($member->email) ? trim($member->email) : '';
        if ($email === '' || $this->credentialsEmailSwitchedOff()) {
            return false;
        }

        try {
            $gym = Gym::query()->findOrFail((int) $member->gym_id);
            $tempPassword = Str::random(12);
            $pin = $knownPin ?? $member->revealed_pin;
            $pin = is_string($pin) && trim($pin) !== '' ? trim($pin) : null;

            $member->update([
                'password' => Hash::make($tempPassword),
                'must_change_password' => true,
            ]);

            $signInQrPayload = MemberQrPayload::build(
                memberId: (int) $member->id,
                gymId: (int) $member->gym_id,
            );
            $signInQrSvg = $this->qrCodeService->svg($signInQrPayload, 160, 1);

            Mail::to($email)->send(new MemberCredentialsMail(
                gym: $gym,
                member: $member,
                tempPassword: $tempPassword,
                pinCode: $pin,
                signInQrPayload: $signInQrPayload,
                signInQrSvg: $signInQrSvg,
                loginUrl: $this->resolveGymAuthLoginUrl($gym, 'member')
            ));

            return true;
        } catch (\Throwable $e) {
            Log::warning('Failed to send member welcome credentials email', [
                'member_id' => (int) $member->id,
                'gym_id' => (int) $member->gym_id,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * True when System Settings → Email would drop the credentials email:
     * the whole outbound service is off, or its category is. The mailer then
     * skips the send without an error, so a caller that changes the password
     * first has to ask here, or the member is locked out with no new details.
     */
    public function credentialsEmailSwitchedOff(): bool
    {
        $settings = app(EmailNotificationSettingsService::class);
        if ($settings->outboundDisabled()) {
            return true;
        }

        $category = $settings->categoryForClass(MemberCredentialsMail::class);

        return $category !== null && ! $settings->enabled($category);
    }

    private function resolveGymAuthLoginUrl(Gym $gym, string $surface): string
    {
        $surface = trim($surface, '/');
        $host = $this->resolveGymTenantHost($gym);

        if ($host !== null) {
            return 'https://' . $host . '/' . $surface . '/login';
        }

        return url('/' . $surface . '/login');
    }

    private function resolveGymTenantHost(Gym $gym): ?string
    {
        // Only once it is live: see Gym::liveCustomDomain().
        $customDomain = $this->normalizeTenantHost($gym->liveCustomDomain());
        if ($customDomain !== '') {
            return $customDomain;
        }

        $baseDomain = $this->normalizeTenantHost((string) config('cluster.cloudflare.base_domain', 'gyms.software'));
        $subdomain = $this->normalizeTenantHost((string) ($gym->subdomain ?? ''));

        if ($subdomain !== '' && $baseDomain !== '') {
            return $subdomain . '.' . $baseDomain;
        }

        $slug = $this->normalizeTenantHost((string) ($gym->slug ?? ''));

        if ($slug !== '' && $baseDomain !== '') {
            return $slug . '.' . $baseDomain;
        }

        return null;
    }

    private function normalizeTenantHost(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (str_contains($value, '://')) {
            $parsedHost = parse_url($value, PHP_URL_HOST);
            $value = is_string($parsedHost) ? $parsedHost : '';
        } else {
            $value = preg_replace('#^https?://#i', '', $value) ?? $value;
            $value = explode('/', $value, 2)[0];
        }

        return strtolower(trim($value, '.'));
    }
}
