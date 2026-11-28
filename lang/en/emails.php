<?php

return [
    'title' => 'Emails',

    'scheduled_report' => [
        'subject' => 'Gym reports: :name',
        'csv_note' => '{1}The attached CSV has the one gym in this report.|[2,*]The attached CSV has all :count gyms in this report, one row each.',
        'filters' => 'Filters: :summary',
        'open_report' => 'Open the live report',
        'footer' => 'You are getting this because your address is on the ":name" schedule. Any software admin can change or stop it under Reports → Gym reports → Schedule report.',
    ],

    // To the gym owner when a till stops taking manager PINs. Never holds the PIN.
    'pos_manager_pin_lockout' => [
        'subject' => 'Too many wrong manager PINs on :till',
        'title' => 'Too many wrong manager PINs',
        'greeting' => 'Hello :name,',
        'staff_one_till' => ':name has typed :count wrong manager PINs today. They cannot get a manager approval on :till for :duration.',
        'staff_every_till' => ':name has typed :count wrong manager PINs today, the last one on :till. They cannot get a manager approval on any till for :duration.',
        'tablet' => ':count wrong manager PINs have been typed on the tablet at :till today. The tablet will not accept a manager PIN for :duration.',
        'tablet_device' => ':count wrong manager PINs have been typed on the tablet at :till today (device ID :device). The tablet will not accept a manager PIN for :duration.',
        'sales_still_work' => 'The till can still take sales.',
        'next_step' => "If you think someone is guessing a manager's PIN, check who was at the till. The manager can set a new till PIN on their profile page.",
        'minutes' => '{1}1 minute|[2,*]:count minutes',
        'hours' => '{1}1 hour|[2,*]:count hours',
    ],
];
