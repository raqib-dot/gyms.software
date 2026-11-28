<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'Utilisateur',
    'search' => [
        'placeholder_admin' => 'Rechercher des utilisateurs par nom ou e-mail...',
        'placeholder_staff' => 'Rechercher des membres (ex: class: yoga, plan: premium)',
        'hint' => 'Utilisez des préfixes comme class: et plan: pour cibler la recherche',
    ],
    'actions' => [
        'search' => 'Rechercher',
    ],
    'aria' => [
        'toggle_navigation' => 'Basculer la navigation',
        'collapse_sidebar' => 'Réduire la barre latérale',
        'toggle_theme' => 'Basculer le thème',
    ],
    'notifications' => [
        'title' => 'Notifications',
        'unread_updates' => '{1} :count mise à jour non lue|[2,*] :count mises à jour non lues',
        'caught_up' => 'Vous êtes à jour.',
        'open_support_inbox' => 'Ouvrir la boîte de support',
        'open_member_support_inbox' => 'Ouvrir le support membres',
        'open_support_tickets' => 'Ouvrir les tickets support',
        'notification_settings' => 'Paramètres de notification',
    ],
    'quick_add' => [
        'label' => 'Ajout rapide',
        'add_gym' => 'Ajouter une salle',
        'add_package' => 'Ajouter un forfait',
        'add_user' => 'Ajouter un utilisateur',
        'add_member' => 'Ajouter un membre',
        'schedule_class' => 'Planifier un cours',
    ],
    'account' => [
        'my_profile' => 'Mon profil',
        'settings' => 'Paramètres',
        'sign_out' => 'Se déconnecter',
    ],
]);
