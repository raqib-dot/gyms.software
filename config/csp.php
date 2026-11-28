<?php

$list = static fn (string $value): array => array_values(array_filter(
    array_map('trim', explode(',', $value)),
    static fn (string $item): bool => $item !== '',
));

return [
    // Exact files, never a whole CDN host. cdn.jsdelivr.net and unpkg.com serve
    // any npm package, so allowing the host lets injected HTML load a script
    // anyone can publish. Our Alpine tags also carry the nonce, so they still
    // load if the version here falls behind the one in the layouts.
    'script_origins' => [
        'https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js',
        // Laravel's built-in /up health page styles itself with this, with no nonce.
        'https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4',
        // The waitlist dialog adds the Turnstile script from JavaScript, with no nonce.
        'https://challenges.cloudflare.com',
    ],
    'connect_origins' => $list((string) env('CSP_CONNECT_ORIGINS', '')),
    'development_connect_origins' => $list((string) env(
        'CSP_DEVELOPMENT_CONNECT_ORIGINS',
        'http://localhost:5173,http://127.0.0.1:5173,ws://localhost:5173,ws://127.0.0.1:5173'
    )),
];
