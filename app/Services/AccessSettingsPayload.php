<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\KioskLink;
use App\Models\Terminal;
use App\Models\TurnstileEvent;
use App\Models\User;
use App\Support\Settings\GymAccessRules;
use App\Support\Settings\TurnstileRelayConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Settings → Access.
 *
 * Everything that decides whether a door opens: the fingerprint engine, the
 * turnstile relay, the terminals themselves, and the entry rules the kiosk
 * enforces. Every number on the page comes from a record this system already
 * keeps — terminal heartbeats, kiosk licence use, turnstile events and
 * check-ins — or from a live probe of the service being described.
 */
class AccessSettingsPayload
{
    /** A terminal that has not sent a heartbeat in this long is not really there. */
    public const HEARTBEAT_STALE_MINUTES = 5;

    /** A kiosk licence used inside this window is a terminal someone is standing at. */
    private const LICENCE_ACTIVE_MINUTES = 15;

    /** How long a probe result is reused before the page asks the service again. */
    private const PROBE_TTL_SECONDS = 60;

    /** Hours of activity drawn behind each tile and monitor row. */
    private const SERIES_HOURS = 12;

    public const SETTINGS_AUDIT_EVENT = 'access_settings_updated';

    public function __construct(
        private readonly BiometricService $biometric,
        private readonly TurnstileRelayConfig $relayConfig,
        private readonly TurnstileTargetPolicy $relayPolicy,
    ) {}

    /**
     * The whole page.
     *
     * @return array<string, mixed>
     */
    public function build(User $viewer, Gym $gym, bool $refreshProbes = false): array
    {
        $canEdit = $viewer->canManageGym();
        $relayTerminal = $this->relayConfig->terminalFor($gym);
        $relaySettings = $this->relayConfig->settingsFor($relayTerminal);

        return [
            'canEdit' => $canEdit,
            'tabs' => $this->tabs($viewer, $gym),
            'routes' => [
                'overview' => route('settings.index'),
                'update' => route('settings.access.update'),
                'health' => route('settings.access.health'),
                'test' => route('settings.access.test'),
                'terminals' => route('settings.kiosk.links.index'),
                'monitoring' => route('dashboard.monitoring'),
                'integrations' => route('settings.integrations'),
            ],
            'engine' => $this->engineCard($gym, $refreshProbes),
            'relay' => [
                'terminal' => $relayTerminal ? [
                    'id' => (int) $relayTerminal->id,
                    'status' => (string) $relayTerminal->status,
                    'lastHeartbeat' => $this->moment($relayTerminal->last_heartbeat_at),
                ] : null,
                'options' => [
                    'drivers' => [
                        ['value' => 'mqtt_gateway', 'label' => 'MQTT gateway'],
                        ['value' => 'http', 'label' => 'Direct HTTP'],
                    ],
                    'contactModes' => [
                        ['value' => 'normally_open', 'label' => 'Normally open'],
                        ['value' => 'normally_closed', 'label' => 'Normally closed'],
                    ],
                ],
                'gateway' => [
                    ...$this->relayProbe($gym, $refreshProbes),
                    'status' => $this->gatewayStatus($this->relayProbe($gym, $refreshProbes)),
                ],
            ],
            'rules' => $this->ruleFacts($gym),
            'form' => $this->form($gym, $relayTerminal, $relaySettings),
            ...$this->live($gym, $refreshProbes),
        ];
    }

    /**
     * The part that changes while the page is open: the tiles, the monitor and
     * the event feed.
     *
     * @return array<string, mixed>
     */
    public function live(Gym $gym, bool $refreshProbes = false): array
    {
        $gymId = (int) $gym->id;
        $engine = $this->engineProbe($gym, $refreshProbes);
        $gateway = $this->relayProbe($gym, $refreshProbes);
        $terminals = $this->terminalRows($gymId);
        $services = $this->serviceRows($gymId, $engine, $gateway);

        return [
            'tiles' => $this->tiles($gym, $services, $terminals, $engine, $gateway),
            'monitor' => [
                'services' => $services,
                'terminals' => $terminals,
                'types' => $this->monitorTypes($services, $terminals),
                'checkedAt' => $this->moment(now()),
            ],
            'events' => $this->events($gymId),
        ];
    }

    /**
     * The editable values, flat enough to diff for the audit trail.
     *
     * @param  array<string, mixed>|null  $relaySettings
     * @return array<string, mixed>
     */
    public function form(Gym $gym, ?Terminal $relayTerminal = null, ?array $relaySettings = null): array
    {
        $relayTerminal ??= $this->relayConfig->terminalFor($gym);
        $relaySettings ??= $this->relayConfig->settingsFor($relayTerminal);

        return [
            'relay' => [
                'terminal_id' => $relayTerminal?->id,
                'name' => $relayTerminal?->name ?? 'Front turnstile',
                'location' => $relayTerminal?->location ?? '',
                'relay_driver' => $relaySettings['relay_driver'],
                'relay_gateway_url' => $relaySettings['relay_gateway_url'],
                'relay_gateway_token' => $relaySettings['relay_gateway_token'],
                'mqtt_topic_prefix' => $relaySettings['mqtt_topic_prefix'],
                'relay_channel' => $relaySettings['relay_channel'],
                'relay_pulse_ms' => $relaySettings['relay_pulse_ms'],
                'relay_contact_mode' => $relaySettings['relay_contact_mode'],
                'kiosk_terminal_ids' => implode("\n", $relaySettings['kiosk_terminal_ids']),
            ],
            'rules' => [
                'pin_max_attempts' => GymAccessRules::pinMaxAttempts($gym),
                'pin_lockout_minutes' => GymAccessRules::pinLockoutMinutes($gym),
                'allow_guest_checkin' => GymAccessRules::kioskToggle($gym, 'allow_guest_checkin'),
                'registration_fingerprint_precheck' => GymAccessRules::kioskToggle($gym, 'registration_fingerprint_precheck'),
                'registration_require_email_otp' => GymAccessRules::kioskToggle($gym, 'registration_require_email_otp'),
                'registration_collect_photo' => GymAccessRules::kioskToggle($gym, 'registration_collect_photo'),
            ],
        ];
    }

    // ── Probes ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function engineProbe(Gym $gym, bool $refresh = false): array
    {
        $key = 'settings.access.engine_probe.'.$gym->id;

        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember(
            $key,
            now()->addSeconds(self::PROBE_TTL_SECONDS),
            fn (): array => $this->biometric->probeEngine((int) $gym->id)
        );
    }

    /**
     * Whether the relay gateway is answering. Nothing is unlocked — this asks
     * the gateway for its health endpoint and reports what came back.
     *
     * @return array<string, mixed>
     */
    public function relayProbe(Gym $gym, bool $refresh = false): array
    {
        $key = 'settings.access.relay_probe.'.$gym->id;

        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember(
            $key,
            now()->addSeconds(self::PROBE_TTL_SECONDS),
            fn (): array => $this->runRelayProbe($gym)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function runRelayProbe(Gym $gym): array
    {
        $settings = $this->relayConfig->settingsFor($this->relayConfig->terminalFor($gym));
        $driver = (string) $settings['relay_driver'];
        $gatewayUrl = trim((string) $settings['relay_gateway_url']);

        $result = [
            'driver' => $driver,
            'driverLabel' => $driver === 'mqtt_gateway' ? 'MQTT gateway' : 'Direct HTTP',
            'host' => $gatewayUrl !== '' ? (parse_url($gatewayUrl, PHP_URL_HOST) ?: $gatewayUrl) : null,
            'configured' => $gatewayUrl !== '',
            'reachable' => false,
            'blocked' => false,
            'response_ms' => null,
            'message' => 'No relay gateway address is saved yet.',
            'checked_at' => now()->toIso8601String(),
        ];

        if ($driver === 'http') {
            $result['message'] = 'Kiosks talk to the turnstile controller directly, so there is no gateway to check.';

            return $result;
        }

        if ($gatewayUrl === '') {
            return $result;
        }

        try {
            $url = $this->relayPolicy->relayUrl($gatewayUrl, '/health');
        } catch (InvalidArgumentException) {
            $result['blocked'] = true;
            $result['message'] = 'This server is not allowed to reach that gateway address, so it cannot be checked from here.';

            return $result;
        }

        $request = Http::timeout((float) config('turnstile.relay.gateway_timeout', 5))
            ->withOptions(['allow_redirects' => false]);

        $token = trim((string) $settings['relay_gateway_token']);
        if ($token !== '') {
            $request = $request->withToken($token);
        }

        $startedAt = microtime(true);

        try {
            $response = $request->get($url);
        } catch (Throwable $e) {
            Log::warning('Relay gateway probe failed', [
                'gym_id' => $gym->id,
                'error' => $e->getMessage(),
            ]);

            $result['message'] = 'No answer from the gateway. Check that the relay service is running on that machine.';

            return $result;
        }

        $result['response_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

        // A gateway that only implements /unlock still answers — a 404 from the
        // right machine tells us as much about the service being up as a 200.
        $result['reachable'] = $response->status() < 500;
        $result['message'] = $result['reachable']
            ? sprintf('The gateway answered with HTTP %d.', $response->status())
            : sprintf('The gateway is running but answered with HTTP %d.', $response->status());

        return $result;
    }

    // ── Tiles ───────────────────────────────────────────────────────────────

    /**
     * @param  array<int, array<string, mixed>>  $services
     * @param  array<int, array<string, mixed>>  $terminals
     * @param  array<string, mixed>  $engine
     * @param  array<string, mixed>  $gateway
     * @return array<int, array<string, mixed>>
     */
    private function tiles(Gym $gym, array $services, array $terminals, array $engine, array $gateway): array
    {
        $gymId = (int) $gym->id;

        $problems = collect([...$services, ...$terminals])
            ->filter(fn (array $row): bool => in_array($row['status']['tone'], ['red', 'amber'], true))
            ->values();

        $online = collect($terminals)->filter(fn (array $row): bool => $row['status']['tone'] === 'green')->count();
        $total = count($terminals);
        $failedToday = $this->failedEntries($gymId)->whereDate('checked_in_at', today())->count();

        return [
            [
                'key' => 'status',
                'icon' => 'shield',
                'label' => 'Security status',
                'value' => $problems->isEmpty() ? 'All systems healthy' : $problems->count().' need attention',
                'note' => $problems->isEmpty()
                    ? ($failedToday === 0 ? 'No failed entries today' : $this->plural($failedToday, 'failed entry', 'failed entries').' today')
                    : $problems->take(2)->pluck('name')->implode(', '),
                'tone' => $problems->isEmpty() ? 'green' : ($problems->contains(fn (array $row): bool => $row['status']['tone'] === 'red') ? 'red' : 'amber'),
                'series' => $this->hourlySeries($this->failedEntries($gymId), 'checked_in_at'),
                'seriesLabel' => 'Failed entries per hour',
            ],
            [
                'key' => 'terminals',
                'icon' => 'monitor',
                'label' => 'Connected terminals',
                'value' => $total === 0 ? 'None yet' : sprintf('%d / %d online', $online, $total),
                'note' => $total === 0
                    ? 'Add a kiosk or turnstile to see it here'
                    : sprintf('%d%% of your terminals are answering', (int) round(($online / $total) * 100)),
                'tone' => $total === 0 ? 'slate' : ($online === $total ? 'green' : ($online === 0 ? 'red' : 'amber')),
                'series' => $this->hourlySeries($this->successfulEntries($gymId), 'checked_in_at'),
                'seriesLabel' => 'Entries per hour',
            ],
            [
                'key' => 'fingerprint',
                'icon' => 'fingerprint',
                'label' => 'Fingerprint service',
                'value' => $this->engineStatus($engine)['label'],
                'note' => $engine['configured']
                    ? ($engine['host'] ? 'Engine at '.$engine['host'] : $engine['message'])
                    : 'Ask platform support to connect one',
                'tone' => $this->engineStatus($engine)['tone'],
                'series' => $this->hourlySeries($this->successfulEntries($gymId)->where('check_in_method', 'fingerprint'), 'checked_in_at'),
                'seriesLabel' => 'Fingerprint entries per hour',
            ],
            [
                'key' => 'relay',
                'icon' => 'radio',
                'label' => 'Turnstile relay',
                'value' => $this->gatewayStatus($gateway)['label'],
                'note' => $gateway['driver'] === 'http'
                    ? 'Direct HTTP to the controller'
                    : ($gateway['host'] ? 'Gateway at '.$gateway['host'] : $gateway['message']),
                'tone' => $this->gatewayStatus($gateway)['tone'],
                'series' => $this->hourlySeries(
                    TurnstileEvent::query()->where('gym_id', $gymId)->where('event_type', 'unlock_success'),
                    'event_at'
                ),
                'seriesLabel' => 'Turnstile unlocks per hour',
            ],
            [
                'key' => 'checked',
                'icon' => 'activity',
                'label' => 'Last check',
                'value' => 'Just now',
                'note' => $this->moment(now())['long'],
                'tone' => 'blue',
                'series' => [],
                'seriesLabel' => null,
            ],
        ];
    }

    // ── Service and terminal rows ───────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $engine
     * @param  array<string, mixed>  $gateway
     * @return array<int, array<string, mixed>>
     */
    private function serviceRows(int $gymId, array $engine, array $gateway): array
    {
        $fingerprintEntries = $this->successfulEntries($gymId)->where('check_in_method', 'fingerprint');
        $unlocks = TurnstileEvent::query()->where('gym_id', $gymId)->where('event_type', 'unlock_success');

        $lastFingerprint = (clone $fingerprintEntries)->max('checked_in_at');
        $lastUnlock = (clone $unlocks)->max('event_at');

        return [
            [
                'key' => 'service:fingerprint',
                'group' => 'service',
                'name' => 'Fingerprint service',
                'type' => 'biometric',
                'typeLabel' => 'Biometric service',
                'status' => $this->engineStatus($engine),
                'detail' => $engine['message'],
                'response' => $engine['response_ms'] !== null ? $engine['response_ms'].' ms' : null,
                'activity' => [
                    'count' => (clone $fingerprintEntries)->whereDate('checked_in_at', today())->count(),
                    'label' => 'fingerprint entries today',
                    'series' => $this->hourlySeries($fingerprintEntries, 'checked_in_at'),
                ],
                'lastEvent' => $this->moment($lastFingerprint ? Carbon::parse($lastFingerprint) : null),
                'lastCheck' => $this->moment(Carbon::parse($engine['checked_at'])),
                'canTest' => true,
            ],
            [
                'key' => 'service:relay',
                'group' => 'service',
                'name' => 'Turnstile relay gateway',
                'type' => 'gateway',
                'typeLabel' => $gateway['driverLabel'],
                'status' => $this->gatewayStatus($gateway),
                'detail' => $gateway['message'],
                'response' => $gateway['response_ms'] !== null ? $gateway['response_ms'].' ms' : null,
                'activity' => [
                    'count' => (clone $unlocks)->whereDate('event_at', today())->count(),
                    'label' => 'unlocks today',
                    'series' => $this->hourlySeries($unlocks, 'event_at'),
                ],
                'lastEvent' => $this->moment($lastUnlock ? Carbon::parse($lastUnlock) : null),
                'lastCheck' => $this->moment(Carbon::parse($gateway['checked_at'])),
                'canTest' => true,
            ],
        ];
    }

    /**
     * Hardware terminals and kiosk licences, side by side — both are things a
     * gym owner would call a terminal.
     *
     * @return array<int, array<string, mixed>>
     */
    private function terminalRows(int $gymId): array
    {
        $rows = [];

        $terminals = Terminal::query()
            ->where('gym_id', $gymId)
            ->orderBy('device_type')
            ->orderBy('name')
            ->get();

        $unlocksByTerminal = TurnstileEvent::query()
            ->where('gym_id', $gymId)
            ->where('event_at', '>=', now()->subHours(self::SERIES_HOURS))
            ->get(['terminal_id', 'event_at', 'event_type'])
            ->groupBy('terminal_id');

        foreach ($terminals as $terminal) {
            $events = $unlocksByTerminal->get((int) $terminal->id) ?? collect();
            $isTurnstile = $terminal->device_type === 'turnstile_controller';

            $rows[] = [
                'key' => 'terminal:'.$terminal->id,
                'group' => 'terminal',
                'name' => $terminal->name,
                'type' => (string) $terminal->device_type,
                'typeLabel' => $this->deviceLabel((string) $terminal->device_type),
                'location' => $terminal->location,
                'status' => $this->terminalStatus($terminal),
                'detail' => $this->terminalDetail($terminal),
                'response' => null,
                'activity' => $isTurnstile ? [
                    'count' => $events->where('event_type', 'unlock_success')->count(),
                    'label' => 'unlocks in the last '.self::SERIES_HOURS.' hours',
                    'series' => $this->bucketTimestamps($events->pluck('event_at')),
                ] : null,
                'lastEvent' => $this->moment($terminal->last_seen_at),
                'lastCheck' => $this->moment($terminal->last_heartbeat_at),
                'canTest' => false,
            ];
        }

        $licences = KioskLink::query()
            ->where('gym_id', $gymId)
            ->whereNull('revoked_at')
            ->orderBy('type')
            ->get();

        foreach ($licences as $licence) {
            $rows[] = [
                'key' => 'licence:'.$licence->id,
                'group' => 'terminal',
                'name' => $this->licenceLabel($licence),
                'type' => 'licence',
                'typeLabel' => 'Kiosk licence',
                'location' => null,
                'status' => $this->licenceStatus($licence),
                'detail' => $licence->last_used_at
                    ? 'Last opened '.$licence->last_used_at->diffForHumans()
                    : 'This licence has not been opened on a terminal yet.',
                'response' => null,
                'activity' => null,
                'lastEvent' => $this->moment($licence->last_used_at),
                'lastCheck' => $this->moment($licence->last_used_at),
                'canTest' => false,
            ];
        }

        return $rows;
    }

    /**
     * @return array{tone: string, label: string}
     */
    private function terminalStatus(Terminal $terminal): array
    {
        $stale = $terminal->last_heartbeat_at === null
            || $terminal->last_heartbeat_at->lt(now()->subMinutes(self::HEARTBEAT_STALE_MINUTES));

        return match ((string) $terminal->status) {
            'error' => ['tone' => 'red', 'label' => 'Error'],
            'maintenance' => ['tone' => 'slate', 'label' => 'Maintenance'],
            'offline' => ['tone' => 'red', 'label' => 'Offline'],
            'online' => $stale
                ? ['tone' => 'amber', 'label' => 'No heartbeat']
                : ['tone' => 'green', 'label' => 'Online'],
            default => ['tone' => 'slate', 'label' => 'Unknown'],
        };
    }

    private function terminalDetail(Terminal $terminal): string
    {
        if ($terminal->last_heartbeat_at === null) {
            return 'This terminal has never checked in with the server.';
        }

        if ($terminal->last_heartbeat_at->lt(now()->subMinutes(self::HEARTBEAT_STALE_MINUTES))) {
            return 'Last heartbeat '.$terminal->last_heartbeat_at->diffForHumans().'.';
        }

        return 'Heartbeat is current.';
    }

    /**
     * @return array{tone: string, label: string}
     */
    private function licenceStatus(KioskLink $licence): array
    {
        if ($licence->last_used_at === null) {
            return ['tone' => 'slate', 'label' => 'Not used yet'];
        }

        if ($licence->last_used_at->gte(now()->subMinutes(self::LICENCE_ACTIVE_MINUTES))) {
            return ['tone' => 'green', 'label' => 'In use'];
        }

        if ($licence->last_used_at->gte(now()->subDay())) {
            return ['tone' => 'amber', 'label' => 'Idle'];
        }

        return ['tone' => 'slate', 'label' => 'Quiet'];
    }

    private function licenceLabel(KioskLink $licence): string
    {
        $type = match ((string) $licence->type) {
            KioskLink::TYPE_CHECK_IN => 'Check-in terminal',
            KioskLink::TYPE_CHECK_OUT => 'Check-out terminal',
            KioskLink::TYPE_REGISTRATION => 'Registration terminal',
            KioskLink::TYPE_CLASSES => 'Class terminal',
            KioskLink::TYPE_POS => 'Till terminal',
            default => ucfirst(str_replace('_', ' ', (string) $licence->type)).' terminal',
        };

        return $licence->license_tier === KioskLink::TIER_PLUS ? $type.' (Plus)' : $type;
    }

    private function deviceLabel(string $deviceType): string
    {
        return match ($deviceType) {
            'kiosk' => 'Kiosk',
            'turnstile_controller' => 'Turnstile',
            'card_reader' => 'Card reader',
            'biometric_scanner' => 'Fingerprint reader',
            default => ucfirst(str_replace('_', ' ', $deviceType)),
        };
    }

    /**
     * The type filter above the monitor, built from what is actually listed.
     *
     * @param  array<int, array<string, mixed>>  $services
     * @param  array<int, array<string, mixed>>  $terminals
     * @return array<int, array{value: string, label: string}>
     */
    private function monitorTypes(array $services, array $terminals): array
    {
        $types = collect([...$services, ...$terminals])
            ->unique('type')
            ->map(fn (array $row): array => ['value' => $row['type'], 'label' => $row['typeLabel']])
            ->sortBy('label')
            ->values()
            ->all();

        return [['value' => 'all', 'label' => 'All types'], ...$types];
    }

    // ── Engine and gateway status ───────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $engine
     * @return array{tone: string, label: string}
     */
    private function engineStatus(array $engine): array
    {
        if (! $engine['configured']) {
            return ['tone' => 'slate', 'label' => 'Not connected'];
        }

        if (! $engine['reachable']) {
            return ['tone' => 'red', 'label' => 'Unreachable'];
        }

        return $engine['scanner_connected'] === false
            ? ['tone' => 'amber', 'label' => 'No scanner']
            : ['tone' => 'green', 'label' => 'Online'];
    }

    /**
     * @param  array<string, mixed>  $gateway
     * @return array{tone: string, label: string}
     */
    private function gatewayStatus(array $gateway): array
    {
        if ($gateway['driver'] === 'http') {
            return ['tone' => 'slate', 'label' => 'Not in use'];
        }

        if (! $gateway['configured']) {
            return ['tone' => 'slate', 'label' => 'Not set up'];
        }

        if ($gateway['blocked'] ?? false) {
            return ['tone' => 'amber', 'label' => 'Cannot check'];
        }

        return $gateway['reachable']
            ? ['tone' => 'green', 'label' => 'Online']
            : ['tone' => 'red', 'label' => 'No answer'];
    }

    /**
     * The read-only engine card. Keys and secrets are platform-managed, so
     * everything here is shown, never edited. Secrets travel in full because
     * the kiosk operator needs to copy them when setting a machine up; the
     * page keeps them behind a reveal control.
     *
     * @return array<string, mixed>
     */
    private function engineCard(Gym $gym, bool $refresh): array
    {
        $probe = $this->engineProbe($gym, $refresh);
        $stats = $this->biometric->getEnrollmentStats((int) $gym->id);

        $apiKey = trim((string) ($gym->getSetting('biometric.api_key') ?? ''));

        $tunnel = $gym->getSetting('biometric.tunnel', []);
        $tunnel = is_array($tunnel) ? $tunnel : [];
        $tunnelValue = fn (string $key): string => trim((string) data_get($tunnel, $key, ''));

        $engineApiKey = $tunnelValue('fingerprint_engine_api_key') ?: $apiKey;

        $tunnelItems = array_values(array_filter([
            $tunnelValue('hostname') !== '' ? ['label' => 'Hostname', 'value' => $tunnelValue('hostname')] : null,
            $tunnelValue('tunnel_id') !== '' ? ['label' => 'Tunnel ID', 'value' => $tunnelValue('tunnel_id')] : null,
            $tunnelValue('service_url') !== '' ? ['label' => 'Local service URL', 'value' => $tunnelValue('service_url')] : null,
            $tunnelValue('tunnel_token') !== '' ? ['label' => 'Tunnel token', 'value' => $tunnelValue('tunnel_token'), 'secret' => true] : null,
            $engineApiKey !== '' ? ['label' => 'FINGERPRINT_ENGINE_API_KEY', 'value' => $engineApiKey, 'secret' => true] : null,
        ]));

        $tunnelCommands = array_values(array_filter([
            $tunnelValue('install_command') !== '' ? ['label' => 'Service install', 'value' => $tunnelValue('install_command')] : null,
            $tunnelValue('docker_command') !== '' ? ['label' => 'Docker command', 'value' => $tunnelValue('docker_command')] : null,
        ]));

        $hasTunnel = $tunnelValue('hostname') !== ''
            || $tunnelValue('tunnel_id') !== ''
            || $tunnelValue('tunnel_token') !== '';

        return [
            'status' => $this->engineStatus($probe),
            'message' => $probe['message'],
            'fallbackHint' => 'If your fingerprint engine is unreachable, kiosk flows automatically fall back to non-biometric entry.',
            'url' => (string) ($gym->getSetting('biometric.url') ?? ''),
            'apiKey' => $apiKey,
            'cloudflareClientId' => (string) ($gym->getSetting('biometric.cloudflare_access_client_id') ?? ''),
            'cloudflareClientSecret' => trim((string) ($gym->getSetting('biometric.cloudflare_access_client_secret') ?? '')),
            'tunnel' => $hasTunnel ? [
                'title' => 'Cloudflared tunnel',
                'badge' => 'Auto-managed',
                'description' => 'Tunnel credentials and local service details for your fingerprint engine. Set up automatically.',
                'items' => $tunnelItems,
                'commands' => $tunnelCommands,
            ] : null,
            'sdkVersion' => $probe['sdk_version'],
            'responseMs' => $probe['response_ms'],
            'checkedAt' => $this->moment(Carbon::parse($probe['checked_at'])),
            'enrolment' => [
                'enrolled' => (int) $stats['enrolled_members'],
                'total' => (int) $stats['total_members'],
                'percent' => (float) $stats['enrollment_rate'],
            ],
        ];
    }

    // ── Rules ───────────────────────────────────────────────────────────────

    /**
     * What the entry rules mean in practice, counted from what has happened.
     *
     * @return array<string, mixed>
     */
    private function ruleFacts(Gym $gym): array
    {
        $gymId = (int) $gym->id;
        $kioskSettings = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : [];
        $methods = $kioskSettings['check_in_methods'] ?? [];
        $methods = is_array($methods) ? $methods : [];

        $labels = [
            'pin' => 'PIN',
            'qr_code' => 'QR code',
            'fingerprint' => 'Fingerprint',
            'rfid' => 'Card',
        ];

        $enabled = array_values(array_filter(array_map(
            fn (string $key): ?string => $labels[$key] ?? null,
            array_map('strval', $methods)
        )));

        $lockedOutToday = $this->failedEntries($gymId)
            ->whereDate('checked_in_at', today())
            ->where('failure_reason', 'rate_limited')
            ->count();

        $reviews = CheckIn::query()
            ->where('gym_id', $gymId)
            ->where('is_manual_override', true)
            ->where('checked_in_at', '>=', now()->subDays(30))
            ->count();

        return [
            'methods' => $enabled,
            'methodsNote' => $enabled === []
                ? 'No entry method is switched on at gym level, so terminals fall back to their own settings.'
                : 'Each terminal can narrow this list, but not widen it.',
            'fallback' => count($enabled) > 1
                ? 'If one method is unavailable, members can still use '.$this->sentenceList(array_slice($enabled, 1)).'.'
                : 'Only one entry method is on, so there is nothing to fall back to if it fails.',
            'lockedOutToday' => $lockedOutToday,
            'reviews30Days' => $reviews,
            'terminalsUrl' => route('settings.kiosk.links.index'),
        ];
    }

    // ── Events ──────────────────────────────────────────────────────────────

    /**
     * Doors, failed entries and changes to this page, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function events(int $gymId): array
    {
        $rows = collect();

        $turnstileEvents = TurnstileEvent::query()
            ->where('gym_id', $gymId)
            ->whereIn('event_type', ['unlock_failure', 'tailgate_detected', 'emergency_unlock'])
            ->with(['terminal:id,name', 'user:id,first_name,last_name,gym_id'])
            ->orderByDesc('event_at')
            ->limit(15)
            ->get();

        foreach ($turnstileEvents as $event) {
            $rows->push([
                'at' => $event->event_at,
                'event' => match ((string) $event->event_type) {
                    'unlock_failure' => 'Turnstile did not open',
                    'tailgate_detected' => 'Tailgating detected',
                    default => 'Emergency unlock',
                },
                'source' => $event->terminal?->name ?? 'Turnstile',
                'detail' => $event->error_message
                    ?: ($event->user?->full_name ? 'For '.$event->user->full_name : 'No further detail recorded'),
                'severity' => match ((string) $event->event_type) {
                    'unlock_failure' => 'critical',
                    'tailgate_detected' => 'warning',
                    default => 'warning',
                },
            ]);
        }

        $failures = CheckIn::query()
            ->where('gym_id', $gymId)
            ->where('status', 'failed')
            ->where('checked_in_at', '>=', now()->subDays(7))
            ->with(['user:id,first_name,last_name,gym_id'])
            ->orderByDesc('checked_in_at')
            ->limit(15)
            ->get();

        foreach ($failures as $failure) {
            $rows->push([
                'at' => $failure->checked_in_at,
                'event' => $failure->failure_reason_display ?: 'Failed entry',
                'source' => $failure->terminal_id ? 'Terminal '.$failure->terminal_id : $this->methodLabel((string) $failure->check_in_method),
                'detail' => $failure->user?->full_name
                    ?? ($failure->guest_name ?: 'Unknown visitor'),
                'severity' => $failure->failure_reason === 'rate_limited' ? 'critical' : 'warning',
            ]);
        }

        $changes = AuditLog::query()
            ->where('gym_id', $gymId)
            ->where('event', self::SETTINGS_AUDIT_EVENT)
            ->with(['user:id,first_name,last_name,gym_id'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        foreach ($changes as $change) {
            $fields = array_keys(is_array($change->new_values) ? $change->new_values : []);

            $rows->push([
                'at' => $change->created_at,
                'event' => 'Access settings changed',
                'source' => $change->user?->full_name ?? 'Staff',
                'detail' => $fields === []
                    ? 'Saved with no field changes'
                    : $this->sentenceList(array_map(fn (string $field): string => $this->fieldLabel($field), array_slice($fields, 0, 3)))
                        .(count($fields) > 3 ? sprintf(' and %d more', count($fields) - 3) : ''),
                'severity' => 'info',
            ]);
        }

        return $rows
            ->filter(fn (array $row): bool => $row['at'] !== null)
            ->sortByDesc(fn (array $row) => $row['at']->getTimestamp())
            ->take(12)
            ->map(fn (array $row): array => [
                'when' => $this->moment($row['at']),
                'event' => $row['event'],
                'source' => $row['source'],
                'detail' => $row['detail'],
                'severity' => $row['severity'],
            ])
            ->values()
            ->all();
    }

    private function methodLabel(string $method): string
    {
        return match ($method) {
            'pin' => 'PIN entry',
            'fingerprint' => 'Fingerprint',
            'qr_code' => 'QR code',
            'manual' => 'Front desk',
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    private function fieldLabel(string $field): string
    {
        return match ($field) {
            'relay.relay_driver' => 'relay driver',
            'relay.relay_gateway_url' => 'gateway address',
            'relay.relay_gateway_token' => 'gateway token',
            'relay.mqtt_topic_prefix' => 'MQTT topic',
            'relay.relay_channel' => 'relay channel',
            'relay.relay_pulse_ms' => 'unlock hold',
            'relay.relay_contact_mode' => 'contact mode',
            'relay.kiosk_terminal_ids' => 'kiosk terminal IDs',
            'relay.name' => 'turnstile name',
            'relay.location' => 'turnstile location',
            'rules.pin_max_attempts' => 'PIN attempt limit',
            'rules.pin_lockout_minutes' => 'lockout length',
            'rules.allow_guest_checkin' => 'guest entry',
            'rules.registration_fingerprint_precheck' => 'duplicate fingerprint check',
            'rules.registration_require_email_otp' => 'email verification',
            'rules.registration_collect_photo' => 'photo at sign-up',
            default => str_replace(['relay.', 'rules.', '_'], ['', '', ' '], $field),
        };
    }

    // ── Tabs ────────────────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tabs(User $viewer, Gym $gym): array
    {
        $hasPlan = $gym->hasCurrentPlan();
        $planNote = 'Pick a plan in billing to open this.';

        $tabs = [
            ['key' => 'overview', 'label' => 'Overview', 'href' => route('settings.index')],
            ['key' => 'general', 'label' => 'General', 'href' => route('settings.gym')],
            ['key' => 'billing', 'label' => 'Member Payments', 'href' => route('settings.payments')],
            [
                'key' => 'notifications',
                'label' => 'Notifications',
                'href' => route('settings.notifications'),
                'locked' => ! $hasPlan,
                'lockedNote' => $planNote,
            ],
        ];

        if ($viewer->isGymOwner()) {
            $tabs[] = ['key' => 'access', 'label' => 'Access & Security', 'href' => route('settings.access'), 'current' => true];
        }

        $tabs[] = ['key' => 'localization', 'label' => 'Localization', 'href' => route('settings.localization')];
        $tabs[] = [
            'key' => 'system',
            'label' => 'Integrations',
            'href' => route('settings.integrations'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];
        $tabs[] = [
            'key' => 'data',
            'label' => 'Data & Maintenance',
            'href' => route('settings.database-cleanup'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];

        return $tabs;
    }

    // ── Shared ──────────────────────────────────────────────────────────────

    private function successfulEntries(int $gymId): Builder
    {
        return CheckIn::query()->where('gym_id', $gymId)->where('status', 'success');
    }

    private function failedEntries(int $gymId): Builder
    {
        return CheckIn::query()->where('gym_id', $gymId)->where('status', 'failed');
    }

    /**
     * One count per hour for the last twelve hours, oldest first.
     *
     * @return array<int, int>
     */
    private function hourlySeries(Builder $query, string $column): array
    {
        $timestamps = (clone $query)
            ->where($column, '>=', now()->subHours(self::SERIES_HOURS - 1)->startOfHour())
            ->pluck($column);

        return $this->bucketTimestamps($timestamps);
    }

    /**
     * @param  Collection<int, mixed>  $timestamps
     * @return array<int, int>
     */
    private function bucketTimestamps(Collection $timestamps): array
    {
        $start = now()->subHours(self::SERIES_HOURS - 1)->startOfHour();
        $buckets = array_fill(0, self::SERIES_HOURS, 0);

        foreach ($timestamps as $timestamp) {
            if ($timestamp === null) {
                continue;
            }

            $moment = $timestamp instanceof Carbon ? $timestamp : Carbon::parse((string) $timestamp);
            $index = (int) $start->diffInHours($moment, false);

            if ($index >= 0 && $index < self::SERIES_HOURS) {
                $buckets[$index]++;
            }
        }

        return $buckets;
    }

    /**
     * @return array{iso: string|null, short: string, long: string, relative: string}
     */
    private function moment(?Carbon $moment): array
    {
        if (! $moment instanceof Carbon) {
            return ['iso' => null, 'short' => '—', 'long' => 'Never', 'relative' => 'Never'];
        }

        return [
            'iso' => $moment->toIso8601String(),
            'short' => $moment->format('g:i A'),
            'long' => $moment->format('j M Y, g:i A'),
            'relative' => $moment->diffForHumans(),
        ];
    }

    /**
     * @param  array<int, string>  $items
     */
    private function sentenceList(array $items): string
    {
        $items = array_values(array_filter($items));

        if ($items === []) {
            return '';
        }

        if (count($items) === 1) {
            return $items[0];
        }

        $last = array_pop($items);

        return implode(', ', $items).' and '.$last;
    }

    private function plural(int $count, string $singular, string $plural): string
    {
        return $count.' '.($count === 1 ? $singular : $plural);
    }
}
