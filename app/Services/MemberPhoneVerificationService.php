<?php

namespace App\Services;

use App\Exceptions\Sms\SmsOperationException;
use App\Exceptions\Sms\SmsSentButNotRecordedException;
use App\Models\GymSmsAddon;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class MemberPhoneVerificationService
{
    private const OTP_TTL_SECONDS = 600;
    private const OTP_MAX_ATTEMPTS = 5;
    private const OTP_RESEND_COOLDOWN_SECONDS = 60;
    private const OTP_WINDOW_SECONDS = 900;
    private const OTP_WINDOW_LIMIT = 5;

    public function __construct(
        protected SmsAddonService $smsAddonService,
    ) {
    }

    public function send(User $member, GymSmsAddon $addon, ?string $ip = null): void
    {
        // Read through the same rules as sending, so "+44 7700 900123" or a
        // local 07700 900123 can be verified as well.
        $phone = $this->smsAddonService->memberSmsNumber($member);
        if ($phone === null) {
            throw new SmsOperationException('This member\'s phone number cannot get texts. Save it with the country code, for example +44 7700 900123.', 'no_phone');
        }

        if ($member->hasSmsOptedOut()) {
            throw new SmsOperationException('Member has opted out of SMS.', 'opted_out');
        }

        if (!$member->hasSmsConsent()) {
            throw new SmsOperationException('Member has not consented to SMS.', 'no_consent');
        }

        if (!$addon->isActive() || (!$addon->hasNumber() && !$addon->hasMessagingService())) {
            throw new SmsOperationException('No active SMS number configured.', 'no_number');
        }

        $cooldownKey = $this->cooldownKey($member, $ip);
        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $seconds = max(1, RateLimiter::availableIn($cooldownKey));
            throw new SmsOperationException("Please wait {$seconds} seconds before requesting another verification code.", 'cooldown', 429);
        }

        $windowKey = $this->windowKey($member, $ip);
        if (RateLimiter::tooManyAttempts($windowKey, self::OTP_WINDOW_LIMIT)) {
            $seconds = max(1, RateLimiter::availableIn($windowKey));
            throw new SmsOperationException("Too many verification requests. Try again in {$seconds} seconds.", 'rate_limited', 429);
        }

        $rate = $this->smsAddonService->getDestinationRate($phone);
        if ($rate === null) {
            throw new SmsOperationException('No SMS rate is configured for the member destination country.', 'no_rate_for_country');
        }

        $otpCode = app()->environment('testing') ? '123456' : (string) random_int(100000, 999999);
        $body = "Your gym verification code is {$otpCode}. It expires in 10 minutes.";
        // Same path as every other paid SMS. The credit is taken under the
        // add-on row lock before Twilio is called, so this send cannot
        // overwrite a send or top-up running at the same time. It also
        // records exactly what it took, so a "failed" callback refunds the
        // right amount. The old path clamped the balance at zero but recorded
        // the full price.
        try {
            $this->smsAddonService->sendAndCharge($addon, $member, $phone, $body, $rate, 'Phone verification SMS to ' . $phone);
        } catch (SmsSentButNotRecordedException) {
            // Twilio sent the code and the gym paid for it; only saving the
            // message row failed, and SmsAddonService has logged that. Save
            // the code anyway so the member can use the text they received.
        }

        Cache::put($this->cacheKey($member), [
            'otp_hash' => Hash::make($otpCode),
            // The code proves this number only. See verify().
            'phone' => $phone,
            'attempts' => 0,
            'verified' => false,
            'expires_at' => now()->addSeconds(self::OTP_TTL_SECONDS)->getTimestamp(),
        ], self::OTP_TTL_SECONDS);

        RateLimiter::hit($cooldownKey, self::OTP_RESEND_COOLDOWN_SECONDS);
        RateLimiter::hit($windowKey, self::OTP_WINDOW_SECONDS);
    }

    public function verify(User $member, string $otpCode): void
    {
        $state = Cache::get($this->cacheKey($member));
        if (!is_array($state)) {
            throw new SmsOperationException('Verification code has expired. Request a new code.', 'expired');
        }

        if ((int) ($state['expires_at'] ?? 0) <= now()->getTimestamp()) {
            Cache::forget($this->cacheKey($member));
            throw new SmsOperationException('Verification code has expired. Request a new code.', 'expired');
        }

        // The code was texted to one number. If the member's number has
        // changed since, a correct code (or the "already verified" state
        // below, which takes any code) would mark a number nobody checked as
        // verified, and the gym's paid texts would go there.
        $sentTo = (string) ($state['phone'] ?? '');
        if ($sentTo === '') {
            // A code sent before codes recorded their number.
            Cache::forget($this->cacheKey($member));
            throw new SmsOperationException('Verification code has expired. Request a new code.', 'expired');
        }

        if ($sentTo !== $this->smsAddonService->memberSmsNumber($member)) {
            Cache::forget($this->cacheKey($member));
            throw new SmsOperationException('The phone number has changed since the code was sent. Request a new code.', 'phone_changed');
        }

        if ((bool) ($state['verified'] ?? false) === true) {
            $member->forceFill(['phone_verified_at' => now()])->save();
            return;
        }

        $attempts = (int) ($state['attempts'] ?? 0);
        if ($attempts >= self::OTP_MAX_ATTEMPTS) {
            Cache::forget($this->cacheKey($member));
            throw new SmsOperationException('Too many failed attempts. Request a new verification code.', 'too_many_attempts', 429);
        }

        $otpHash = (string) ($state['otp_hash'] ?? '');
        if ($otpHash === '' || !Hash::check($otpCode, $otpHash)) {
            $state['attempts'] = $attempts + 1;
            Cache::put($this->cacheKey($member), $state, max(1, (int) ($state['expires_at'] ?? now()->getTimestamp()) - now()->getTimestamp()));
            throw new SmsOperationException('Invalid verification code.', 'invalid_code');
        }

        $state['verified'] = true;
        Cache::put($this->cacheKey($member), $state, max(1, (int) ($state['expires_at'] ?? now()->getTimestamp()) - now()->getTimestamp()));

        $member->forceFill(['phone_verified_at' => now()])->save();
    }

    private function cacheKey(User $member): string
    {
        return 'member:sms-verification:' . $member->gym_id . ':' . $member->id;
    }

    private function cooldownKey(User $member, ?string $ip): string
    {
        return 'member:sms-verification:cooldown:' . $member->id . ':' . hash('sha256', (string) ($ip ?? 'unknown'));
    }

    private function windowKey(User $member, ?string $ip): string
    {
        return 'member:sms-verification:window:' . $member->id . ':' . hash('sha256', (string) ($ip ?? 'unknown'));
    }
}
