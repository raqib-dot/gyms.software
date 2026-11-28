<?php

return [
    'title' => 'Contrôle d’accès cloud pour salles de sport | gyms.software',
    'description' => 'Sécurisez l’entrée de votre salle avec un code PIN, un QR code, une empreinte digitale ou le RFID. Gérez les règles d’accès, consultez les photos d’entrée et voyez qui est présent depuis un seul tableau de bord cloud.',
    'featuresLabel' => 'Fonctionnalités de contrôle d’accès',
    'hero' => [
        'eyebrow' => 'Fonctionnalités',
        'title' => 'Contrôle d’accès cloud',
        'highlight' => '',
        'subtitle' => 'Une entrée sécurisée.',
        'accent' => 'Un accès plus intelligent.',
        'body' => 'Entrez avec un code PIN, un QR code, une empreinte digitale ou le RFID au tourniquet. Chaque entrée déclenche une photo pour la comparer à celle enregistrée dans le profil de l’adhérent et repérer plus vite les abonnements partagés.',
        'cta' => 'Commencer l’essai de 14 jours',
        'notes' => [
            0 => 'Aucuns frais de configuration',
            1 => 'Compatible avec les tourniquets',
            2 => 'Suivi de l’activité en direct',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'keypad',
            'title' => 'Accès par code PIN',
            'body' => 'Une entrée sécurisée avec des codes PIN personnels',
            'target' => 'methods',
        ],
        1 => [
            'icon' => 'qr',
            'title' => 'Accès par QR code',
            'body' => 'Scannez les QR codes des adhérents depuis l’application',
            'target' => 'methods',
        ],
        2 => [
            'icon' => 'finger',
            'title' => 'Empreinte digitale',
            'body' => 'Accès biométrique par empreinte digitale',
            'target' => 'methods',
        ],
        3 => [
            'icon' => 'rfid',
            'title' => 'RFID',
            'body' => 'Présentez une carte ou un porte-clés RFID pour entrer',
            'target' => 'methods',
        ],
        4 => [
            'icon' => 'turnstile',
            'title' => 'Intégration aux tourniquets',
            'body' => 'Connectez des tourniquets et des équipements d’accès compatibles',
            'target' => 'dashboard',
        ],
        5 => [
            'icon' => 'camera',
            'title' => 'Photos d’entrée',
            'body' => 'Prenez une photo à chaque entrée',
            'target' => 'verification',
        ],
        6 => [
            'icon' => 'users',
            'title' => 'Présences en direct',
            'body' => 'Voyez qui est présent dans votre établissement en temps réel',
            'target' => 'live',
        ],
        7 => [
            'icon' => 'shield',
            'title' => 'Règles d’accès',
            'body' => 'Définissez les règles, limites et autorisations',
            'target' => 'rules',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'dashboard',
            'eyebrow' => 'Un contrôle simple, une visibilité complète',
            'title' => 'Contrôlez chaque entrée',
            'highlight' => 'depuis un seul tableau de bord.',
            'body' => 'Gérez les points d’accès, les entrées en direct, les présences et la sécurité au même endroit. Voyez qui entre et sort, surveillez les tentatives refusées et obtenez une vue complète de votre établissement en temps réel.',
            'bullets' => [
                0 => 'Flux des entrées et suivi de l’activité en direct',
                1 => 'Gérez plusieurs points d’accès et sites',
                2 => 'Consultez les photos des adhérents et leur méthode d’entrée',
                3 => 'Surveillez les tentatives refusées et les alertes de sécurité',
                4 => 'Accédez au système partout, depuis n’importe quel appareil',
            ],
            'link' => 'Voir en action',
            'anchor' => 'feat-access',
        ],
        1 => [
            'id' => 'methods',
            'eyebrow' => 'Plusieurs méthodes d’accès',
            'title' => 'Prenez en charge toutes les méthodes d’accès.',
            'body' => 'Offrez à vos adhérents des moyens souples et sécurisés d’entrer dans votre établissement, tous gérés dans un seul système.',
            'bullets' => [
                0 => 'Codes PIN pour les adhérents et le personnel',
                1 => 'QR codes depuis l’application adhérent ou sur des pass imprimés',
                2 => 'Accès rapide et sécurisé par empreinte digitale',
                3 => 'Cartes, porte-clés ou bracelets RFID',
            ],
            'link' => 'Découvrir le contrôle d’accès',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'keypad',
                    'title' => 'Accès par code PIN',
                    'body' => 'Codes PIN uniques pour les adhérents et le personnel',
                ],
                1 => [
                    'icon' => 'qr',
                    'title' => 'Accès par QR code',
                    'body' => 'Scannez depuis l’application adhérent ou des pass imprimés',
                ],
                2 => [
                    'icon' => 'finger',
                    'title' => 'Accès par empreinte digitale',
                    'body' => 'Entrée biométrique rapide et sécurisée',
                ],
                3 => [
                    'icon' => 'rfid',
                    'title' => 'Accès RFID',
                    'body' => 'Présentez une carte, un porte-clés ou un bracelet',
                ],
            ],
        ],
        2 => [
            'id' => 'rules',
            'eyebrow' => 'Des règles intelligentes',
            'title' => 'Des règles d’accès qui s’appliquent automatiquement.',
            'body' => 'Configurez les règles et autorisations pour contrôler qui peut entrer, quand et où. Le système vérifie la validité de l’abonnement, les limites de visites et bien plus encore.',
            'bullets' => [
                0 => 'Vérifiez la validité de l’abonnement',
                1 => 'Définissez les jours et horaires autorisés',
                2 => 'Contrôlez les limites de visites',
                3 => 'Gérez l’accès selon la formule d’abonnement',
            ],
            'link' => 'Découvrir les règles d’accès',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'lock',
                    'title' => 'Validité de l’abonnement',
                    'body' => 'Seuls les adhérents avec un abonnement actif peuvent entrer',
                ],
                1 => [
                    'icon' => 'clock',
                    'title' => 'Horaires autorisés',
                    'body' => 'Définissez les horaires et jours d’entrée',
                ],
                2 => [
                    'icon' => 'scan',
                    'title' => 'Limites de visites',
                    'body' => 'Contrôlez la fréquence d’accès des adhérents',
                ],
                3 => [
                    'icon' => 'users',
                    'title' => 'Niveaux d’accès',
                    'body' => 'Des règles différentes selon les formules d’abonnement',
                ],
            ],
        ],
        3 => [
            'id' => 'verification',
            'eyebrow' => 'Empêchez le partage d’abonnements',
            'title' => 'Une photo à chaque entrée.',
            'body' => 'Chaque pointage prend une photo en direct que votre équipe peut comparer à celle du profil de l’adhérent. Repérez les abonnements partagés et les accès non autorisés pour protéger votre activité et garantir une utilisation équitable.',
            'bullets' => [
                0 => 'Prise de photo automatique à l’entrée',
                1 => 'Comparez avec la photo enregistrée',
                2 => 'Repérez les abonnements partagés',
                3 => 'Consultez les photos d’entrée dans votre tableau de bord',
            ],
            'link' => 'En savoir plus',
            'anchor' => 'feat-access',
        ],
        4 => [
            'id' => 'live',
            'eyebrow' => 'Vue de l’établissement en direct',
            'title' => 'Tableau de bord des présences en temps réel.',
            'body' => 'Voyez exactement qui est présent dans votre établissement, avec l’heure d’entrée, la méthode d’accès et le site. Gardez votre équipe informée et vos adhérents en sécurité.',
            'bullets' => [
                0 => 'Présence des adhérents en direct',
                1 => 'Heures d’entrée et méthodes d’accès',
                2 => 'Capacité et état des points d’accès',
            ],
            'link' => 'Voir la démonstration en direct',
            'anchor' => 'feat-access',
        ],
        5 => [
            'id' => 'setup',
            'eyebrow' => 'Flexible pour toutes les configurations',
            'title' => 'Un contrôle d’accès pour chaque activité.',
            'body' => 'Que vous gériez une seule salle, plusieurs sites ou un accès 24/7, gyms.software répond à vos besoins.',
            'bullets' => [
                0 => 'Établissements sur un seul site',
                1 => 'Salles connectées sur plusieurs sites',
                2 => 'Accès flexible pour les adhérents 24/7',
            ],
            'link' => 'Voir toutes les solutions',
            'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        0 => [
            'title' => 'Un seul site',
            'body' => 'Idéal pour les salles et studios indépendants.',
            'bullets' => [
                0 => '1 site',
                1 => 'Toutes les méthodes d’accès',
                2 => 'Un tableau de bord connecté',
            ],
        ],
        1 => [
            'title' => 'Plusieurs sites',
            'body' => 'Gérez plusieurs sites depuis une seule plateforme.',
            'bullets' => [
                0 => 'Sites connectés',
                1 => 'Gestion centralisée',
                2 => 'Règles propres à chaque site',
            ],
        ],
        2 => [
            'title' => 'Accès 24/7',
            'body' => 'Idéal pour les salles sans personnel et les accès flexibles.',
            'bullets' => [
                0 => 'Entrée autonome des adhérents',
                1 => 'Règles d’accès automatisées',
                2 => 'Surveillance en temps réel',
            ],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Conçu pour sécuriser l’accès aux salles de sport',
        'title' => 'Un établissement plus sûr, plus intelligent et plus efficace.',
        'body' => 'Faites de l’entrée sécurisée une habitude à chaque visite.',
        'items' => [
            0 => [
                'icon' => 'shield',
                'title' => 'Une meilleure sécurité',
                'body' => 'Repérez les accès non autorisés et les abonnements partagés',
            ],
            1 => [
                'icon' => 'clock',
                'title' => 'Un pointage plus rapide',
                'body' => 'Les adhérents entrent rapidement et facilement',
            ],
            2 => [
                'icon' => 'scan',
                'title' => 'Moins d’administratif',
                'body' => 'Automatisez le contrôle d’accès et gagnez du temps',
            ],
            3 => [
                'icon' => 'users',
                'title' => 'Des adhérents responsables',
                'body' => 'Préservez une communauté équitable et responsable',
            ],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Conçu pour les propriétaires de salles de sport',
        'title' => 'Un accueil chaleureux. Une entrée sous contrôle.',
        'body' => 'Offrez à vos adhérents la liberté de s’entraîner à leur rythme, avec des règles d’accès claires et la visibilité nécessaire à votre équipe. Une arrivée plus fluide pour eux. Plus de sérénité pour vous.',
        'signature' => 'Votre établissement. Vos règles.',
        'stats' => [
            0 => [
                'icon' => 'keypad',
                'value' => '4 façons',
                'label' => 'de pointer à l’entrée',
            ],
            1 => [
                'icon' => 'camera',
                'value' => 'Chaque entrée',
                'label' => 'une photo enregistrée',
            ],
            2 => [
                'icon' => 'clock',
                'value' => '24/7',
                'label' => 'un accès flexible',
            ],
            3 => [
                'icon' => 'shield',
                'value' => 'Un seul endroit',
                'label' => 'une visibilité complète',
            ],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Une expérience connectée',
        'title' => 'De la porte à votre tableau de bord.',
        'items' => [
            0 => [
                'time' => '01',
                'title' => 'Identifier',
                'body' => 'Les adhérents utilisent leur code PIN, QR code, empreinte digitale ou carte RFID.',
            ],
            1 => [
                'time' => '02',
                'title' => 'Vérifier',
                'body' => 'Les règles d’abonnement, d’horaires d’accès et de limites de visites sont vérifiées.',
            ],
            2 => [
                'time' => '03',
                'title' => 'Photographier',
                'body' => 'Une photo d’entrée est enregistrée pour être consultée par votre équipe.',
            ],
            3 => [
                'time' => '04',
                'title' => 'Accueillir',
                'body' => 'Une entrée autorisée ouvre le tourniquet et met à jour les présences.',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Adoptez le contrôle d’accès cloud',
        'highlight' => '',
        'body' => 'Explorez la plateforme avec un essai de 14 jours. Découvrez une façon plus intelligente d’accueillir vos adhérents.',
    ],
];
