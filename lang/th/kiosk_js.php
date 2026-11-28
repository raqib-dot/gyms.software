<?php

return array_replace_recursive(require __DIR__ . '/../en/kiosk_js.php', [
    'theme' => [
        'galaxy' => 'กาแล็กซี',
        'nebula' => 'เนบิวลา',
        'energy' => 'พลังงาน',
        'background' => 'พื้นหลัง',
    ],
    'busy_now' => 'ขณะนี้มีคนออกกำลังกาย :count คน',
    'expired_today' => 'หมดอายุวันนี้',
    'expired_days' => 'หมดอายุเมื่อ :days วันก่อน',
    'today' => 'วันนี้',
]);
