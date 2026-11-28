<?php

return array_replace_recursive(require __DIR__ . '/../en/website_checkout_js.php', [
    'loading' => 'चेकआउट लोड हो रहा है...',
    'error' => 'चेकआउट शुरू नहीं हो सका। कृपया फिर से प्रयास करें।',
    'email_exists' => 'इस ईमेल पर पहले से एक खाता मौजूद है।',
]);
