<?php

return array_replace_recursive(require __DIR__ . '/../en/kiosk_js.php', [
    'theme' => [
        'galaxy' => 'Galaksi',
        'nebula' => 'Nebula',
        'energy' => 'Energi',
        'background' => 'Latar Belakang',
    ],
    'busy_now' => 'Ramai: :count orang sedang berlatih',
    'expired_today' => 'Kedaluwarsa hari ini',
    'expired_days' => 'Kedaluwarsa :days hari lalu',
    'today' => 'Hari Ini',
]);
