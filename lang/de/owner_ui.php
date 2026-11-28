<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'Benutzer',
    'search' => [
        'placeholder_admin' => 'Benutzer nach Name oder E-Mail suchen...',
        'placeholder_staff' => 'Mitglieder suchen (z. B. class: yoga, plan: premium)',
        'hint' => 'Verwende Präfixe wie class: und plan: für gezielte Suche',
    ],
    'actions' => [
        'search' => 'Suchen',
    ],
    'aria' => [
        'toggle_navigation' => 'Navigation umschalten',
        'collapse_sidebar' => 'Seitenleiste einklappen',
        'toggle_theme' => 'Design umschalten',
    ],
    'notifications' => [
        'title' => 'Benachrichtigungen',
        'unread_updates' => '{1} :count ungelesenes Update|[2,*] :count ungelesene Updates',
        'caught_up' => 'Du bist auf dem neuesten Stand.',
        'open_support_inbox' => 'Support-Postfach öffnen',
        'open_member_support_inbox' => 'Mitglieder-Support öffnen',
        'open_support_tickets' => 'Support-Tickets öffnen',
        'notification_settings' => 'Benachrichtigungseinstellungen',
    ],
    'quick_add' => [
        'label' => 'Schnell hinzufügen',
        'add_gym' => 'Studio hinzufügen',
        'add_package' => 'Paket hinzufügen',
        'add_user' => 'Benutzer hinzufügen',
        'add_member' => 'Mitglied hinzufügen',
        'schedule_class' => 'Kurs planen',
    ],
    'account' => [
        'my_profile' => 'Mein Profil',
        'settings' => 'Einstellungen',
        'sign_out' => 'Abmelden',
    ],
]);
