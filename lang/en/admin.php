<?php

return [
    'title' => 'Admin',

    'kiosk_app' => [
        'title' => 'Kiosk App',
        'builds_uploaded' => '{0} No builds uploaded yet.|{1} :count build uploaded.|[2,*] :count builds uploaded.',
        'intro' => 'Gyms download the newest published build for each terminal type from their Downloads page.',
        'upload_heading' => 'Upload a build',
        'upload_source' => 'Take the APK from',
        'upload_intro' => 'A build stays hidden from gyms until you publish it.',
        'field_terminal_type' => 'Terminal type',
        'field_apk' => 'APK file',
        'field_version_name' => 'Version name',
        'field_version_code' => 'Version code',
        'hint_version_code' => "Android's own counter. Higher wins, so raise it on every build.",
        'field_min_android' => 'Lowest Android version',
        'field_release_notes' => 'What changed (shown to gyms)',
        'submit' => 'Upload build',
        'empty' => 'No build uploaded for this terminal type yet.',
        'column_version' => 'Version',
        'column_code' => 'Code',
        'column_size' => 'Size',
        'column_status' => 'Status',
        'column_uploaded' => 'Uploaded',
        'column_actions' => 'Actions',
        'status_published' => 'Published',
        'status_hidden' => 'Hidden',
        'action_download' => 'Download',
        'action_publish' => 'Publish',
        'action_hide' => 'Hide',
        'action_delete' => 'Delete',
    ],

    'reports' => [
        'gyms' => [
            'title' => 'Gym reports',
            'javascript_required' => 'JavaScript is required to view this page.',
        ],
        'users' => [
            'title' => 'User reports',
            'javascript_required' => 'JavaScript is required to view this page.',
        ],
    ],
];
