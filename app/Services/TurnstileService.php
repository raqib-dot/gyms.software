<?php

namespace App\Services;

use App\Models\Terminal;
use App\Models\TurnstileEvent;
use App\Models\CheckIn;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class TurnstileService
{
    public function __construct(private readonly TurnstileTargetPolicy $targetPolicy)
    {
    }

    /**
     * Request turnstile to unlock for member entry.
     */
    public function requestUnlock(int $gymId, int $terminalId, ?int $userId = null, ?int $checkInId = null): bool
    {
        $terminal = Terminal::find($terminalId);

        if (!$terminal || !$terminal->isOnline()) {
            Log::warning('Turnstile unlock request failed: Terminal offline', [
                'terminal_id' => $terminalId,
                'user_id' => $userId,
            ]);

            TurnstileEvent::logUnlockFailure($gymId, $terminalId, $userId, 'Terminal offline');
            return false;
        }

        // Log the unlock request
        $requestEvent = TurnstileEvent::logUnlockRequest($gymId, $terminalId, $userId, $checkInId);

        try {
            // Send unlock command to terminal
            $success = $this->sendUnlockCommand($terminal);

            if ($success) {
                TurnstileEvent::logUnlockSuccess($gymId, $terminalId, $userId, $checkInId);
                return true;
            } else {
                TurnstileEvent::logUnlockFailure($gymId, $terminalId, $userId, 'Unlock command failed');
                return false;
            }
        } catch (\Exception $e) {
            Log::error('Turnstile unlock error', [
                'terminal_id' => $terminalId,
                'error' => $e->getMessage(),
            ]);

            TurnstileEvent::logUnlockFailure($gymId, $terminalId, $userId, $e->getMessage());
            return false;
        }
    }

    /**
     * Send unlock command to physical turnstile controller.
     */
    protected function sendUnlockCommand(Terminal $terminal): bool
    {
        $driver = (string) $terminal->getSetting('relay_driver', config('turnstile.relay.driver', 'http'));

        if ($driver === 'mqtt_gateway') {
            return $this->sendMqttGatewayUnlockCommand($terminal);
        }

        if (!$terminal->ip_address) {
            // For development/testing without real hardware
            Log::info('Turnstile unlock simulated (no IP configured)', ['terminal' => $terminal->id]);
            return true;
        }

        $timeout = $terminal->getSetting('unlock_timeout', 5);
        $endpoint = $terminal->getSetting('unlock_endpoint', '/api/unlock');

        try {
            $url = $this->targetPolicy->directUrl((string) $terminal->ip_address, (string) $endpoint);
            $response = Http::timeout($timeout)
                ->withOptions(['allow_redirects' => false])
                ->post($url, [
                    'action' => 'unlock',
                    'duration' => $terminal->getSetting('unlock_duration', 3000), // milliseconds
                ]);

            return $response->successful();
        } catch (InvalidArgumentException $e) {
            Log::warning('Turnstile target rejected', [
                'terminal' => $terminal->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        } catch (\Exception $e) {
            Log::error('Failed to communicate with turnstile', [
                'terminal' => $terminal->id,
                'ip' => $terminal->ip_address,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Ask the local relay gateway to pulse a Dingtian MQTT dry-contact relay.
     */
    protected function sendMqttGatewayUnlockCommand(Terminal $terminal): bool
    {
        $gatewayUrl = trim((string) $terminal->getSetting('relay_gateway_url', config('turnstile.relay.gateway_url')));

        if ($gatewayUrl === '') {
            Log::warning('MQTT relay gateway URL is not configured', ['terminal' => $terminal->id]);
            return false;
        }

        $endpoint = (string) $terminal->getSetting('relay_gateway_endpoint', config('turnstile.relay.gateway_endpoint', '/unlock'));
        try {
            $url = $this->targetPolicy->relayUrl($gatewayUrl, $endpoint);
        } catch (InvalidArgumentException $e) {
            Log::warning('Turnstile relay target rejected', [
                'terminal' => $terminal->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $channel = max(1, (int) $terminal->getSetting('relay_channel', config('turnstile.relay.channel', 1)));
        $pulseMs = max(100, (int) $terminal->getSetting('relay_pulse_ms', config('turnstile.relay.pulse_ms', 1000)));
        $contactMode = (string) $terminal->getSetting('relay_contact_mode', config('turnstile.relay.contact_mode', 'normally_open'));
        $topicPrefix = $this->normalizeMqttTopicPrefix(
            (string) $terminal->getSetting('mqtt_topic_prefix', config('turnstile.relay.mqtt_topic_prefix', '/dingtian/relay100'))
        );
        $topic = $topicPrefix . '/in/r' . $channel;

        $payload = [
            'driver' => 'mqtt_gateway',
            'terminal_id' => $terminal->id,
            'gym_id' => $terminal->gym_id,
            'topic_prefix' => $topicPrefix,
            'topic' => $topic,
            'state_topic' => $topicPrefix . '/out/r' . $channel,
            'availability_topic' => $topicPrefix . '/out/lwt_availability',
            'channel' => $channel,
            'pulse_ms' => $pulseMs,
            'contact_mode' => $contactMode,
            'retain' => false,
            'wait_for_completion' => false,
            'sequence' => $this->buildRelayPulseSequence($contactMode),
        ];

        $request = Http::timeout((float) config('turnstile.relay.gateway_timeout', 5))
            ->withOptions(['allow_redirects' => false]);
        $token = trim((string) $terminal->getSetting('relay_gateway_token', config('turnstile.relay.gateway_token')));
        if ($token !== '') {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->post($url, $payload);
        } catch (\Throwable $e) {
            Log::error('Failed to communicate with MQTT relay gateway', [
                'terminal' => $terminal->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        if (!$response->successful()) {
            Log::warning('MQTT relay gateway rejected unlock request', [
                'terminal' => $terminal->id,
                'status' => $response->status(),
            ]);

            return false;
        }

        return $response->json('success') !== false;
    }

    /**
     * @return array<int,string>
     */
    protected function buildRelayPulseSequence(string $contactMode): array
    {
        return $contactMode === 'normally_closed'
            ? ['ON', 'OFF', 'ON']
            : ['OFF', 'ON', 'OFF'];
    }

    protected function normalizeMqttTopicPrefix(string $topicPrefix): string
    {
        $topicPrefix = trim($topicPrefix);

        if ($topicPrefix === '') {
            $topicPrefix = '/dingtian/relay100';
        }

        return '/' . trim($topicPrefix, '/');
    }

    /**
     * Emergency unlock - bypass normal checks.
     */
    public function emergencyUnlock(int $gymId, int $terminalId, int $userId, string $reason): bool
    {
        $terminal = Terminal::find($terminalId);

        if (!$terminal) {
            return false;
        }

        TurnstileEvent::logEmergencyUnlock($gymId, $terminalId, $userId, $reason);

        // Send unlock regardless of normal checks
        return $this->sendUnlockCommand($terminal);
    }

    /**
     * Log door open event (from sensor).
     */
    public function logDoorOpen(int $gymId, int $terminalId): void
    {
        TurnstileEvent::create([
            'gym_id' => $gymId,
            'terminal_id' => $terminalId,
            'event_type' => 'door_open',
            'success' => true,
            'event_at' => now(),
        ]);
    }

    /**
     * Log door closed event (from sensor).
     */
    public function logDoorClosed(int $gymId, int $terminalId): void
    {
        TurnstileEvent::create([
            'gym_id' => $gymId,
            'terminal_id' => $terminalId,
            'event_type' => 'door_closed',
            'success' => true,
            'event_at' => now(),
        ]);
    }

    /**
     * Detect and log tailgating attempts.
     */
    public function detectTailgate(int $gymId, int $terminalId, array $details = []): void
    {
        TurnstileEvent::logTailgateDetected($gymId, $terminalId, $details);

        // Could trigger alert notification here
        Log::warning('Tailgate detected', [
            'gym_id' => $gymId,
            'terminal_id' => $terminalId,
            'details' => $details,
        ]);
    }

    /**
     * Get turnstile events for a gym.
     */
    public function getEvents(int $gymId, int $limit = 100): \Illuminate\Database\Eloquent\Collection
    {
        return TurnstileEvent::where('gym_id', $gymId)
            ->with(['terminal', 'user'])
            ->orderBy('event_at', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Get recent failed events for security monitoring.
     */
    public function getRecentFailures(int $gymId, int $minutes = 60): \Illuminate\Database\Eloquent\Collection
    {
        return TurnstileEvent::where('gym_id', $gymId)
            ->failed()
            ->recent($minutes)
            ->with(['terminal', 'user'])
            ->orderBy('event_at', 'desc')
            ->get();
    }

    /**
     * Get turnstile statistics.
     */
    public function getStats(int $gymId): array
    {
        $today = TurnstileEvent::where('gym_id', $gymId)
            ->whereDate('event_at', today());

        return [
            'total_unlocks_today' => (clone $today)->where('event_type', 'unlock_success')->count(),
            'failed_attempts_today' => (clone $today)->where('event_type', 'unlock_failure')->count(),
            'tailgates_today' => (clone $today)->where('event_type', 'tailgate_detected')->count(),
            'emergency_unlocks_today' => (clone $today)->where('event_type', 'emergency_unlock')->count(),
        ];
    }

    /**
     * Register terminal heartbeat.
     */
    public function heartbeat(int $terminalId): void
    {
        $terminal = Terminal::find($terminalId);
        if ($terminal) {
            $terminal->updateHeartbeat();
        }
    }

    /**
     * Mark offline terminals that haven't sent heartbeat.
     */
    public function checkOfflineTerminals(int $timeoutMinutes = 5): int
    {
        return Terminal::where('status', 'online')
            ->where('last_heartbeat_at', '<', now()->subMinutes($timeoutMinutes))
            ->update(['status' => 'offline']);
    }
}
