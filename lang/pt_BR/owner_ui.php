<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'Usuário',
    'search' => [
        'placeholder_admin' => 'Pesquisar usuários por nome ou e-mail...',
        'placeholder_staff' => 'Pesquisar membros (ex: class: yoga, plan: premium)',
        'hint' => 'Use prefixos como class: e plan: para pesquisa direcionada',
    ],
    'actions' => [
        'search' => 'Pesquisar',
    ],
    'aria' => [
        'toggle_navigation' => 'Alternar navegação',
        'collapse_sidebar' => 'Recolher barra lateral',
        'toggle_theme' => 'Alternar tema',
    ],
    'notifications' => [
        'title' => 'Notificações',
        'unread_updates' => '{1} :count atualização não lida|[2,*] :count atualizações não lidas',
        'caught_up' => 'Você está em dia.',
        'open_support_inbox' => 'Abrir caixa de suporte',
        'open_member_support_inbox' => 'Abrir suporte de membros',
        'open_support_tickets' => 'Abrir tickets de suporte',
        'notification_settings' => 'Configurações de notificação',
    ],
    'quick_add' => [
        'label' => 'Adicionar rápido',
        'add_gym' => 'Adicionar academia',
        'add_package' => 'Adicionar pacote',
        'add_user' => 'Adicionar usuário',
        'add_member' => 'Adicionar membro',
        'schedule_class' => 'Agendar aula',
    ],
    'account' => [
        'my_profile' => 'Meu perfil',
        'settings' => 'Configurações',
        'sign_out' => 'Sair',
    ],
]);
