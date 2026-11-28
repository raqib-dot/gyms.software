<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\ClusterUserSyncDispatchService;
use App\Services\TenantContext;
use App\Models\Gym;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Support\EmailConsent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class StaffInvitationAcceptanceController extends Controller
{
    public function show(Request $request, string $token): View|Response
    {
        $invitation = StaffInvitation::fromToken($token);

        if (!$invitation || !$invitation->isPendingAcceptance()) {
            return $this->inviteUnavailableResponse($request, $invitation);
        }

        $invitation->loadMissing('gym');

        return view('auth.staff-invitation-accept', [
            'invitation' => $invitation,
            'token' => $token,
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse|Response
    {
        $invitation = StaffInvitation::fromToken($token);

        if (!$invitation || !$invitation->isPendingAcceptance()) {
            return $this->inviteUnavailableResponse($request, $invitation);
        }

        $this->useInvitationGymContext($invitation);

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'transactional_consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
        ]);

        $normalizedEmail = mb_strtolower(trim((string) ($validated['email'] ?? '')));
        if ($normalizedEmail !== mb_strtolower(trim((string) $invitation->email))) {
            return back()
                ->withErrors(['email' => 'Use the invited email address shown on this page.'])
                ->withInput($request->except('password', 'password_confirmation'));
        }

        try {
            $user = DB::transaction(function () use ($invitation, $validated): User {
                /** @var StaffInvitation|null $locked */
                $locked = StaffInvitation::query()
                    ->whereKey($invitation->id)
                    ->lockForUpdate()
                    ->first();

                if (!$locked || !$locked->isPendingAcceptance()) {
                    throw new \RuntimeException('invitation_unavailable');
                }

                $existingUser = User::query()
                    ->where('gym_id', $locked->gym_id)
                    ->whereRaw('LOWER(email) = ?', [mb_strtolower($locked->email)])
                    ->whereNull('deleted_at')
                    ->first();

                if ($existingUser) {
                    throw new \RuntimeException('invitation_email_conflict');
                }

                // The owner's check at invite time counted only coach accounts
                // that already existed, and the plan may have shrunk since, so
                // the seat is checked again here. The gym row is locked so two
                // coaches accepting at once cannot both take the last seat.
                if ($locked->role === User::ROLE_GYM_COACH) {
                    $gym = Gym::query()->whereKey($locked->gym_id)->lockForUpdate()->first();
                    $maxTrainers = $gym?->packageLimit('max_trainers');

                    if ($maxTrainers !== null) {
                        $currentTrainers = User::query()
                            ->where('gym_id', $locked->gym_id)
                            ->where('role', User::ROLE_GYM_COACH)
                            ->count();

                        if ($currentTrainers >= $maxTrainers) {
                            throw new \RuntimeException('invitation_coach_limit');
                        }
                    }
                }

                $user = User::create([
                    'gym_id' => $locked->gym_id,
                    'email' => $locked->email,
                    'first_name' => $locked->first_name,
                    'last_name' => $locked->last_name,
                    'role' => $locked->role,
                    'password' => Hash::make((string) $validated['password']),
                    'email_verified_at' => now(),
                    'must_change_password' => false,
                    'is_active' => true,
                    'approved_at' => now(),
                    'approved_by' => $locked->invited_by_user_id,
                    'notification_preferences' => EmailConsent::mergePreferences(
                        existing: [],
                        transactional: true,
                        marketing: (bool) ($validated['marketing_consent'] ?? false),
                        source: 'staff_invitation_accept',
                    ),
                ]);

                $locked->forceFill([
                    'accepted_user_id' => $user->id,
                    'accepted_at' => now(),
                ])->save();

                return $user;
            });
        } catch (\Throwable $e) {
            if ($e->getMessage() === 'invitation_email_conflict') {
                return back()
                    ->withErrors(['email' => 'An account with this email already exists for this gym. Ask the gym owner to resend the invite to a different address.']);
            }

            if ($e->getMessage() === 'invitation_coach_limit') {
                // The invite stays open, so it still works once a seat is free.
                return back()
                    ->withErrors(['email' => 'This gym has no coach places left on its plan. Ask the gym owner to free one up, then try again.'])
                    ->withInput($request->except('password', 'password_confirmation'));
            }

            if ($e->getMessage() === 'invitation_unavailable') {
                return $this->inviteUnavailableResponse($request, $invitation);
            }

            throw $e;
        }

        $this->syncAcceptedStaffUserToAdmin($user);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->route('gym.dashboard');
    }

    /**
     * On the admin node one session cookie covers every gym's host, so the
     * person accepting may still be signed in to another gym. That gym's
     * context hid this gym's staff from the checks in accept(): an address
     * that already had an account here got a second one, and a coach invite
     * went through with every coach place on the plan taken. The invite says
     * which gym it is for, so run as that gym. Someone not signed in has no
     * gym context and is left as they are.
     */
    private function useInvitationGymContext(StaffInvitation $invitation): void
    {
        $invitationGymId = (int) $invitation->gym_id;
        if ($invitationGymId <= 0 || !app()->has('current_gym')) {
            return;
        }

        if ((int) app('current_gym') !== $invitationGymId) {
            TenantContext::setCurrentGym($invitationGymId);
        }
    }

    private function inviteUnavailableResponse(Request $request, ?StaffInvitation $invitation = null): Response
    {
        $loginUrl = null;

        if ($invitation && $invitation->gym) {
            $baseDomain = trim((string) config('cluster.cloudflare.base_domain', 'gyms.software'), '.');
            $subdomain = trim((string) ($invitation->gym->subdomain ?? ''), '.');
            $customDomain = trim((string) ($invitation->gym->custom_domain ?? ''), '.');

            if ($customDomain !== '') {
                $loginUrl = 'https://' . $customDomain . '/gym/login';
            } elseif ($subdomain !== '' && $baseDomain !== '') {
                $loginUrl = 'https://' . $subdomain . '.' . $baseDomain . '/gym/login';
            }
        }

        return response()->view('auth.staff-invitation-expired', [
            'invitation' => $invitation,
            'loginUrl' => $loginUrl,
        ], 410);
    }

    private function syncAcceptedStaffUserToAdmin(User $user): void
    {
        if ((string) config('cluster.node_role', 'admin') !== 'client') {
            return;
        }

        try {
            $result = app(ClusterUserSyncDispatchService::class)->dispatchClientUserUpsert(
                $user->fresh(['gym']) ?? $user
            );

            if (!($result['success'] ?? false)) {
                Log::warning('Staff invitation acceptance user sync to admin failed.', [
                    'user_id' => $user->id,
                    'gym_id' => $user->gym_id,
                    'message' => (string) ($result['message'] ?? 'unknown'),
                    'queued' => (bool) ($result['queued'] ?? false),
                    'job_id' => $result['job_id'] ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Staff invitation acceptance user sync to admin crashed.', [
                'user_id' => $user->id,
                'gym_id' => $user->gym_id,
                'message' => mb_substr($e->getMessage(), 0, 220),
            ]);
        }
    }
}
