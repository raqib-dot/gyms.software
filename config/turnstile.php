<?php

$list = static fn (string $value): array => array_values(array_filter(
    array_map('trim', explode(',', $value)),
    static fn (string $item): bool => $item !== '',
));

return [
    'relay' => [
        'driver' => env('TURNSTILE_RELAY_DRIVER', 'http'),
        'gateway_url' => env('TURNSTILE_RELAY_GATEWAY_URL'),
        'gateway_endpoint' => env('TURNSTILE_RELAY_GATEWAY_ENDPOINT', '/unlock'),
        'gateway_token' => env('TURNSTILE_RELAY_GATEWAY_TOKEN'),
        'gateway_timeout' => (float) env('TURNSTILE_RELAY_GATEWAY_TIMEOUT', 5),
        'mqtt_topic_prefix' => env('TURNSTILE_RELAY_MQTT_TOPIC_PREFIX', '/dingtian/relay100'),
        'channel' => (int) env('TURNSTILE_RELAY_CHANNEL', 1),
        'pulse_ms' => (int) env('TURNSTILE_RELAY_PULSE_MS', 1000),
        'contact_mode' => env('TURNSTILE_RELAY_CONTACT_MODE', 'normally_open'),
    ],
    'network' => [
        'direct_allowed_cidrs' => $list((string) env('TURNSTILE_DIRECT_ALLOWED_CIDRS', '')),
        'direct_allowed_ports' => array_map('intval', $list((string) env('TURNSTILE_DIRECT_ALLOWED_PORTS', '80,443'))),
        'relay_allowed_origins' => $list((string) env('TURNSTILE_RELAY_ALLOWED_ORIGINS', '')),
        'relay_allowed_cidrs' => $list((string) env('TURNSTILE_RELAY_ALLOWED_CIDRS', '')),
        'relay_allowed_ports' => array_map('intval', $list((string) env('TURNSTILE_RELAY_ALLOWED_PORTS', '80,443,8787'))),
    ],
];
