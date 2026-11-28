<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Services\GymGeneralSettingsPayload;
use App\Services\GymLocalizationSettingsPayload;
use App\Services\TenantContext;
use App\Support\Settings\GymGeneralOptions;
use Illuminate\Cache\TaggableStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Settings → Localization.
 *
 * The gym's default language, the languages members can pick, and how dates,
 * times, numbers and money are written.
 */
class LocalizationController extends Controller
{
    public function __construct(private readonly GymLocalizationSettingsPayload $payload) {}

    public function index(Request $request): View
    {
        $gym = $this->gym($request);

        return view('settings.localization', [
            'localizationSettings' => $this->payload->build($request->user(), $gym),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = $this->gym($request);
        $supported = GymLocalizationSettingsPayload::supportedLocales();

        $validated = $request->validate([
            'locale' => ['required', 'string', Rule::in($supported)],
            // Same rules as the General page, which edits the same columns:
            // real time zones and currency codes only, and the value the gym
            // already has still passes so an older odd one blocks nothing.
            'timezone' => array_values(array_filter([
                'required',
                'string',
                $request->input('timezone') === $gym->timezone ? null : 'timezone',
            ])),
            'currency' => [
                'required',
                'string',
                'size:3',
                Rule::in(array_values(array_unique(array_filter([
                    ...GymGeneralOptions::currencyCodes(),
                    (string) $gym->currency,
                ])))),
            ],
            'preferences' => ['required', 'array'],
            'preferences.date_format' => ['required', 'string', Rule::in(array_keys(GymGeneralOptions::DATE_FORMATS))],
            'preferences.time_format' => ['required', 'string', Rule::in(GymGeneralOptions::TIME_FORMATS)],
            'preferences.week_starts_on' => ['required', 'string', Rule::in(GymGeneralOptions::WEEK_STARTS)],
            'numbers' => ['required', 'array'],
            'numbers.decimal_separator' => ['required', 'string', Rule::in(array_keys(GymLocalizationSettingsPayload::DECIMAL_SEPARATORS))],
            'numbers.thousands_separator' => ['required', 'string', Rule::in(array_keys(GymLocalizationSettingsPayload::THOUSANDS_SEPARATORS))],
            'languages' => ['required', 'array', 'min:1'],
            'languages.*.code' => ['required', 'string', Rule::in($supported)],
            'languages.*.enabled' => ['required', 'boolean'],
        ]);

        $decimalChar = GymLocalizationSettingsPayload::DECIMAL_SEPARATORS[$validated['numbers']['decimal_separator']];
        $thousandsChar = GymLocalizationSettingsPayload::THOUSANDS_SEPARATORS[$validated['numbers']['thousands_separator']];

        if ($decimalChar === $thousandsChar) {
            throw ValidationException::withMessages([
                'numbers.thousands_separator' => 'The decimal and thousands separators cannot be the same character.',
            ]);
        }

        $gym->locale = $validated['locale'];
        $gym->timezone = $validated['timezone'];
        $gym->currency = strtoupper($validated['currency']);

        $settings = is_array($gym->settings) ? $gym->settings : [];

        // Date, time and week-start live with the General page's preferences,
        // so editing them here and there lands in the same place.
        $general = GymGeneralSettingsPayload::general($gym);
        foreach (['date_format', 'time_format', 'week_starts_on'] as $key) {
            $general['preferences'][$key] = $validated['preferences'][$key];
        }
        data_set($settings, 'general', $general);

        $languages = [];
        foreach ($validated['languages'] as $row) {
            $languages[(string) $row['code']] = (bool) $row['enabled'];
        }
        // The default language is always offered.
        $languages[$validated['locale']] = true;

        data_set($settings, 'localization', [
            'languages' => $languages,
            'numbers' => [
                'decimal_separator' => $validated['numbers']['decimal_separator'],
                'thousands_separator' => $validated['numbers']['thousands_separator'],
            ],
        ]);

        $gym->settings = $settings;
        $gym->save();

        if ($gym->wasChanged('timezone')) {
            // Apply the new timezone immediately for this request lifecycle,
            // and drop the "today/this week" aggregates it invalidates.
            TenantContext::applyGymTimezone($gym->timezone);

            // Only this gym's reporting keys: a whole-store flush on a file or
            // database cache also wiped every rate-limit counter (PIN lockouts,
            // login throttles) and pending signup codes, for every gym.
            \App\Support\GymReportingCache::forgetForGym((int) $gym->id, ['reporting', 'dashboard']);
        }

        return response()->json([
            'message' => 'Localization settings saved.',
            'settings' => $this->payload->build($request->user(), $gym->fresh()),
        ]);
    }

    private function gym(Request $request): Gym
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        return Gym::findOrFail($request->user()->gym_id);
    }
}
