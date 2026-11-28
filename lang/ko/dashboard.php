<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard.php', [
    'title' => '대시보드',
    'activity' => [
        'title' => '체크인 기록',
        'javascript_required' => '이 페이지를 보려면 JavaScript가 필요합니다.',
    ],
]);
