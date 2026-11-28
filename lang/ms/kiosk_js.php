<?php

return array_replace_recursive(require __DIR__ . '/../en/kiosk_js.php', [
    'theme' => [
        'galaxy' => 'Galaksi',
        'nebula' => 'Nebula',
        'energy' => 'Tenaga',
        'background' => 'Latar Belakang',
    ],
    'busy_now' => 'Sibuk: :count orang sedang berlatih',
    'expired_today' => 'Tamat tempoh hari ini',
    'expired_days' => 'Tamat tempoh :days hari lalu',
    'today' => 'Hari Ini',
]);
