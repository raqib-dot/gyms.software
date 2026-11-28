<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;
use Carbon\CarbonInterface;

class SkipBillingService
{
    /**
     * Skip platform billing for a gym: the owner's checkout step is marked
     * complete and the gym goes live with no Stripe subscription. The assigned
     * package (if any) stays effective until an admin changes it.
     *
     * While the skip is on, nothing starts charging for the package and the
     * gym is left out of platform revenue. Both end when Stripe begins billing
     * the package — see Gym::isBillingSkipped() and endForStripeBilling().
     *
     * Returns false, changing nothing, when the gym already has a Stripe
     * subscription. The skip cannot stop Stripe charging it, and the next
     * paid invoice ends the skip anyway, so the admin would be told the gym
     * is charged nothing while Stripe keeps billing it.
     */
    public function skip(Gym $gym, User $admin): bool
    {
        if ($gym->hasPlatformStripeSubscription()) {
            return false;
        }

        $now = now();

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'billing.skipped', [
            'skipped_by_user_id' => (int) $admin->id,
            'skipped_at' => $now->toIso8601String(),
        ]);

        $gym->forceFill([
            'subscription_status' => 'active',
            'is_active' => true,
            'activated_at' => $gym->activated_at ?? $now,
            'deactivated_at' => null,
            'settings' => $settings,
        ])->save();

        $this->markOwnersLive($gym, $now);

        return true;
    }

    /**
     * Mark the gym's owners as past checkout, so signing in takes them into
     * the gym instead of the package picker. Runs on the admin node and, for
     * a gym hosted on a client node, on that node too: the owner signs in
     * there, and the gym sync does not carry owner records.
     *
     * Only an owner still waiting for checkout is switched on. An owner who
     * was already past it and is switched off was switched off on purpose.
     */
    public function markOwnersLive(Gym $gym, ?CarbonInterface $now = null): int
    {
        $now ??= now();

        $owners = User::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gym->id)
            ->where('role', User::ROLE_GYM_OWNER)
            ->get();

        $owners->each(function (User $owner) use ($now): void {
            $owner->forceFill([
                'registration_email_otp_verified_at' => $owner->registration_email_otp_verified_at ?? $now,
                'onboarding_checkout_completed_at' => $owner->onboarding_checkout_completed_at ?? $now,
                'onboarding_completed_at' => $owner->onboarding_completed_at ?? $now,
                'approved_at' => $owner->approved_at ?? $now,
                'account_status' => User::ACCOUNT_STATUS_ACTIVE,
                'is_active' => $owner->isPreOnboarding() ? true : (bool) $owner->is_active,
            ])->save();
        });

        return $owners->count();
    }

    /**
     * Stop a billing skip. The gym stays live and its owners keep access —
     * only the subscription state goes back to inactive, so billing applies
     * again. Returns false when no skip was active.
     *
     * A gym Stripe already bills keeps its subscription state: Stripe and its
     * webhooks own it, and marking a paying gym inactive would send that to
     * its node as if it had stopped paying.
     */
    public function stop(Gym $gym, User $admin): bool
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $skipped = data_get($settings, 'billing.skipped');
        if (! is_array($skipped) || $skipped === []) {
            return false;
        }

        $billing = data_get($settings, 'billing');
        if (is_array($billing)) {
            unset($billing['skipped']);
            data_set($settings, 'billing', $billing);
        }
        data_set($settings, 'billing.skip_stopped', [
            'stopped_by_user_id' => (int) $admin->id,
            'stopped_at' => now()->toIso8601String(),
            'previously_skipped_at' => $skipped['skipped_at'] ?? null,
        ]);

        $updates = ['settings' => $settings];
        if (! $gym->hasPlatformStripeSubscription()) {
            $updates['subscription_status'] = 'inactive';
        }

        $gym->forceFill($updates)->save();

        return true;
    }

    /**
     * End a skip because Stripe now bills the gym's package. Nothing else on
     * the gym changes: Stripe and its webhooks own the subscription state from
     * here, and the gym counts towards platform revenue again. Returns false
     * when no skip was active.
     */
    public function endForStripeBilling(Gym $gym, ?string $subscriptionId = null): bool
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $skipped = data_get($settings, 'billing.skipped');
        if (! is_array($skipped) || $skipped === []) {
            return false;
        }

        $billing = data_get($settings, 'billing');
        if (is_array($billing)) {
            unset($billing['skipped']);
            data_set($settings, 'billing', $billing);
        }
        data_set($settings, 'billing.skip_ended_by_stripe', [
            'ended_at' => now()->toIso8601String(),
            'stripe_subscription_id' => trim((string) ($subscriptionId ?? $gym->stripe_subscription_id ?? '')) ?: null,
            'previously_skipped_at' => $skipped['skipped_at'] ?? null,
        ]);

        $gym->forceFill(['settings' => $settings])->save();

        return true;
    }
}
