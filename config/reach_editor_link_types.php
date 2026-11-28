<?php

return [
    'default' => 'url',

    'types' => [
        'url' => [
            'label' => 'URL',
            'placeholder' => 'https://example.com',
            'requires_value' => true,
            'mode' => 'passthrough',
        ],

        'unsubscribe' => [
            'label' => 'Unsubscribe',
            'placeholder' => '',
            'requires_value' => false,
            'template' => '{{unsubscribe_url}}',
        ],

        'mailto' => [
            'label' => 'Email',
            'placeholder' => 'name@example.com',
            'requires_value' => true,
            'prefix' => 'mailto:',
            'sanitize' => 'email',
        ],

        'tel' => [
            'label' => 'Phone',
            'placeholder' => '+15551234567',
            'requires_value' => true,
            'prefix' => 'tel:',
            'sanitize' => 'phone',
        ],

        'sms' => [
            'label' => 'SMS',
            'placeholder' => '+15551234567',
            'requires_value' => true,
            'prefix' => 'sms:',
            'sanitize' => 'phone',
        ],
    ],
];

