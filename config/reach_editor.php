<?php
return [
    'blocks' => [
        ['type' => 'text',     'label' => 'Text',            'icon' => 'text',    'category' => 'basic',    'default_values' => ['html' => '<p>Enter your text here</p>', 'containerPadding' => '10px', 'align' => 'left', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'heading',  'label' => 'Heading',         'icon' => 'heading', 'category' => 'basic',    'default_values' => ['text' => 'Your Heading', 'level' => 'h2', 'fontSize' => '28px', 'color' => '#000000', 'containerPadding' => '10px', 'align' => 'left', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'image',    'label' => 'Image',           'icon' => 'image',   'category' => 'basic',    'default_values' => ['src' => '', 'alt' => '', 'width' => '100%', 'align' => 'center', 'link' => ['href' => '', 'target' => '_blank'], 'borderRadius' => '0px', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'button',   'label' => 'Button',          'icon' => 'button',  'category' => 'basic',    'default_values' => ['text' => 'Click Here', 'href' => '#', 'target' => '_blank', 'backgroundColor' => '#3b82f6', 'textColor' => '#ffffff', 'borderRadius' => '4px', 'paddingTop' => '12px', 'paddingBottom' => '12px', 'paddingLeft' => '24px', 'paddingRight' => '24px', 'align' => 'center', 'width' => 'auto', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'divider',  'label' => 'Divider',         'icon' => 'divider', 'category' => 'basic',    'default_values' => ['color' => '#e5e7eb', 'thickness' => '1px', 'width' => '100%', 'style' => 'solid', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'spacer',   'label' => 'Spacer',          'icon' => 'spacer',  'category' => 'basic',    'default_values' => ['height' => '20px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'html',     'label' => 'Custom HTML',     'icon' => 'code',    'category' => 'advanced', 'default_values' => ['html' => '<!-- Your HTML here -->', 'containerPadding' => '0px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'social',   'label' => 'Social',          'icon' => 'social',  'category' => 'basic',    'default_values' => ['icons' => [['network' => 'facebook', 'href' => '#'], ['network' => 'twitter', 'href' => '#'], ['network' => 'instagram', 'href' => '#']], 'size' => '32px', 'spacing' => '8px', 'align' => 'center', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'video',    'label' => 'Video',           'icon' => 'video',   'category' => 'basic',    'default_values' => ['url' => '', 'thumbnailSrc' => '', 'alt' => 'Watch video', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'menu',     'label' => 'Menu',            'icon' => 'menu',    'category' => 'layout',   'default_values' => ['items' => [['label' => 'Home', 'href' => '#'], ['label' => 'About', 'href' => '#']], 'separator' => '|', 'color' => '#3b82f6', 'align' => 'center', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'table',    'label' => 'Table',           'icon' => 'table',   'category' => 'advanced', 'default_values' => ['rows' => [['cells' => ['Header 1', 'Header 2']], ['cells' => ['Cell 1', 'Cell 2']]], 'hasHeader' => true, 'borderColor' => '#e5e7eb', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'list',     'label' => 'List',            'icon' => 'list',    'category' => 'basic',    'default_values' => ['items' => ['Item one', 'Item two', 'Item three'], 'listType' => 'ul', 'color' => '#000000', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'icons',    'label' => 'Icons',           'icon' => 'icons',   'category' => 'basic',    'default_values' => ['icons' => [], 'size' => '48px', 'spacing' => '8px', 'align' => 'center', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'timer',    'label' => 'Countdown Timer', 'icon' => 'timer',   'category' => 'advanced', 'default_values' => ['deadline' => '', 'timezone' => 'UTC', 'labels' => ['Days', 'Hours', 'Mins', 'Secs'], 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'form',     'label' => 'Form',            'icon' => 'form',    'category' => 'advanced', 'default_values' => ['fields' => [['type' => 'text', 'label' => 'Email', 'placeholder' => 'Enter your email', 'required' => true]], 'submitText' => 'Subscribe', 'action' => '#', 'method' => 'POST', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
        ['type' => 'dynamic',  'label' => 'Dynamic Block',   'icon' => 'dynamic', 'category' => 'advanced', 'default_values' => ['before' => '', 'after' => '', 'html' => '<p>Dynamic content</p>', 'containerPadding' => '10px', 'hideOnMobile' => false, 'displayCondition' => null]],
    ],

    'default_design' => [
        'schemaVersion' => '1.0',
        'body' => [
            'id' => 'body',
            'values' => [
                'backgroundColor' => '#f4f4f4',
                'contentWidth' => '600px',
                'fontFamily' => 'Arial, sans-serif',
                'linkColor' => '#3b82f6',
                'preheaderText' => '',
                'direction' => 'ltr',
            ],
            'rows' => [],
        ],
    ],

    'user_colors' => ['#ef4444', '#f97316', '#eab308', '#22c55e', '#3b82f6', '#8b5cf6', '#ec4899', '#14b8a6'],
];
