<?php

return array_replace_recursive(require __DIR__ . '/../en/admin.php', [
    'title' => 'Admin',

    'reports' => [
        'gyms' => [
            'title' => 'Laporan gim',
            'javascript_required' => 'JavaScript diperlukan untuk melihat halaman ini.',
        ],
        'users' => [
            'title' => 'Laporan pengguna',
            'javascript_required' => 'JavaScript diperlukan untuk melihat halaman ini.',
        ],
    ],
]);
