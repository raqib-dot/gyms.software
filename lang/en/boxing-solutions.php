<?php

return [
    'title' => 'Boxing Gym Management Software | Gyms Software',
    'description' => 'Run your boxing gym with membership management, class bookings, coach schedules and payments in one place. Reduce admin and spend more time with your boxers.',
    'featuresLabel' => 'Boxing studio management features',
    'hero' => [
        'eyebrow' => 'Built for boxing studios',
        'title' => 'Boxing studio software that helps you',
        'highlight' => 'run every session with confidence.',
        'body' => 'Manage memberships, class schedules, personal training, packages, payments, coach schedules and member communication in one simple platform designed for boxing studios.',
        'cta' => 'Start 14-day trial',
        'notes' => ['No setup fees', 'Flexible plans', 'Made for boxing studios'],
    ],
    'features' => [
        ['icon' => 'calendar', 'title' => 'Class scheduling', 'body' => 'Plan and manage your session timetable.', 'target' => 'operations'],
        ['icon' => 'calendar', 'title' => 'Online bookings', 'body' => 'Let members book anytime, anywhere.', 'target' => 'bookings'],
        ['icon' => 'card', 'title' => 'Packages & memberships', 'body' => 'Flexible options for every member.', 'target' => 'payments'],
        ['icon' => 'refresh', 'title' => 'Recurring billing', 'body' => 'Automate payments and save time.', 'target' => 'payments'],
        ['icon' => 'users', 'title' => 'Member CRM', 'body' => 'Know your members and build loyalty.', 'target' => 'engagement'],
        ['icon' => 'users', 'title' => 'Coach management', 'body' => 'Manage coaches and session schedules.', 'target' => 'operations'],
        ['icon' => 'bars', 'title' => 'Reporting', 'body' => 'Track performance and grow faster.', 'target' => 'operations'],
    ],
    'sections' => [
        [
            'id' => 'operations', 'eyebrow' => 'Simple studio operations',
            'title' => 'Run your boxing studio from one dashboard.', 'highlight' => 'one dashboard.',
            'body' => 'See your members, coaches, classes and revenue in one place. gyms.software gives you complete control of your boxing studio, wherever you are.',
            'bullets' => ['See class occupancy in real time', 'Manage coaches and rooms', 'Track memberships and class packs', 'Monitor member attendance', 'Access your studio from anywhere'],
            'link' => 'See the platform', 'anchor' => 'feat-classes',
        ],
        [
            'id' => 'bookings', 'eyebrow' => 'Class bookings',
            'title' => 'Make class booking effortless.',
            'body' => 'Help your members reserve classes and personal training on any device, with a seamless booking experience that keeps your studio running smoothly.',
            'bullets' => ['Online class and PT booking', 'Waitlists and capacity controls', 'Bookings linked to member profiles', 'Easy cancellations and rescheduling', 'Member self-service from any device'],
            'link' => 'Learn more', 'anchor' => 'feat-classes',
        ],
        [
            'id' => 'engagement', 'eyebrow' => 'Member experience',
            'title' => 'Keep your members engaged.',
            'body' => 'Send class reminders, promote training packs and intro offers, and build a thriving boxing community that keeps members coming back.',
            'bullets' => ['Class reminders and announcements', 'Packages, drop-ins and intro offers', 'Easy self-service bookings', 'Track attendance and member activity', 'Build stronger member relationships'],
            'link' => 'Discover more', 'anchor' => 'feat-members',
        ],
        [
            'id' => 'payments', 'eyebrow' => 'Payments & packages',
            'title' => 'Sell memberships, class packs and packages with confidence.', 'highlight' => 'confidence.',
            'body' => 'Take secure payments and offer flexible pricing options that work for your boxing studio and your members.',
            'bullets' => ['Recurring memberships', 'Class packs and intro offers', 'Card payments and failed payment recovery', 'Clear financial reporting'],
            'link' => 'Explore payments', 'anchor' => 'feat-billing',
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Built for modern boxing studios',
        'title' => 'Built for modern boxing studios.',
        'body' => 'Simple, flexible and designed for classes, personal training and growth.',
        'items' => [
            ['icon' => 'calendar', 'title' => 'Smooth scheduling', 'body' => 'Easily plan classes, coaches and rooms.'],
            ['icon' => 'tag', 'title' => 'Flexible pricing', 'body' => 'Offer memberships, training packs and drop-ins.'],
            ['icon' => 'users', 'title' => 'Better retention', 'body' => 'Keep members engaged and coming back.'],
            ['icon' => 'settings', 'title' => 'Less admin', 'body' => 'Automate the busy work and save time each week.'],
        ],
    ],
    // Mockup stories and figures are presented as illustrative examples on the page.
    'stories' => [
        ['quote' => 'gyms.software has transformed how we run our boxing studio. Bookings, payments and member management are all effortless now.', 'name' => 'James Carter', 'role' => 'Owner, Knockout Boxing', 'initials' => 'JC'],
        ['quote' => 'Our class attendance is up 36% since switching. The platform is intuitive and our members love how easy it is to book.', 'name' => 'Sophie Reynolds', 'role' => 'Founder, FightLab Studios', 'initials' => 'SR'],
        ['quote' => 'It saves us hours each week and gives us the tools to grow. Essential for any modern boxing studio.', 'name' => 'Marcus Bell', 'role' => 'Studio Manager, Urban Box', 'initials' => 'MB'],
    ],
    'workflows' => [
        'eyebrow' => 'Made for boxing studios', 'title' => 'Everything your boxing studio needs.',
        'items' => [
            ['time' => 'For studio owners', 'title' => 'Your studio, connected.', 'body' => 'Bring bookings, memberships, payments and member communication together.'],
            ['time' => 'For coaches', 'title' => 'More time to coach.', 'body' => 'Stay on top of classes, session schedules and member attendance.'],
            ['time' => 'For your members', 'title' => 'Keep the momentum.', 'body' => 'Book the next session and manage memberships from any device.'],
        ],
    ],
    'metrics' => [
        ['icon' => 'bars', 'value' => '+36%', 'label' => 'class attendance'],
        ['icon' => 'bolt', 'value' => '< 10 sec', 'label' => 'booking flow'],
        ['icon' => 'clock', 'value' => '8+ hours', 'label' => 'saved weekly'],
        ['icon' => 'heart', 'value' => '97%', 'label' => 'payment success rate'],
    ],
    'closing' => [
        'title' => 'Whatever your training style,', 'highlight' => 'run it like a pro.',
        'body' => 'From boutique boxing gyms to multi-site studios, gyms.software helps you stay organised and deliver a better member experience.',
    ],
];
