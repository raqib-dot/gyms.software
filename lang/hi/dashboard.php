<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard.php', [
    'title' => 'डैशबोर्ड',
    'activity' => [
        'title' => 'चेक-इन इतिहास',
        'javascript_required' => 'इस पेज को देखने के लिए JavaScript आवश्यक है।',
    ],
]);
