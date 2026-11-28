<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\ClientIp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A member of staff sets their own till PIN, on their profile page.
 *
 * The till asks for this PIN to open a shift, and a manager types theirs to
 * approve a discount or a refund at the counter. Nothing used to set it, so
 * no shift could be opened and no approval could be given.
 *
 * Only the person themselves sets it, and only with their account password.
 * A manager setting a PIN for somebody else would know it, and could then put
 * their own approvals under that person's name. Somebody who has forgotten
 * their PIN sets a new one here: it is hashed and never shown again.
 */
class TillPinController extends Controller
{
    /** The till's shift keypad takes up to six digits. */
    private const MIN_DIGITS = 4;

    private const MAX_DIGITS = 6;

    /** Saves allowed per person per hour. */
    private const MAX_SAVES_PER_HOUR = 10;

    /**
     * Saves an owner or manager gets per day once their PIN is checked
     * against their colleagues'.
     *
     * "Pick a different PIN" tells them a colleague already has the PIN they
     * typed. Every save that gets as far as that check counts, whether the
     * answer was yes or no: somebody working through the PINs one by one
     * sees nothing but ordinary saves until the one that hits. At five a day,
     * trying every 4-digit PIN takes over five years. The more managers a gym
     * has, the sooner one of them would be hit, so each hit is also written
     * to the audit trail for the owner. A manager setting or changing their
     * own PIN needs one or two saves.
     */
    private const MAX_APPROVER_SAVES_PER_DAY = 5;

    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! Gate::forUser($user)->allows('process-epos') || ! $user->isStaff()) {
            abort(403);
        }

        // The check below that a manager's PIN is not already a colleague's
        // answers yes or no, so it must not be something a person can ask
        // thousands of times.
        $throttleKey = 'till-pin:set:'.(int) $user->id;
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_SAVES_PER_HOUR)) {
            throw ValidationException::withMessages([
                'till_pin' => 'You have changed your till PIN too many times. Try again in an hour.',
            ])->errorBag('tillPin');
        }
        RateLimiter::hit($throttleKey, 3600);

        $validated = $request->validateWithBag('tillPin', [
            'till_pin_password' => ['bail', 'required', 'string', 'current_password'],
            'till_pin' => ['required', 'string', 'regex:/^\d{'.self::MIN_DIGITS.','.self::MAX_DIGITS.'}$/', 'confirmed'],
        ], [
            'till_pin_password.required' => 'Enter your account password.',
            'till_pin_password.string' => 'Enter your account password.',
            'till_pin_password.current_password' => 'That password is not right.',
            'till_pin.required' => 'Enter a till PIN.',
            'till_pin.regex' => 'A till PIN is 4 to 6 numbers.',
            'till_pin.confirmed' => 'The two PINs do not match.',
        ]);

        $pin = (string) $validated['till_pin'];

        if ($this->easyToGuess($pin)) {
            throw ValidationException::withMessages([
                'till_pin' => 'Pick a PIN that is harder to guess than 1234 or 1111.',
            ])->errorBag('tillPin');
        }

        // Two managers on one PIN would leave the till unable to say which of
        // them approved a refund.
        if ($this->approvesAtTheTill($user)) {
            $dailyKey = 'till-pin:approver-daily:'.(int) $user->id;

            // Checked and counted before the PIN is compared, so once the
            // day's saves are used up nothing more can be learned from this
            // form, and a save that finds no clash uses one up as well.
            if (RateLimiter::tooManyAttempts($dailyKey, self::MAX_APPROVER_SAVES_PER_DAY)) {
                throw ValidationException::withMessages([
                    'till_pin' => 'You have changed your till PIN too many times today. Try again tomorrow.',
                ])->errorBag('tillPin');
            }
            RateLimiter::hit($dailyKey, 86400);

            if ($this->sharedWithAnotherManager($user, $pin)) {
                // Written down so the owner can see if somebody keeps trying
                // PINs that belong to other managers. The PIN itself is not.
                AuditLog::create([
                    'gym_id' => $user->gym_id ? (int) $user->gym_id : null,
                    'user_id' => (int) $user->id,
                    'auditable_type' => User::class,
                    'auditable_id' => (int) $user->id,
                    'event' => 'till_pin_clash',
                    'new_values' => ['refused_at' => now()->toIso8601String()],
                    'ip_address' => Str::limit((string) (ClientIp::forRequest($request)->address ?? ''), 45, ''),
                    'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
                    'url' => Str::limit($request->fullUrl(), 500, ''),
                ]);

                throw ValidationException::withMessages([
                    'till_pin' => 'Pick a different PIN.',
                ])->errorBag('tillPin');
            }
        }

        $hadPin = (string) ($user->till_pin_hash ?? '') !== '';

        $user->forceFill([
            'till_pin_hash' => Hash::make($pin),
            'till_pin_set_at' => now(),
        ])->save();

        AuditLog::create([
            'gym_id' => $user->gym_id ? (int) $user->gym_id : null,
            'user_id' => (int) $user->id,
            'auditable_type' => User::class,
            'auditable_id' => (int) $user->id,
            'event' => $hadPin ? 'till_pin_changed' : 'till_pin_set',
            'new_values' => ['till_pin_set_at' => now()->toIso8601String()],
            'ip_address' => Str::limit((string) (ClientIp::forRequest($request)->address ?? ''), 45, ''),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'url' => Str::limit($request->fullUrl(), 500, ''),
        ]);

        return redirect()
            ->to(route('profile.index').'#till-pin')
            ->with('success', $hadPin ? 'Your till PIN has been changed.' : 'Your till PIN is set. Use it to open a shift on the till.');
    }

    /**
     * The same digit over and over, or a straight run up or down.
     */
    private function easyToGuess(string $pin): bool
    {
        if (count(array_unique(str_split($pin))) === 1) {
            return true;
        }

        $up = true;
        $down = true;
        for ($i = 1, $n = strlen($pin); $i < $n; $i++) {
            $step = (int) $pin[$i] - (int) $pin[$i - 1];
            $up = $up && $step === 1;
            $down = $down && $step === -1;
        }

        return $up || $down;
    }

    private function approvesAtTheTill(User $user): bool
    {
        return in_array((string) $user->role, [User::ROLE_GYM_OWNER, User::ROLE_GYM_MANAGER], true);
    }

    /**
     * Whether another owner or manager at this gym already uses this PIN. The
     * PINs are hashed, so each one has to be checked in turn.
     */
    private function sharedWithAnotherManager(User $user, string $pin): bool
    {
        if (! $user->gym_id) {
            return false;
        }

        $others = User::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $user->gym_id)
            ->whereKeyNot($user->getKey())
            ->whereIn('role', [User::ROLE_GYM_OWNER, User::ROLE_GYM_MANAGER])
            ->whereNotNull('till_pin_hash')
            ->limit(50)
            ->pluck('till_pin_hash');

        foreach ($others as $hash) {
            if (Hash::check($pin, (string) $hash)) {
                return true;
            }
        }

        return false;
    }
}
