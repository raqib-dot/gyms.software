<?php

return array_replace_recursive(require __DIR__ . '/../en/admin.php', [
    'title' => 'एडमिन',

    'reports' => [
        'gyms' => [
            'title' => 'जिम रिपोर्ट्स',
            'javascript_required' => 'इस पेज को देखने के लिए JavaScript आवश्यक है।',
        ],
        'users' => [
            'title' => 'उपयोगकर्ता रिपोर्ट्स',
            'javascript_required' => 'इस पेज को देखने के लिए JavaScript आवश्यक है।',
        ],
    ],
]);
