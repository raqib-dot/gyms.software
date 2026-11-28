<?php

return array_replace_recursive(require __DIR__ . '/../en/kiosk_js.php', [
    'theme' => [
        'galaxy' => '银河',
        'nebula' => '星云',
        'energy' => '活力',
        'background' => '背景',
    ],
    'busy_now' => '当前繁忙：:count 人正在训练',
    'expired_today' => '今日到期',
    'expired_days' => ':days 天前到期',
    'today' => '今天',
]);
