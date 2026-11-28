<?php

return array_replace_recursive(require __DIR__ . '/../en/kiosk_js.php', [
    'theme' => [
        'galaxy' => '銀河',
        'nebula' => '星雲',
        'energy' => '活力',
        'background' => '背景',
    ],
    'busy_now' => '目前忙碌：有 :count 人正在訓練',
    'expired_today' => '今日到期',
    'expired_days' => ':days 天前到期',
    'today' => '今天',
]);
