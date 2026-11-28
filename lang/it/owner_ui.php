<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'Utente',
    'search' => [
        'placeholder_admin' => 'Cerca utenti per nome o email...',
        'placeholder_staff' => 'Cerca membri (es: class: yoga, plan: premium)',
        'hint' => 'Usa prefissi come class: e plan: per una ricerca mirata',
    ],
    'actions' => [
        'search' => 'Cerca',
    ],
    'aria' => [
        'toggle_navigation' => 'Attiva/disattiva navigazione',
        'collapse_sidebar' => 'Comprimi barra laterale',
        'toggle_theme' => 'Cambia tema',
    ],
    'notifications' => [
        'title' => 'Notifiche',
        'unread_updates' => '{1} :count aggiornamento non letto|[2,*] :count aggiornamenti non letti',
        'caught_up' => 'Sei aggiornato.',
        'open_support_inbox' => 'Apri casella supporto',
        'open_member_support_inbox' => 'Apri supporto membri',
        'open_support_tickets' => 'Apri ticket di supporto',
        'notification_settings' => 'Impostazioni notifiche',
    ],
    'quick_add' => [
        'label' => 'Aggiunta rapida',
        'add_gym' => 'Aggiungi palestra',
        'add_package' => 'Aggiungi pacchetto',
        'add_user' => 'Aggiungi utente',
        'add_member' => 'Aggiungi membro',
        'schedule_class' => 'Programma lezione',
    ],
    'account' => [
        'my_profile' => 'Il mio profilo',
        'settings' => 'Impostazioni',
        'sign_out' => 'Esci',
    ],
]);
