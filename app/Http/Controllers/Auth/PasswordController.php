<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\ClusterSessionLogoutService;
use App\Services\RemoteGymOwnerPasswordSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(
        Request $request,
        RemoteGymOwnerPasswordSyncService $passwordSync,
        ClusterSessionLogoutService $sessionLogout,
    ): RedirectResponse {
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['bail', 'required', 'string', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();
        $previousPasswordHash = (string) ($user->getAttributes()['password'] ?? '');
        $previousMustChange = (bool) ($user->must_change_password ?? false);

        $user->update([
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
        ]);

        $syncResult = $passwordSync->syncFromAdminNode($user->fresh(), (string) $validated['password']);
        if (!($syncResult['success'] ?? false)) {
            if ($previousPasswordHash !== '') {
                $user->forceFill([
                    'password' => $previousPasswordHash,
                    'must_change_password' => $previousMustChange,
                ])->save();
            }

            return back()->withErrors([
                'password' => 'Password could not be synced to the hosting node. Please retry.',
            ], 'updatePassword');
        }

        // Changing the password is how people shut out someone who knows the
        // old one, so that person's sessions and "remember me" cookie end now.
        $sessionLogout->signOutOtherDevices($request, $user);

        return back()->with('status', 'password-updated');
    }
}
