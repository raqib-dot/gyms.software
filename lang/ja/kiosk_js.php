<?php

return array_replace_recursive(require __DIR__ . '/../en/kiosk_js.php', [
    'theme' => [
        'galaxy' => 'ギャラクシー',
        'nebula' => 'ネビュラ',
        'energy' => 'エナジー',
        'background' => '背景',
    ],
    'busy_now' => '混雑中: 現在:count人がトレーニング中',
    'expired_today' => '本日期限切れ',
    'expired_days' => ':days日前に期限切れ',
    'today' => '今日',
]);
