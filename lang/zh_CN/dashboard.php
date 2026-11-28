<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard.php', [
    'title' => '仪表盘',
    'activity' => [
        'title' => '签到历史',
        'javascript_required' => '查看此页面需要启用JavaScript。',
    ],
]);
