<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\KioskLink;
use App\Models\Terminal;
use App\Rules\AllowedTurnstileRelayUrl;
use App\Services\AccessSettingsPayload;
use App\Support\Settings\GymAccessRules;
use App\Support\Settings\TurnstileRelayConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Settings → Access.
 *
 * The hardware that lets members in — terminals, the fingerprint engine and
 * the turnstile relay — plus the entry rules the kiosk enforces.
 */
class AccessController extends Controller
{
    public function __construct(
        private readonly AccessSettingsPayload $payload,
        private readonly TurnstileRelayConfig $relayConfig,
    ) {}

    public function index(Request $request): View
    {
        $gym = $this->gym($request);

        return view('settings.access', [
            'accessSettings' => $this->payload->build($request->user(), $gym),
        ]);
    }

    /**
     * The live slice, for the monitor's refresh button and its auto-refresh.
     */
    public function health(Request $request): JsonResponse
    {
        $gym = $this->gym($request);

        return response()->json($this->payload->live($gym, $request->boolean('probe')));
    }

    /**
     * Ask the fingerprint engine and the relay gateway whether they are there.
     * Nothing is unlocked and no member is touched.
     */
    public function test(Request $request): JsonResponse
    {
        $gym = $this->gym($request);

        $engine = $this->payload->engineProbe($gym, true);
        $gateway = $this->payload->relayProbe($gym, true);

        $results = [
            [
                'key' => 'fingerprint',
                'label' => 'Fingerprint service',
                'ok' => (bool) $engine['reachable'],
                'message' => (string) $engine['message'],
            ],
            [
                'key' => 'relay',
                'label' => 'Turnstile relay gateway',
                'ok' => $gateway['driver'] === 'http' ? true : (bool) $gateway['reachable'],
                'message' => (string) $gateway['message'],
            ],
        ];

        $failed = count(array_filter($results, static fn (array $row): bool => ! $row['ok']));

        return response()->json([
            'message' => $failed === 0
                ? 'Both services answered.'
                : sprintf('%d of %d services did not answer.', $failed, count($results)),
            'results' => $results,
            ...$this->payload->live($gym),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        $gym = $this->gym($request);
        $data = $this->validated($request, $gym);

        $before = $this->payload->form($gym);

        $terminal = $this->relayTerminal($gym, $data['relay']['terminal_id'] ?? null);

        $this->relayConfig->save(
            $gym,
            $terminal,
            (string) $data['relay']['name'],
            $data['relay']['location'] ?? null,
            array_merge($this->relayConfig->defaults(), [
                'relay_driver' => $data['relay']['relay_driver'],
                'relay_gateway_url' => $data['relay']['relay_gateway_url'],
                'relay_gateway_token' => $data['relay']['relay_gateway_token'],
                'mqtt_topic_prefix' => $data['relay']['mqtt_topic_prefix'],
                'relay_channel' => $data['relay']['relay_channel'],
                'relay_pulse_ms' => $data['relay']['relay_pulse_ms'],
                'relay_contact_mode' => $data['relay']['relay_contact_mode'],
                'kiosk_terminal_ids' => $data['relay']['kiosk_terminal_ids'],
                'default_for_kiosk' => true,
            ])
        );

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'access.pin_lockout.max_attempts', $data['rules']['pin_max_attempts']);
        data_set($settings, 'access.pin_lockout.minutes', $data['rules']['pin_lockout_minutes']);

        // The four toggles below are terminal behaviour and already live with
        // the rest of the kiosk settings, so they are written where the kiosk
        // reads them rather than copied somewhere new.
        $kiosk = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : [];
        $changed = [];
        foreach (array_keys(GymAccessRules::KIOSK_TOGGLES) as $key) {
            $value = (bool) $data['rules'][$key];
            if ($value !== GymAccessRules::kioskToggle($gym, $key)) {
                $changed[$key] = $value;
            }
            $kiosk[$key] = $value;
        }

        // Before the gym row, so a save that fails part-way still counts the
        // switch as changed when it is tried again.
        $this->applyToTerminals($gym, $changed);

        $gym->forceFill([
            'settings' => $settings,
            'kiosk_settings' => $kiosk,
        ])->save();

        $gym = $gym->fresh();
        $this->recordChange($request, $gym, $before, $this->payload->form($gym));

        return response()->json([
            'message' => 'Access settings saved.',
            'settings' => $this->payload->build($request->user(), $gym, true),
        ]);
    }

    // ── Validation ──────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, Gym $gym): array
    {
        // An address already on file is left alone, even if this server would
        // not be allowed to reach it today. Otherwise one stale gateway URL
        // would block every other setting on the page from being saved.
        $stored = trim((string) $this->relayConfig->settingsFor($this->relayConfig->terminalFor($gym))['relay_gateway_url']);
        $submitted = $request->input('relay.relay_gateway_url');
        $submitted = is_string($submitted) ? trim($submitted) : '';

        $urlRules = ['nullable', 'url', 'max:255'];
        if ($submitted !== '' && $submitted !== $stored) {
            $urlRules[] = app(AllowedTurnstileRelayUrl::class);
        }

        $validated = $request->validate([
            'relay.terminal_id' => ['nullable', 'integer'],
            'relay.name' => ['required', 'string', 'max:120'],
            'relay.location' => ['nullable', 'string', 'max:120'],
            'relay.relay_driver' => ['required', Rule::in(TurnstileRelayConfig::DRIVERS)],
            'relay.relay_gateway_url' => $urlRules,
            'relay.relay_gateway_token' => ['nullable', 'string', 'max:500'],
            'relay.mqtt_topic_prefix' => ['nullable', 'string', 'max:255'],
            'relay.relay_channel' => ['required', 'integer', 'min:1', 'max:32'],
            'relay.relay_pulse_ms' => ['required', 'integer', 'min:100', 'max:10000'],
            'relay.relay_contact_mode' => ['required', Rule::in(TurnstileRelayConfig::CONTACT_MODES)],
            'relay.kiosk_terminal_ids' => ['nullable', 'string', 'max:2000'],

            'rules.pin_max_attempts' => [
                'required', 'integer',
                'min:'.GymAccessRules::MIN_PIN_MAX_ATTEMPTS,
                'max:'.GymAccessRules::MAX_PIN_MAX_ATTEMPTS,
            ],
            'rules.pin_lockout_minutes' => [
                'required', 'integer',
                'min:'.GymAccessRules::MIN_PIN_LOCKOUT_MINUTES,
                'max:'.GymAccessRules::MAX_PIN_LOCKOUT_MINUTES,
            ],
            'rules.allow_guest_checkin' => ['required', 'boolean'],
            'rules.registration_fingerprint_precheck' => ['required', 'boolean'],
            'rules.registration_require_email_otp' => ['required', 'boolean'],
            'rules.registration_collect_photo' => ['required', 'boolean'],
        ], [
            'relay.relay_pulse_ms.min' => 'A pulse under 100ms is too short for the relay to act on.',
            'relay.relay_pulse_ms.max' => 'Holding the door for more than 10 seconds is not allowed here.',
        ]);

        $validated['relay']['relay_gateway_url'] = trim((string) ($validated['relay']['relay_gateway_url'] ?? ''))
            ?: 'http://127.0.0.1:8787';
        $validated['relay']['relay_gateway_token'] = (string) ($validated['relay']['relay_gateway_token'] ?? '');
        $validated['relay']['mqtt_topic_prefix'] = trim((string) ($validated['relay']['mqtt_topic_prefix'] ?? ''))
            ?: '/dingtian/relay100';
        $validated['relay']['kiosk_terminal_ids'] = (string) ($validated['relay']['kiosk_terminal_ids'] ?? '');

        // The page posts a form, so every value arrives as a string. They are
        // typed here rather than on the way out, so what lands in the gym row
        // is typed for anything else that reads it.
        foreach (array_keys(GymAccessRules::KIOSK_TOGGLES) as $key) {
            $validated['rules'][$key] = filter_var($validated['rules'][$key], FILTER_VALIDATE_BOOLEAN);
        }

        foreach (['pin_max_attempts', 'pin_lockout_minutes'] as $key) {
            $validated['rules'][$key] = (int) $validated['rules'][$key];
        }

        foreach (['relay_channel', 'relay_pulse_ms'] as $key) {
            $validated['relay'][$key] = (int) $validated['relay'][$key];
        }

        return $validated;
    }

    /**
     * Every licence is issued with its own copy of these switches, and the
     * kiosk reads that copy before the gym's. Saved to the gym alone, a change
     * made on this page reached only the terminals issued after it. So each
     * switch that was changed is written onto every terminal holding a copy.
     * A switch left as it was is not, which keeps a terminal that was set
     * differently on the Terminals page the way its owner left it.
     *
     * @param  array<string, bool>  $changed
     */
    private function applyToTerminals(Gym $gym, array $changed): void
    {
        if ($changed === []) {
            return;
        }

        KioskLink::query()
            ->where('gym_id', (int) $gym->id)
            ->whereNull('revoked_at')
            ->get()
            ->each(function (KioskLink $link) use ($changed): void {
                $settings = is_array($link->settings) ? $link->settings : [];
                $next = array_merge($settings, array_intersect_key($changed, $settings));

                if ($next !== $settings) {
                    $link->forceFill(['settings' => $next])->save();
                }
            });
    }

    private function relayTerminal(Gym $gym, mixed $terminalId): ?Terminal
    {
        $terminalId = (int) $terminalId;

        $terminal = $terminalId > 0
            ? Terminal::query()
                ->where('gym_id', (int) $gym->id)
                ->where('device_type', 'turnstile_controller')
                ->where('id', $terminalId)
                ->first()
            : null;

        return $terminal ?? $this->relayConfig->terminalFor($gym);
    }

    // ── Shared ──────────────────────────────────────────────────────────────

    /**
     * Leave a trail of what changed, so the events table on the page can show
     * who last touched these settings.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function recordChange(Request $request, Gym $gym, array $before, array $after): void
    {
        $flatBefore = $this->flatten($before);
        $flatAfter = $this->flatten($after);

        $changed = array_keys(array_diff_assoc(
            array_map(static fn ($value): string => json_encode($value) ?: '', $flatAfter),
            array_map(static fn ($value): string => json_encode($value) ?: '', $flatBefore),
        ));

        if ($changed === []) {
            return;
        }

        // The gateway token is a secret; that it changed is worth recording,
        // what it changed to is not.
        $redact = static function (array $values) use ($changed): array {
            $kept = array_intersect_key($values, array_flip($changed));

            if (array_key_exists('relay.relay_gateway_token', $kept)) {
                $kept['relay.relay_gateway_token'] = '[redacted]';
            }

            return $kept;
        };

        AuditLog::create([
            'gym_id' => $gym->id,
            'user_id' => $request->user()->id,
            'auditable_type' => Gym::class,
            'auditable_id' => $gym->id,
            'event' => AccessSettingsPayload::SETTINGS_AUDIT_EVENT,
            'old_values' => $redact($flatBefore),
            'new_values' => $redact($flatAfter),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'url' => $request->fullUrl(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $flat += $this->flatten($value, $path);

                continue;
            }

            $flat[$path] = $value;
        }

        return $flat;
    }

    private function gym(Request $request): Gym
    {
        if (! $request->user()->canManageGym()) {
            abort(403);
        }

        return Gym::findOrFail($request->user()->gym_id);
    }
}
