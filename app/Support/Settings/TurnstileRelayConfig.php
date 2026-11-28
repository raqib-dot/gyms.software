<?php

namespace App\Support\Settings;

use App\Models\Gym;
use App\Models\Terminal;

/**
 * The turnstile relay settings that live on a `turnstile_controller` terminal.
 *
 * Two screens write these — Settings → Access and the older terminal setup
 * form — so the defaults, the clamps and the "which terminal is the relay"
 * question are answered in one place.
 */
class TurnstileRelayConfig
{
    public const DRIVERS = ['mqtt_gateway', 'http'];

    public const CONTACT_MODES = ['normally_open', 'normally_closed'];

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            'relay_driver' => 'mqtt_gateway',
            'relay_gateway_url' => config('turnstile.relay.gateway_url') ?: 'http://127.0.0.1:8787',
            'relay_gateway_endpoint' => config('turnstile.relay.gateway_endpoint', '/unlock'),
            // No made-up default. The kiosk-service gateway listens on the gym's LAN, and a
            // prefilled "change-me" that matched the example .env worked, so nobody changed
            // it and anyone on that network could open the turnstile. The gateway now refuses
            // that value, and an empty one here says plainly that it still needs setting.
            'relay_gateway_token' => (string) (config('turnstile.relay.gateway_token') ?: ''),
            'mqtt_topic_prefix' => config('turnstile.relay.mqtt_topic_prefix', '/dingtian/relay100'),
            'relay_channel' => (int) config('turnstile.relay.channel', 1),
            'relay_pulse_ms' => (int) config('turnstile.relay.pulse_ms', 1000),
            'relay_contact_mode' => config('turnstile.relay.contact_mode', 'normally_open'),
            'kiosk_terminal_ids' => ['front-kiosk-1'],
            'default_for_kiosk' => true,
        ];
    }

    /**
     * The terminal the kiosks unlock through: the one marked as the default,
     * or the first turnstile controller this gym has.
     */
    public function terminalFor(Gym $gym): ?Terminal
    {
        return Terminal::query()
            ->where('gym_id', (int) $gym->id)
            ->where('device_type', 'turnstile_controller')
            ->get()
            ->sortByDesc(fn (Terminal $terminal): bool => (bool) $terminal->getSetting('default_for_kiosk', false))
            ->values()
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function settingsFor(?Terminal $terminal): array
    {
        $existing = is_array($terminal?->settings) ? $terminal->settings : [];

        return $this->normalize(array_merge($this->defaults(), $existing));
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function normalize(array $settings): array
    {
        $driver = (string) ($settings['relay_driver'] ?? 'mqtt_gateway');
        if (! in_array($driver, self::DRIVERS, true)) {
            $driver = 'mqtt_gateway';
        }

        $contactMode = (string) ($settings['relay_contact_mode'] ?? 'normally_open');
        if (! in_array($contactMode, self::CONTACT_MODES, true)) {
            $contactMode = 'normally_open';
        }

        $topicPrefix = trim((string) ($settings['mqtt_topic_prefix'] ?? '/dingtian/relay100'));
        $topicPrefix = $topicPrefix === '' ? '/dingtian/relay100' : '/'.trim($topicPrefix, '/');

        return [
            'relay_driver' => $driver,
            'relay_gateway_url' => trim((string) ($settings['relay_gateway_url'] ?? 'http://127.0.0.1:8787')),
            'relay_gateway_endpoint' => trim((string) ($settings['relay_gateway_endpoint'] ?? '/unlock')) ?: '/unlock',
            'relay_gateway_token' => (string) ($settings['relay_gateway_token'] ?? ''),
            'mqtt_topic_prefix' => $topicPrefix,
            'relay_channel' => max(1, min(32, (int) ($settings['relay_channel'] ?? 1))),
            'relay_pulse_ms' => max(100, min(10000, (int) ($settings['relay_pulse_ms'] ?? 1000))),
            'relay_contact_mode' => $contactMode,
            'kiosk_terminal_ids' => $this->normalizeTerminalIds($settings['kiosk_terminal_ids'] ?? ['front-kiosk-1']),
            'default_for_kiosk' => (bool) ($settings['default_for_kiosk'] ?? true),
        ];
    }

    /**
     * @return array<int, string>
     */
    public function normalizeTerminalIds(mixed $value): array
    {
        $rawValues = is_array($value)
            ? $value
            : (preg_split('/[\s,]+/', (string) $value) ?: []);

        $ids = [];
        foreach ($rawValues as $rawValue) {
            $id = trim((string) $rawValue);
            if ($id === '') {
                continue;
            }

            $ids[$id] = $id;
        }

        return array_values($ids) ?: ['front-kiosk-1'];
    }

    /**
     * Write the relay settings to a terminal, creating one if this gym has no
     * turnstile controller yet, and make sure it is the only default.
     *
     * @param  array<string, mixed>  $settings
     */
    public function save(Gym $gym, ?Terminal $terminal, string $name, ?string $location, array $settings): Terminal
    {
        $settings = $this->normalize($settings);

        $attributes = [
            'gym_id' => (int) $gym->id,
            'name' => trim($name) !== '' ? trim($name) : 'Front turnstile',
            'location' => trim((string) $location) === '' ? null : trim((string) $location),
            'device_type' => 'turnstile_controller',
            'status' => $terminal?->status ?: 'online',
            'capabilities' => array_values(array_unique(array_merge($terminal?->capabilities ?? [], ['relay', 'mqtt']))),
            // The unlock command reads `unlock_duration` on the HTTP driver and
            // `relay_pulse_ms` on the gateway driver. One field on the page
            // sets both, so a door held for a second is held for a second
            // whichever driver ends up sending the pulse.
            'settings' => array_merge(
                is_array($terminal?->settings) ? $terminal->settings : [],
                $settings,
                ['unlock_duration' => $settings['relay_pulse_ms']],
            ),
            'last_seen_at' => $terminal?->last_seen_at ?? now(),
            'last_heartbeat_at' => $terminal?->last_heartbeat_at ?? now(),
        ];

        if ($terminal) {
            $terminal->forceFill($attributes)->save();
        } else {
            $terminal = Terminal::query()->create($attributes);
        }

        Terminal::query()
            ->where('gym_id', (int) $gym->id)
            ->where('device_type', 'turnstile_controller')
            ->where('id', '!=', (int) $terminal->id)
            ->get()
            ->each(function (Terminal $otherTerminal): void {
                $otherSettings = is_array($otherTerminal->settings) ? $otherTerminal->settings : [];
                if (! (bool) ($otherSettings['default_for_kiosk'] ?? false)) {
                    return;
                }

                $otherSettings['default_for_kiosk'] = false;
                $otherTerminal->forceFill(['settings' => $otherSettings])->save();
            });

        return $terminal;
    }
}
