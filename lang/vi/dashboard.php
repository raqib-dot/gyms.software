<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard.php', [
    'title' => 'Bảng điều khiển',
    'activity' => [
        'title' => 'Lịch sử điểm danh',
        'javascript_required' => 'Cần bật JavaScript để xem trang này.',
    ],
]);
