<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'Gebruiker',
    'search' => [
        'placeholder_admin' => 'Zoek gebruikers op naam of e-mail...',
        'placeholder_staff' => 'Zoek leden (bijv.: class: yoga, plan: premium)',
        'hint' => 'Gebruik voorvoegsels zoals class: en plan: voor gerichte zoekopdrachten',
    ],
    'actions' => [
        'search' => 'Zoeken',
    ],
    'aria' => [
        'toggle_navigation' => 'Navigatie schakelen',
        'collapse_sidebar' => 'Zijbalk inklappen',
        'toggle_theme' => 'Thema wisselen',
    ],
    'notifications' => [
        'title' => 'Meldingen',
        'unread_updates' => '{1} :count ongelezen update|[2,*] :count ongelezen updates',
        'caught_up' => 'Je bent helemaal bijgewerkt.',
        'open_support_inbox' => 'Support-inbox openen',
        'open_member_support_inbox' => 'Ledenondersteuning openen',
        'open_support_tickets' => 'Supporttickets openen',
        'notification_settings' => 'Meldingsinstellingen',
    ],
    'quick_add' => [
        'label' => 'Snel toevoegen',
        'add_gym' => 'Sportschool toevoegen',
        'add_package' => 'Pakket toevoegen',
        'add_user' => 'Gebruiker toevoegen',
        'add_member' => 'Lid toevoegen',
        'schedule_class' => 'Les plannen',
    ],
    'account' => [
        'my_profile' => 'Mijn profiel',
        'settings' => 'Instellingen',
        'sign_out' => 'Uitloggen',
    ],
]);
