<?php

return array_replace_recursive(require __DIR__ . '/../en/admin.php', [
    'title' => 'Quản trị',

    'reports' => [
        'gyms' => [
            'title' => 'Báo cáo phòng gym',
            'javascript_required' => 'Cần bật JavaScript để xem trang này.',
        ],
        'users' => [
            'title' => 'Báo cáo người dùng',
            'javascript_required' => 'Cần bật JavaScript để xem trang này.',
        ],
    ],
]);
