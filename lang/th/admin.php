<?php

return array_replace_recursive(require __DIR__ . '/../en/admin.php', [
    'title' => 'ผู้ดูแลระบบ',

    'reports' => [
        'gyms' => [
            'title' => 'รายงานยิม',
            'javascript_required' => 'ต้องเปิดใช้งาน JavaScript เพื่อดูหน้านี้',
        ],
        'users' => [
            'title' => 'รายงานผู้ใช้',
            'javascript_required' => 'ต้องเปิดใช้งาน JavaScript เพื่อดูหน้านี้',
        ],
    ],
]);
