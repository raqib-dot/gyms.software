<?php

return array_replace_recursive(require __DIR__ . '/../en/admin.php', [
    'title' => '관리자',

    'reports' => [
        'gyms' => [
            'title' => '체육관 리포트',
            'javascript_required' => '이 페이지를 보려면 JavaScript가 필요합니다.',
        ],
        'users' => [
            'title' => '사용자 리포트',
            'javascript_required' => '이 페이지를 보려면 JavaScript가 필요합니다.',
        ],
    ],
]);
