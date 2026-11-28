<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Services\ReachMailcastSetupService;
use App\Support\EmailConsent;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        if (!Schema::hasColumn('users', 'approved_at')) {
            return back()->withErrors([
                'email' => 'System is not ready yet. Please run: php artisan migrate',
            ]);
        }

        $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users')->whereNull('deleted_at')],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'gym_name' => ['required', 'string', 'max:255'],
            'transactional_consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
        ]);

        // Create gym first
        $gym = Gym::create([
            'name' => $request->gym_name,
            'email' => $request->email,
            'slug' => \Str::slug($request->gym_name) . '-' . \Str::random(6),
            // New signups start with no plan; they can purchase the trial from Billing.
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'pending_server_node_id' => ServerNode::findBestDefaultForTenant()?->id,
        ]);

        // Create user as gym owner
        $user = User::create([
            'gym_id' => $gym->id,
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => 'gym_owner',
            'is_active' => false,
            'approved_at' => null,
            'approved_by' => null,
            'notification_preferences' => EmailConsent::mergePreferences(
                existing: [],
                transactional: true,
                marketing: $request->boolean('marketing_consent'),
                source: 'gym_signup',
            ),
        ]);

        $mailcastSetup = app(ReachMailcastSetupService::class)
            ->provisionForGym($gym, (int) $user->id);
        $mailcastWarnings = array_values(array_filter((array) ($mailcastSetup['warnings'] ?? [])));

        event(new Registered($user));

        $redirect = redirect()->route('gym.login')
            ->with('success', 'Thanks for signing up! Your account is awaiting system admin approval.');

        if ($mailcastWarnings !== []) {
            $redirect->with('warning', implode(' ', $mailcastWarnings));
        }

        return $redirect;
    }
}
