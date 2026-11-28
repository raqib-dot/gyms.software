<?php

return array_replace_recursive(require __DIR__ . '/../en/admin.php', [
    'title' => '管理者',

    'reports' => [
        'gyms' => [
            'title' => 'ジムレポート',
            'javascript_required' => 'このページを表示するにはJavaScriptが必要です。',
        ],
        'users' => [
            'title' => 'ユーザーレポート',
            'javascript_required' => 'このページを表示するにはJavaScriptが必要です。',
        ],
    ],
]);
