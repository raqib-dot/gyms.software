<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Services\StripeConnectedAccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sets a gym up to take card payments on a Stripe account the platform
 * creates for it, rather than one the owner already has.
 *
 * Three steps, and the owner only ever presses the first:
 *   start()   creates the account and sends the owner to Stripe.
 *   refresh() mints a fresh link when the last one expired mid-flow. Stripe
 *             sends the owner here itself; it is not a page anyone visits.
 *   finish()  is where Stripe drops the owner when they are done, and where
 *             the account's new capabilities get read back.
 */
class StripeAccountOnboardingController extends Controller
{
    public function start(Request $request, StripeConnectedAccountService $accounts): RedirectResponse
    {
        $gym = $this->authorizedGym($request);

        if (!$accounts->isEnabled()) {
            return $this->back('Stripe is not ready yet. The platform still needs to switch on Stripe accounts and add its Stripe key.');
        }

        if (!GymPaymentConnection::storageReady()) {
            return $this->back('Stripe connection storage is not available on this node yet. Run the latest migrations on this node, then retry.');
        }

        // Disconnect keeps the row and the old account id, so a disconnected
        // account of the owner's own must not block this. Only one still in
        // use does.
        $existing = $accounts->connectionForGym($gym);
        if (
            $existing instanceof GymPaymentConnection
            && !StripeConnectedAccountService::isPlatformManaged($existing)
            && (string) $existing->status !== 'disconnected'
        ) {
            return $this->back('This gym is already connected to a Stripe account of its own. Disconnect that first if you want the platform to create one instead.');
        }

        try {
            $connection = $accounts->createAccountForGym($gym);
            $url = $accounts->createOnboardingLink(
                $connection,
                route('settings.integrations.stripe.account.finish'),
                route('settings.integrations.stripe.account.refresh'),
            );
        } catch (RuntimeException $e) {
            $this->recordAudit($gym, 'failed', $e->getMessage());

            return $this->back($e->getMessage());
        }

        $this->recordAudit($gym, 'started');

        return redirect()->away($url);
    }

    public function refresh(Request $request, StripeConnectedAccountService $accounts): RedirectResponse
    {
        $gym = $this->authorizedGym($request);
        $connection = $accounts->connectionForGym($gym);

        if (!$connection instanceof GymPaymentConnection || !StripeConnectedAccountService::isPlatformManaged($connection)) {
            return $this->back('There is no Stripe account to finish setting up.');
        }

        try {
            $url = $accounts->createOnboardingLink(
                $connection,
                route('settings.integrations.stripe.account.finish'),
                route('settings.integrations.stripe.account.refresh'),
            );
        } catch (RuntimeException $e) {
            return $this->back($e->getMessage());
        }

        return redirect()->away($url);
    }

    public function finish(Request $request, StripeConnectedAccountService $accounts): RedirectResponse
    {
        $gym = $this->authorizedGym($request);
        $connection = $accounts->connectionForGym($gym);

        if (!$connection instanceof GymPaymentConnection || !StripeConnectedAccountService::isPlatformManaged($connection)) {
            return $this->back('There is no Stripe account to finish setting up.');
        }

        $connection = $accounts->refreshAccountStatus($connection);
        $metadata = is_array($connection->metadata) ? $connection->metadata : [];

        $this->recordAudit($gym, 'returned');

        if ((bool) ($metadata['charges_enabled'] ?? false)) {
            return redirect()
                ->route('settings.integrations')
                ->with('success', 'Stripe setup is done. This gym can take card payments now.');
        }

        $outstanding = $metadata['requirements']['currently_due'] ?? [];
        $message = is_array($outstanding) && $outstanding !== []
            ? 'Stripe still needs: ' . implode('; ', array_map(static fn (mixed $item): string => (string) $item, $outstanding))
            : 'Stripe is still checking the details. This page shows the account as ready once it finishes.';

        return redirect()->route('settings.integrations')->with('warning', $message);
    }

    protected function authorizedGym(Request $request): Gym
    {
        if (!$request->user()?->canManageGym()) {
            abort(403);
        }

        return Gym::findOrFail($request->user()->gym_id);
    }

    protected function back(string $message): RedirectResponse
    {
        return redirect()->route('settings.integrations')->with('error', $message);
    }

    protected function recordAudit(Gym $gym, string $phase, string $message = ''): void
    {
        try {
            AuditLog::query()->create([
                'gym_id' => $gym->id,
                'user_id' => auth()->id(),
                'auditable_type' => 'App\\Models\\System',
                'auditable_id' => 0,
                'event' => 'stripe_account_onboarding',
                'old_values' => null,
                'new_values' => [
                    'phase' => $phase,
                    'gym_uuid' => (string) $gym->uuid,
                    'gym_name' => (string) $gym->name,
                    'message' => $message !== '' ? $message : null,
                ],
                'ip_address' => request()->ip(),
                'user_agent' => (string) request()->userAgent(),
                'url' => request()->fullUrl(),
                'notes' => 'Stripe account onboarding ' . $phase,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Failed to persist Stripe account onboarding audit record', [
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
