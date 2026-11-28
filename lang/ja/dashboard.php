<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard.php', [
    'title' => 'ダッシュボード',
    'activity' => [
        'title' => 'チェックイン履歴',
        'javascript_required' => 'このページを表示するにはJavaScriptが必要です。',
    ],
]);
