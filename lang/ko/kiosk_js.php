<?php

return array_replace_recursive(require __DIR__ . '/../en/kiosk_js.php', [
    'theme' => [
        'galaxy' => '갤럭시',
        'nebula' => '네뷸러',
        'energy' => '에너지',
        'background' => '배경',
    ],
    'busy_now' => '혼잡: 현재 :count명 운동 중',
    'expired_today' => '오늘 만료됨',
    'expired_days' => ':days일 전 만료됨',
    'today' => '오늘',
]);
