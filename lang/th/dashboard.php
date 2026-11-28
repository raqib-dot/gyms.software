<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard.php', [
    'title' => 'แดชบอร์ด',
    'activity' => [
        'title' => 'ประวัติการเช็คอิน',
        'javascript_required' => 'ต้องเปิดใช้งาน JavaScript เพื่อดูหน้านี้',
    ],
]);
