<?php

return array_replace_recursive(require __DIR__ . '/../en/admin.php', [
    'title' => '管理后台',

    'reports' => [
        'gyms' => [
            'title' => '健身房报表',
            'javascript_required' => '查看此页面需要启用JavaScript。',
        ],
        'users' => [
            'title' => '用户报表',
            'javascript_required' => '查看此页面需要启用JavaScript。',
        ],
    ],
]);
