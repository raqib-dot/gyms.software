<?php

return [
    'title' => 'Martial Arts & MMA Gyms Software | Gyms Software',
    'description' => 'Manage your martial arts academy with class bookings, memberships, belt progression, payments and attendance. Keep student records and daily admin together.',
    'featuresLabel' => 'Martial arts gym management features',
    'hero' => [
        'eyebrow' => 'Built for martial arts gyms',
        'title' => 'Martial arts gym software that helps you',
        'highlight' => 'run every class with confidence.',
        'body' => 'Manage memberships, class schedules, belt and grade progression, payments, attendance and instructor communication in one platform designed for martial arts gyms and academies.',
        'cta' => 'Start 14-day trial',
        'notes' => ['No setup fees', 'Flexible plans', 'Made for martial arts gyms'],
    ],
    'features' => [
        ['icon' => 'calendar', 'title' => 'Class scheduling', 'body' => 'Plan classes, instructors and training areas.', 'target' => 'operations'],
        ['icon' => 'calendar', 'title' => 'Online bookings', 'body' => 'Let students and families book from any device.', 'target' => 'bookings'],
        ['icon' => 'card', 'title' => 'Memberships & packages', 'body' => 'Offer flexible plans for every student.', 'target' => 'payments'],
        ['icon' => 'trophy', 'title' => 'Belt & grade tracking', 'body' => 'Record progression, gradings and milestones.', 'target' => 'engagement'],
        ['icon' => 'users', 'title' => 'Student CRM', 'body' => 'Know your students and build loyalty.', 'target' => 'engagement'],
        ['icon' => 'users', 'title' => 'Instructor management', 'body' => 'Organise your team and class cover.', 'target' => 'operations'],
        ['icon' => 'bars', 'title' => 'Reporting', 'body' => 'Track performance and grow with clarity.', 'target' => 'operations'],
    ],
    'sections' => [
        [
            'id' => 'operations', 'eyebrow' => 'Simple academy operations',
            'title' => 'Run your martial arts academy from one dashboard.', 'highlight' => 'one dashboard.',
            'body' => 'See your students, instructors, classes and revenue in one place. Spend less time on admin and more time developing your students.',
            'bullets' => ['See class occupancy in real time', 'Manage instructors and training areas', 'Track memberships and belt progression', 'Monitor student attendance', 'Access your academy from anywhere'],
            'link' => 'See the platform', 'anchor' => 'feat-classes',
        ],
        [
            'id' => 'bookings', 'eyebrow' => 'Class bookings',
            'title' => 'Make class booking effortless.',
            'body' => 'Give students and parents a smooth way to book classes, trials and programmes from any device, while you stay in control of capacity.',
            'bullets' => ['Online class and trial bookings', 'Waitlists and capacity controls', 'Family profiles for parents and children', 'Easy cancellations and rescheduling', 'Support for in-person and hybrid classes'],
            'link' => 'Learn more', 'anchor' => 'feat-classes',
        ],
        [
            'id' => 'engagement', 'eyebrow' => 'Student experience',
            'title' => 'Keep students and families engaged.',
            'body' => 'Share reminders, recognise progress and keep your community connected with tools that help students stay committed to training.',
            'bullets' => ['Class reminders and academy announcements', 'Track belt and grade progression.', 'Packages, drop-ins and introductory offers', 'Easy self-service bookings', 'Build a stronger martial arts community'],
            'link' => 'Discover more', 'anchor' => 'feat-members',
        ],
        [
            'id' => 'payments', 'eyebrow' => 'Payments & packages',
            'title' => 'Sell memberships, class packs and programmes with confidence.', 'highlight' => 'confidence.',
            'body' => 'Take secure payments and offer flexible options that work for your academy, your programmes and your students.',
            'bullets' => ['Recurring memberships', 'Class packs, trials and introductory offers', 'Card payments and failed payment recovery', 'Clear financial reporting'],
            'link' => 'Explore payments', 'anchor' => 'feat-billing',
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Built for modern martial arts gyms',
        'title' => 'Built for modern martial arts academies.',
        'body' => 'Simple, flexible and designed for classes, gradings, memberships and growth.',
        'items' => [
            ['icon' => 'calendar', 'title' => 'Smooth scheduling', 'body' => 'Plan classes, instructors and training areas with ease.'],
            ['icon' => 'tag', 'title' => 'Flexible pricing', 'body' => 'Offer memberships, class packs and trial programmes.'],
            ['icon' => 'users', 'title' => 'Better retention', 'body' => 'Keep students progressing, engaged and coming back.'],
            ['icon' => 'settings', 'title' => 'Less admin', 'body' => 'Automate routine work and save hours every week.'],
        ],
    ],
    // These academy stories and figures are illustrative examples.
    'stories' => [
        ['quote' => 'gyms.software has transformed how we run our academy. Bookings, payments and student progress are effortless to manage.', 'name' => 'Daniel Kim', 'role' => 'Owner, Rising Dragon BJJ', 'initials' => 'DK'],
        ['quote' => 'Attendance is up and our instructors save hours every week. Families find the booking experience simple and clear.', 'name' => 'Sarah Mitchell', 'role' => 'Head Coach, Elite Martial Arts', 'initials' => 'SM'],
        ['quote' => 'It gives us everything we need to grow while keeping students engaged from their first trial to their next grading.', 'name' => 'Marcus Lee', 'role' => 'Owner, Unity Kickboxing', 'initials' => 'ML'],
    ],
    'workflows' => [
        'eyebrow' => 'Trusted by martial arts academies', 'title' => 'Everything your martial arts gym needs.',
        'items' => [
            ['time' => 'For owners', 'title' => 'Your academy, connected.', 'body' => 'Bring bookings, memberships, payments and student communication together.'],
            ['time' => 'For instructors', 'title' => 'More time to teach.', 'body' => 'Stay on top of classes, attendance, gradings and student progress.'],
            ['time' => 'For students', 'title' => 'Keep progressing.', 'body' => 'Book training and manage memberships from any device.'],
        ],
    ],
    'metrics' => [
        ['icon' => 'bars', 'value' => '+36%', 'label' => 'class attendance'],
        ['icon' => 'bolt', 'value' => '< 10 sec', 'label' => 'booking flow'],
        ['icon' => 'clock', 'value' => '8+ hours', 'label' => 'saved weekly'],
        ['icon' => 'heart', 'value' => '97%', 'label' => 'payment success rate'],
    ],
    'closing' => [
        'title' => 'Whatever your martial arts style,', 'highlight' => 'run it like a pro.',
        'body' => 'From single-discipline dojos to multi-style academies, gyms.software helps you stay organised and deliver a better student experience.',
    ],
];
