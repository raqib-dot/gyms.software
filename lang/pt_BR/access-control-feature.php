<?php

return [
    'title' => 'Controle de acesso na nuvem para academias | gyms.software',
    'description' => 'Proteja a entrada da academia com PIN, QR, impressão digital e RFID. Gerencie regras de acesso, confira fotos de entrada e veja quem está nas suas instalações em um único painel na nuvem.',
    'featuresLabel' => 'Recursos de controle de acesso',
    'hero' => [
        'eyebrow' => 'Recursos',
        'title' => 'Controle de acesso na nuvem',
        'highlight' => '',
        'subtitle' => 'Entrada segura.',
        'accent' => 'Acesso mais inteligente.',
        'body' => 'Entre com PIN, QR, impressão digital ou RFID na catraca. Cada entrada registra uma foto para você compará-la com a foto cadastrada do aluno e identificar mais cedo o compartilhamento de planos.',
        'cta' => 'Iniciar teste de 14 dias',
        'notes' => [
            0 => 'Sem taxas de configuração',
            1 => 'Compatível com catracas',
            2 => 'Acompanhamento de atividade ao vivo',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'keypad',
            'title' => 'Acesso por PIN',
            'body' => 'Entrada segura com códigos PIN pessoais',
            'target' => 'methods',
        ],
        1 => [
            'icon' => 'qr',
            'title' => 'Acesso por QR',
            'body' => 'Leia os códigos QR dos alunos pelo aplicativo',
            'target' => 'methods',
        ],
        2 => [
            'icon' => 'finger',
            'title' => 'Impressão digital',
            'body' => 'Acesso biométrico por impressão digital',
            'target' => 'methods',
        ],
        3 => [
            'icon' => 'rfid',
            'title' => 'RFID',
            'body' => 'Aproxime o cartão ou chaveiro RFID e entre',
            'target' => 'methods',
        ],
        4 => [
            'icon' => 'turnstile',
            'title' => 'Integração com catracas',
            'body' => 'Conecte catracas e equipamentos de acesso compatíveis',
            'target' => 'dashboard',
        ],
        5 => [
            'icon' => 'camera',
            'title' => 'Fotos de entrada',
            'body' => 'Registre uma foto em cada entrada',
            'target' => 'verification',
        ],
        6 => [
            'icon' => 'users',
            'title' => 'Quem está na academia',
            'body' => 'Veja quem está nas suas instalações em tempo real',
            'target' => 'live',
        ],
        7 => [
            'icon' => 'shield',
            'title' => 'Regras de acesso',
            'body' => 'Defina regras, limites e permissões',
            'target' => 'rules',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'dashboard',
            'eyebrow' => 'Controle simples, visibilidade completa',
            'title' => 'Controle cada entrada',
            'highlight' => 'em um único painel.',
            'body' => 'Gerencie pontos de acesso, entradas ao vivo, frequência e segurança em um só lugar. Veja quem entra e sai, monitore tentativas negadas e tenha uma visão completa das suas instalações em tempo real.',
            'bullets' => [
                0 => 'Registro de entradas ao vivo e acompanhamento de atividade',
                1 => 'Gerencie vários pontos de acesso e unidades',
                2 => 'Veja fotos dos alunos e o método de entrada',
                3 => 'Monitore tentativas negadas e alertas de segurança',
                4 => 'Acesse de qualquer lugar, em qualquer dispositivo',
            ],
            'link' => 'Veja na prática',
            'anchor' => 'feat-access',
        ],
        1 => [
            'id' => 'methods',
            'eyebrow' => 'Vários métodos de acesso',
            'title' => 'Ofereça todos os métodos de acesso.',
            'body' => 'Dê aos seus alunos formas flexíveis e seguras de entrar nas instalações, todas gerenciadas em um único sistema.',
            'bullets' => [
                0 => 'Códigos PIN para alunos e equipe',
                1 => 'Códigos QR pelo aplicativo do aluno ou passes impressos',
                2 => 'Acesso rápido e seguro por impressão digital',
                3 => 'Cartões, chaveiros ou pulseiras RFID',
            ],
            'link' => 'Conheça o controle de acesso',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'keypad',
                    'title' => 'Acesso por PIN',
                    'body' => 'Códigos PIN exclusivos para alunos e equipe',
                ],
                1 => [
                    'icon' => 'qr',
                    'title' => 'Acesso por código QR',
                    'body' => 'Leia pelo aplicativo do aluno ou em passes impressos',
                ],
                2 => [
                    'icon' => 'finger',
                    'title' => 'Acesso por impressão digital',
                    'body' => 'Entrada biométrica rápida e segura',
                ],
                3 => [
                    'icon' => 'rfid',
                    'title' => 'Acesso por RFID',
                    'body' => 'Aproxime cartões, chaveiros ou pulseiras',
                ],
            ],
        ],
        2 => [
            'id' => 'rules',
            'eyebrow' => 'Regras inteligentes',
            'title' => 'Regras de acesso que funcionam automaticamente.',
            'body' => 'Configure regras e permissões para controlar quem pode entrar, quando e onde. O sistema verifica a validade do plano, os limites de visitas e muito mais.',
            'bullets' => [
                0 => 'Verifique a validade do plano',
                1 => 'Defina dias e horários permitidos',
                2 => 'Controle os limites de visitas',
                3 => 'Gerencie o acesso por plano',
            ],
            'link' => 'Conheça as regras de acesso',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'lock',
                    'title' => 'Validade do plano',
                    'body' => 'Apenas alunos com planos ativos podem entrar',
                ],
                1 => [
                    'icon' => 'clock',
                    'title' => 'Horários permitidos',
                    'body' => 'Defina horários e dias de entrada',
                ],
                2 => [
                    'icon' => 'scan',
                    'title' => 'Limites de visitas',
                    'body' => 'Controle com que frequência os alunos podem entrar',
                ],
                3 => [
                    'icon' => 'users',
                    'title' => 'Níveis de acesso',
                    'body' => 'Regras diferentes para cada plano',
                ],
            ],
        ],
        3 => [
            'id' => 'verification',
            'eyebrow' => 'Evite o compartilhamento de planos',
            'title' => 'Uma foto em cada entrada.',
            'body' => 'Cada check-in registra uma imagem ao vivo para sua equipe comparar com a foto cadastrada do aluno. Identifique o compartilhamento de planos e acessos não autorizados, mantendo seu negócio seguro e justo.',
            'bullets' => [
                0 => 'Captura automática de fotos na entrada',
                1 => 'Confira ao lado da foto cadastrada',
                2 => 'Identifique o compartilhamento de planos',
                3 => 'Veja as fotos de entrada no painel',
            ],
            'link' => 'Saiba mais',
            'anchor' => 'feat-access',
        ],
        4 => [
            'id' => 'live',
            'eyebrow' => 'Visão das instalações ao vivo',
            'title' => 'Painel em tempo real de quem está na academia.',
            'body' => 'Veja exatamente quem está nas suas instalações agora, incluindo horário de entrada, método de acesso e unidade. Mantenha sua equipe informada e seus alunos seguros.',
            'bullets' => [
                0 => 'Presença de alunos ao vivo',
                1 => 'Horários de entrada e métodos de acesso',
                2 => 'Lotação e status dos pontos de acesso',
            ],
            'link' => 'Ver demonstração ao vivo',
            'anchor' => 'feat-access',
        ],
        5 => [
            'id' => 'setup',
            'eyebrow' => 'Flexível para qualquer estrutura',
            'title' => 'Controle de acesso para qualquer negócio.',
            'body' => 'Se você administra uma academia, várias unidades ou precisa de acesso 24/7, o gyms.software tem o que você precisa.',
            'bullets' => [
                0 => 'Instalações com uma única unidade',
                1 => 'Academias com várias unidades conectadas',
                2 => 'Acesso flexível para alunos 24/7',
            ],
            'link' => 'Veja todas as soluções',
            'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        0 => [
            'title' => 'Uma unidade',
            'body' => 'Ideal para academias e estúdios independentes.',
            'bullets' => [
                0 => '1 unidade',
                1 => 'Todos os métodos de acesso',
                2 => 'Um painel conectado',
            ],
        ],
        1 => [
            'title' => 'Várias unidades',
            'body' => 'Gerencie várias unidades em uma única plataforma.',
            'bullets' => [
                0 => 'Unidades conectadas',
                1 => 'Gestão centralizada',
                2 => 'Regras específicas por unidade',
            ],
        ],
        2 => [
            'title' => 'Acesso 24/7',
            'body' => 'Ideal para academias sem equipe presencial e acesso flexível.',
            'bullets' => [
                0 => 'Entrada autônoma dos alunos',
                1 => 'Regras de acesso automatizadas',
                2 => 'Monitoramento em tempo real',
            ],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Feito para um acesso seguro à academia',
        'title' => 'Uma instalação mais segura, inteligente e eficiente.',
        'body' => 'Faça da entrada segura parte natural de cada visita.',
        'items' => [
            0 => [
                'icon' => 'shield',
                'title' => 'Mais segurança',
                'body' => 'Identifique acessos não autorizados e planos compartilhados',
            ],
            1 => [
                'icon' => 'clock',
                'title' => 'Check-in mais rápido',
                'body' => 'Os alunos entram com rapidez e facilidade',
            ],
            2 => [
                'icon' => 'scan',
                'title' => 'Menos tarefas administrativas',
                'body' => 'Automatize o controle de acesso e economize tempo',
            ],
            3 => [
                'icon' => 'users',
                'title' => 'Responsabilidade dos alunos',
                'body' => 'Mantenha sua comunidade justa e responsável',
            ],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Feito para donos de academias',
        'title' => 'Uma recepção acolhedora. Uma entrada protegida.',
        'body' => 'Dê aos seus alunos liberdade para treinar como preferirem, com regras de entrada claras e a visibilidade de que sua equipe precisa. Uma chegada mais tranquila para eles. Mais tranquilidade para você.',
        'signature' => 'Sua academia. Suas regras.',
        'stats' => [
            0 => [
                'icon' => 'keypad',
                'value' => '4 formas',
                'label' => 'de fazer check-in',
            ],
            1 => [
                'icon' => 'camera',
                'value' => 'Cada entrada',
                'label' => 'um registro fotográfico',
            ],
            2 => [
                'icon' => 'clock',
                'value' => '24/7',
                'label' => 'acesso flexível',
            ],
            3 => [
                'icon' => 'shield',
                'value' => 'Um só lugar',
                'label' => 'visibilidade completa',
            ],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Uma experiência conectada',
        'title' => 'Da entrada ao seu painel.',
        'items' => [
            0 => [
                'time' => '01',
                'title' => 'Identificar',
                'body' => 'Os alunos usam PIN, código QR, impressão digital ou cartão RFID.',
            ],
            1 => [
                'time' => '02',
                'title' => 'Verificar',
                'body' => 'As regras de plano, horário de acesso e limite de visitas são verificadas.',
            ],
            2 => [
                'time' => '03',
                'title' => 'Registrar',
                'body' => 'Uma foto da entrada é salva para sua equipe conferir.',
            ],
            3 => [
                'time' => '04',
                'title' => 'Receber',
                'body' => 'A entrada aprovada libera a catraca e atualiza a frequência.',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Comece com o controle de acesso na nuvem',
        'highlight' => '',
        'body' => 'Explore a plataforma com um teste de 14 dias. Descubra uma forma mais inteligente de receber seus alunos.',
    ],
];
