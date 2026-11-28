<?php

return array_replace_recursive(require __DIR__ . '/../en/kiosk_js.php', [
    'theme' => [
        'galaxy' => 'गैलेक्सी',
        'nebula' => 'नेबुला',
        'energy' => 'एनर्जी',
        'background' => 'बैकग्राउंड',
    ],
    'busy_now' => 'व्यस्त: अभी :count लोग ट्रेनिंग कर रहे हैं',
    'expired_today' => 'आज समाप्त हुई',
    'expired_days' => ':days दिन पहले समाप्त हुई',
    'today' => 'आज',
]);
