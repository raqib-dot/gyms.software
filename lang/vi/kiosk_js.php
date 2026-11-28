<?php

return array_replace_recursive(require __DIR__ . '/../en/kiosk_js.php', [
    'theme' => [
        'galaxy' => 'Thiên hà',
        'nebula' => 'Tinh vân',
        'energy' => 'Năng lượng',
        'background' => 'Hình nền',
    ],
    'busy_now' => 'Đang đông: :count người đang tập luyện',
    'expired_today' => 'Hết hạn hôm nay',
    'expired_days' => 'Hết hạn :days ngày trước',
    'today' => 'Hôm nay',
]);
