<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'उपयोगकर्ता',
    'search' => [
        'placeholder_admin' => 'नाम या ईमेल से उपयोगकर्ता खोजें...',
        'placeholder_staff' => 'सदस्य खोजें (उदाहरण: class: yoga, plan: premium)',
        'hint' => 'लक्षित खोज के लिए class: और plan: जैसे प्रीफ़िक्स का उपयोग करें',
    ],
    'actions' => [
        'search' => 'खोजें',
    ],
    'aria' => [
        'toggle_navigation' => 'नेविगेशन टॉगल करें',
        'collapse_sidebar' => 'साइडबार समेटें',
        'toggle_theme' => 'थीम टॉगल करें',
    ],
    'notifications' => [
        'title' => 'सूचनाएं',
        'unread_updates' => '{1} :count अपठित अपडेट|[2,*] :count अपठित अपडेट',
        'caught_up' => 'आप सभी अपडेट देख चुके हैं।',
        'open_support_inbox' => 'सहायता इनबॉक्स खोलें',
        'open_member_support_inbox' => 'सदस्य सहायता इनबॉक्स खोलें',
        'open_support_tickets' => 'सहायता टिकट खोलें',
        'notification_settings' => 'सूचना सेटिंग्स',
    ],
    'quick_add' => [
        'label' => 'त्वरित जोड़ें',
        'add_gym' => 'जिम जोड़ें',
        'add_package' => 'पैकेज जोड़ें',
        'add_user' => 'उपयोगकर्ता जोड़ें',
        'add_member' => 'सदस्य जोड़ें',
        'schedule_class' => 'क्लास शेड्यूल करें',
    ],
    'account' => [
        'my_profile' => 'मेरी प्रोफ़ाइल',
        'settings' => 'सेटिंग्स',
        'sign_out' => 'साइन आउट करें',
    ],
]);
