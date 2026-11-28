<?php

return array_replace_recursive(require __DIR__ . '/../en/admin.php', [
    'title' => '管理後台',

    'reports' => [
        'gyms' => [
            'title' => '健身房報表',
            'javascript_required' => '檢視此頁面需要啟用 JavaScript。',
        ],
        'users' => [
            'title' => '使用者報表',
            'javascript_required' => '檢視此頁面需要啟用 JavaScript。',
        ],
    ],
]);
