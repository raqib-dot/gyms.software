<?php

return [
    'title' => 'Gym Access Control Software | Gyms Software',
    'description' => 'Control gym entry with PIN, QR, fingerprint and RFID. Set membership access rules, review check-in photos and manage doors and turnstiles from one dashboard.',
    'featuresLabel' => 'Access control features',
    'hero' => [
        'eyebrow' => 'Features', 'title' => 'Cloud access control', 'highlight' => '',
        'subtitle' => 'Secure entry.', 'accent' => 'Smarter access.',
        'body' => 'Sign in by PIN, QR, fingerprint or RFID at the turnstile. Every entry captures a photo so you can compare it with the member’s registered photo — and spot shared memberships sooner.',
        'cta' => 'Start 14-day trial',
        'notes' => ['No setup fees', 'Turnstile ready', 'Live activity tracking'],
    ],
    'features' => [
        ['icon' => 'keypad', 'title' => 'PIN access', 'body' => 'Secure entry with personal PIN codes', 'target' => 'methods'],
        ['icon' => 'qr', 'title' => 'QR access', 'body' => 'Scan member QR codes from the app', 'target' => 'methods'],
        ['icon' => 'finger', 'title' => 'Fingerprint', 'body' => 'Biometric fingerprint access', 'target' => 'methods'],
        ['icon' => 'rfid', 'title' => 'RFID', 'body' => 'Tap and go with RFID cards or fobs', 'target' => 'methods'],
        ['icon' => 'turnstile', 'title' => 'Turnstile integration', 'body' => 'Connect compatible turnstiles and access hardware', 'target' => 'dashboard'],
        ['icon' => 'camera', 'title' => 'Entry photos', 'body' => 'Capture a photo every time', 'target' => 'verification'],
        ['icon' => 'users', 'title' => 'Live who’s in', 'body' => 'See who’s in your facility in real time', 'target' => 'live'],
        ['icon' => 'shield', 'title' => 'Access rules', 'body' => 'Set rules, limits and permissions', 'target' => 'rules'],
    ],
    'sections' => [
        [
            'id' => 'dashboard', 'eyebrow' => 'Easy control, total visibility',
            'title' => 'Control every entry', 'highlight' => 'from one dashboard.',
            'body' => 'Manage access points, live entries, attendance and security in one place. See who’s coming and going, monitor denied attempts and get a complete view of your facility in real time.',
            'bullets' => ['Live entry feed and activity tracking', 'Manage multiple access points and locations', 'View member photos and entry method', 'Monitor denied attempts and security alerts', 'Access from anywhere, on any device'],
            'link' => 'See it in action', 'anchor' => 'feat-access',
        ],
        [
            'id' => 'methods', 'eyebrow' => 'Multiple access methods', 'title' => 'Support every access method.',
            'body' => 'Give your members flexible and secure ways to enter your facility, all managed in one system.',
            'bullets' => ['PIN codes for members and staff', 'QR codes from the member app or printed passes', 'Fast and secure fingerprint access', 'RFID cards, fobs or wristbands'],
            'link' => 'Explore access control', 'anchor' => 'feat-access',
            'items' => [
                ['icon' => 'keypad', 'title' => 'PIN access', 'body' => 'Unique PIN codes for members and staff'],
                ['icon' => 'qr', 'title' => 'QR code access', 'body' => 'Scan from the member app or printed passes'],
                ['icon' => 'finger', 'title' => 'Fingerprint access', 'body' => 'Fast and secure biometric entry'],
                ['icon' => 'rfid', 'title' => 'RFID access', 'body' => 'Tap with cards, fobs or wristbands'],
            ],
        ],
        [
            'id' => 'rules', 'eyebrow' => 'Smart rules', 'title' => 'Access rules that work automatically.',
            'body' => 'Set up rules and permissions to control who can enter, when and where. The system checks membership status, visit limits and more.',
            'bullets' => ['Check membership validity', 'Set allowed days and hours', 'Control visit limits', 'Manage access by membership plan'],
            'link' => 'Explore access rules', 'anchor' => 'feat-access',
            'items' => [
                ['icon' => 'lock', 'title' => 'Membership validity', 'body' => 'Only active memberships can enter'],
                ['icon' => 'clock', 'title' => 'Allowed hours', 'body' => 'Set entry times and days'],
                ['icon' => 'scan', 'title' => 'Visit limits', 'body' => 'Control how often members can enter'],
                ['icon' => 'users', 'title' => 'Access levels', 'body' => 'Different rules for different membership plans'],
            ],
        ],
        [
            'id' => 'verification', 'eyebrow' => 'Stop membership sharing', 'title' => 'Photo on every entry.',
            'body' => 'Every check-in captures a live image for your team to compare with the member’s registered photo. Spot shared memberships and unauthorised access, keeping your business safe and fair.',
            'bullets' => ['Automatic photo capture at entry', 'Review alongside the registered photo', 'Spot shared memberships', 'View entry photos in your dashboard'],
            'link' => 'Learn more', 'anchor' => 'feat-access',
        ],
        [
            'id' => 'live', 'eyebrow' => 'Live facility view', 'title' => 'Real-time who-is-in dashboard.',
            'body' => 'See exactly who’s in your facility right now, including check-in time, access method and location. Keep your team informed and your members safe.',
            'bullets' => ['Live member attendance', 'Entry times and access methods', 'Capacity and access point status'],
            'link' => 'View live demo', 'anchor' => 'feat-access',
        ],
        [
            'id' => 'setup', 'eyebrow' => 'Flexible for any setup', 'title' => 'Access control for any business.',
            'body' => 'Whether you run a single gym, multiple locations or need 24/7 access, gyms.software has you covered.',
            'bullets' => ['Single-site facilities', 'Connected multi-site gyms', 'Flexible 24/7 member access'],
            'link' => 'See all solutions', 'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        ['title' => 'Single site', 'body' => 'Perfect for independent gyms and studios.', 'bullets' => ['1 location', 'All access methods', 'One connected dashboard']],
        ['title' => 'Multi-site', 'body' => 'Manage multiple locations from one platform.', 'bullets' => ['Connected locations', 'Centralised management', 'Location-specific rules']],
        ['title' => '24/7 access', 'body' => 'Ideal for unstaffed gyms and flexible access.', 'bullets' => ['Member self-entry', 'Automated access rules', 'Real-time monitoring']],
    ],
    'benefits' => [
        'eyebrow' => 'Built for secure fitness access', 'title' => 'A safer, smarter, more efficient facility.',
        'body' => 'Make secure entry a natural part of every visit.',
        'items' => [
            ['icon' => 'shield', 'title' => 'Better security', 'body' => 'Spot unauthorised access and shared memberships'],
            ['icon' => 'clock', 'title' => 'Faster check-in', 'body' => 'Members get in quickly and easily'],
            ['icon' => 'scan', 'title' => 'Less admin', 'body' => 'Automate access control and save time'],
            ['icon' => 'users', 'title' => 'Member accountability', 'body' => 'Keep your community fair and responsible'],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Made for gym owners', 'title' => 'A warm welcome. A watchful door.',
        'body' => 'Give your members the freedom to train on their terms, with clear entry rules and the visibility your team needs. A smoother arrival for them. More peace of mind for you.',
        'signature' => 'Your facility. Your rules.',
        'stats' => [['icon' => 'keypad', 'value' => '4 ways', 'label' => 'to check in'], ['icon' => 'camera', 'value' => 'Every entry', 'label' => 'a photo record'], ['icon' => 'clock', 'value' => '24/7', 'label' => 'flexible access'], ['icon' => 'shield', 'value' => 'One place', 'label' => 'total visibility']],
    ],
    'workflows' => [
        'eyebrow' => 'One connected experience', 'title' => 'From the door to your dashboard.',
        'items' => [
            ['time' => '01', 'title' => 'Identify', 'body' => 'Members use their PIN, QR code, fingerprint or RFID card.'],
            ['time' => '02', 'title' => 'Check', 'body' => 'Your membership, access-hour and visit-limit rules are checked.'],
            ['time' => '03', 'title' => 'Capture', 'body' => 'An entry photo is saved for your team to review.'],
            ['time' => '04', 'title' => 'Welcome', 'body' => 'Approved entry opens the turnstile and updates attendance.'],
        ],
    ],
    'closing' => [
        'title' => 'Get started with cloud access control', 'highlight' => '',
        'body' => 'Explore the platform with a 14-day trial. Find a smarter way to welcome your members.',
    ],
];
