<?php

return [
    'title' => 'Toegangscontrole in de cloud voor sportscholen | gyms.software',
    'description' => 'Beveilig de toegang tot je sportschool met PIN, QR, vingerafdruk en RFID. Beheer toegangsregels, bekijk toegangsfoto’s en zie wie er binnen is vanuit één clouddashboard.',
    'featuresLabel' => 'Functies voor toegangscontrole',
    'hero' => [
        'eyebrow' => 'Functies',
        'title' => 'Toegangscontrole in de cloud',
        'highlight' => '',
        'subtitle' => 'Veilig naar binnen.',
        'accent' => 'Slimmere toegang.',
        'body' => 'Meld je aan met PIN, QR, vingerafdruk of RFID bij het toegangspoortje. Bij elke binnenkomst wordt een foto gemaakt die je kunt vergelijken met de geregistreerde ledenfoto, zodat je gedeelde lidmaatschappen eerder herkent.',
        'cta' => 'Start de proefperiode van 14 dagen',
        'notes' => [
            0 => 'Geen instelkosten',
            1 => 'Geschikt voor toegangspoortjes',
            2 => 'Live activiteiten volgen',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'keypad',
            'title' => 'Toegang met PIN',
            'body' => 'Veilig naar binnen met persoonlijke PIN-codes',
            'target' => 'methods',
        ],
        1 => [
            'icon' => 'qr',
            'title' => 'Toegang met QR',
            'body' => 'Scan QR-codes van leden vanuit de app',
            'target' => 'methods',
        ],
        2 => [
            'icon' => 'finger',
            'title' => 'Vingerafdruk',
            'body' => 'Biometrische toegang met vingerafdruk',
            'target' => 'methods',
        ],
        3 => [
            'icon' => 'rfid',
            'title' => 'RFID',
            'body' => 'Houd een RFID-pas of -tag tegen de lezer en loop door',
            'target' => 'methods',
        ],
        4 => [
            'icon' => 'turnstile',
            'title' => 'Integratie met toegangspoortjes',
            'body' => 'Koppel geschikte toegangspoortjes en toegangsapparatuur',
            'target' => 'dashboard',
        ],
        5 => [
            'icon' => 'camera',
            'title' => 'Toegangsfoto’s',
            'body' => 'Maak bij elke binnenkomst een foto',
            'target' => 'verification',
        ],
        6 => [
            'icon' => 'users',
            'title' => 'Live zien wie er binnen is',
            'body' => 'Zie in realtime wie er in je vestiging is',
            'target' => 'live',
        ],
        7 => [
            'icon' => 'shield',
            'title' => 'Toegangsregels',
            'body' => 'Stel regels, limieten en rechten in',
            'target' => 'rules',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'dashboard',
            'eyebrow' => 'Eenvoudige bediening, volledig inzicht',
            'title' => 'Beheer elke binnenkomst',
            'highlight' => 'vanuit één dashboard.',
            'body' => 'Beheer toegangspunten, live binnenkomsten, aanwezigheid en beveiliging op één plek. Zie wie er komt en gaat, houd geweigerde pogingen bij en krijg in realtime een volledig overzicht van je vestiging.',
            'bullets' => [
                0 => 'Live toegangsoverzicht en activiteiten volgen',
                1 => 'Beheer meerdere toegangspunten en vestigingen',
                2 => 'Bekijk ledenfoto’s en de gebruikte toegangsmethode',
                3 => 'Houd geweigerde pogingen en beveiligingsmeldingen bij',
                4 => 'Overal toegankelijk, op elk apparaat',
            ],
            'link' => 'Bekijk hoe het werkt',
            'anchor' => 'feat-access',
        ],
        1 => [
            'id' => 'methods',
            'eyebrow' => 'Meerdere toegangsmethoden',
            'title' => 'Ondersteun elke toegangsmethode.',
            'body' => 'Geef je leden flexibele en veilige manieren om binnen te komen, allemaal beheerd vanuit één systeem.',
            'bullets' => [
                0 => 'PIN-codes voor leden en medewerkers',
                1 => 'QR-codes vanuit de ledenapp of op geprinte toegangsbewijzen',
                2 => 'Snel en veilig toegang met vingerafdruk',
                3 => 'RFID-passen, tags of polsbandjes',
            ],
            'link' => 'Ontdek toegangscontrole',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'keypad',
                    'title' => 'Toegang met PIN',
                    'body' => 'Unieke PIN-codes voor leden en medewerkers',
                ],
                1 => [
                    'icon' => 'qr',
                    'title' => 'Toegang met QR-code',
                    'body' => 'Scan vanuit de ledenapp of vanaf geprinte toegangsbewijzen',
                ],
                2 => [
                    'icon' => 'finger',
                    'title' => 'Toegang met vingerafdruk',
                    'body' => 'Snel en veilig biometrisch naar binnen',
                ],
                3 => [
                    'icon' => 'rfid',
                    'title' => 'Toegang met RFID',
                    'body' => 'Houd een pas, tag of polsbandje tegen de lezer',
                ],
            ],
        ],
        2 => [
            'id' => 'rules',
            'eyebrow' => 'Slimme regels',
            'title' => 'Toegangsregels die automatisch werken.',
            'body' => 'Stel regels en rechten in om te bepalen wie waar en wanneer naar binnen mag. Het systeem controleert de lidmaatschapsstatus, bezoeklimieten en meer.',
            'bullets' => [
                0 => 'Controleer de geldigheid van het lidmaatschap',
                1 => 'Stel toegestane dagen en tijden in',
                2 => 'Beheer bezoeklimieten',
                3 => 'Beheer toegang per lidmaatschapsplan',
            ],
            'link' => 'Ontdek toegangsregels',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'lock',
                    'title' => 'Geldigheid van het lidmaatschap',
                    'body' => 'Alleen leden met een actief lidmaatschap mogen naar binnen',
                ],
                1 => [
                    'icon' => 'clock',
                    'title' => 'Toegestane tijden',
                    'body' => 'Stel toegangstijden en -dagen in',
                ],
                2 => [
                    'icon' => 'scan',
                    'title' => 'Bezoeklimieten',
                    'body' => 'Bepaal hoe vaak leden naar binnen mogen',
                ],
                3 => [
                    'icon' => 'users',
                    'title' => 'Toegangsniveaus',
                    'body' => 'Verschillende regels voor verschillende lidmaatschapsplannen',
                ],
            ],
        ],
        3 => [
            'id' => 'verification',
            'eyebrow' => 'Voorkom het delen van lidmaatschappen',
            'title' => 'Een foto bij elke binnenkomst.',
            'body' => 'Bij elke check-in wordt een actuele foto gemaakt die je team kan vergelijken met de geregistreerde ledenfoto. Herken gedeelde lidmaatschappen en onbevoegde toegang en houd je bedrijf veilig en eerlijk.',
            'bullets' => [
                0 => 'Automatisch een foto maken bij binnenkomst',
                1 => 'Vergelijk met de geregistreerde foto',
                2 => 'Herken gedeelde lidmaatschappen',
                3 => 'Bekijk toegangsfoto’s in je dashboard',
            ],
            'link' => 'Meer informatie',
            'anchor' => 'feat-access',
        ],
        4 => [
            'id' => 'live',
            'eyebrow' => 'Live overzicht van je vestiging',
            'title' => 'Een dashboard dat in realtime laat zien wie er binnen is.',
            'body' => 'Zie precies wie er nu in je vestiging is, inclusief inchecktijd, toegangsmethode en locatie. Houd je team op de hoogte en je leden veilig.',
            'bullets' => [
                0 => 'Live aanwezigheid van leden',
                1 => 'Binnenkomsttijden en toegangsmethoden',
                2 => 'Capaciteit en status van toegangspunten',
            ],
            'link' => 'Bekijk de live demo',
            'anchor' => 'feat-access',
        ],
        5 => [
            'id' => 'setup',
            'eyebrow' => 'Flexibel voor elke opzet',
            'title' => 'Toegangscontrole voor elk bedrijf.',
            'body' => 'Of je nu één sportschool of meerdere vestigingen beheert of toegang 24/7 nodig hebt, gyms.software biedt de oplossing.',
            'bullets' => [
                0 => 'Bedrijven met één vestiging',
                1 => 'Verbonden sportscholen met meerdere vestigingen',
                2 => 'Flexibele toegang voor leden 24/7',
            ],
            'link' => 'Bekijk alle oplossingen',
            'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        0 => [
            'title' => 'Eén vestiging',
            'body' => 'Ideaal voor zelfstandige sportscholen en studio’s.',
            'bullets' => [
                0 => '1 vestiging',
                1 => 'Alle toegangsmethoden',
                2 => 'Eén verbonden dashboard',
            ],
        ],
        1 => [
            'title' => 'Meerdere vestigingen',
            'body' => 'Beheer meerdere vestigingen vanuit één platform.',
            'bullets' => [
                0 => 'Verbonden vestigingen',
                1 => 'Centraal beheer',
                2 => 'Regels per vestiging',
            ],
        ],
        2 => [
            'title' => 'Toegang 24/7',
            'body' => 'Ideaal voor onbemande sportscholen en flexibele toegang.',
            'bullets' => [
                0 => 'Leden gaan zelfstandig naar binnen',
                1 => 'Geautomatiseerde toegangsregels',
                2 => 'Bewaking in realtime',
            ],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Ontwikkeld voor veilige toegang tot sportscholen',
        'title' => 'Een veiligere, slimmere en efficiëntere vestiging.',
        'body' => 'Maak veilige toegang een vanzelfsprekend onderdeel van elk bezoek.',
        'items' => [
            0 => [
                'icon' => 'shield',
                'title' => 'Betere beveiliging',
                'body' => 'Herken onbevoegde toegang en gedeelde lidmaatschappen',
            ],
            1 => [
                'icon' => 'clock',
                'title' => 'Sneller inchecken',
                'body' => 'Leden komen snel en eenvoudig binnen',
            ],
            2 => [
                'icon' => 'scan',
                'title' => 'Minder administratie',
                'body' => 'Automatiseer toegangscontrole en bespaar tijd',
            ],
            3 => [
                'icon' => 'users',
                'title' => 'Verantwoordelijke leden',
                'body' => 'Houd je community eerlijk en verantwoordelijk',
            ],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Gemaakt voor sportschooleigenaren',
        'title' => 'Een warm welkom. Een bewaakte deur.',
        'body' => 'Geef je leden de vrijheid om op hun eigen manier te trainen, met duidelijke toegangsregels en het inzicht dat je team nodig heeft. Soepeler binnenkomen voor hen. Meer rust voor jou.',
        'signature' => 'Jouw vestiging. Jouw regels.',
        'stats' => [
            0 => [
                'icon' => 'keypad',
                'value' => '4 manieren',
                'label' => 'om in te checken',
            ],
            1 => [
                'icon' => 'camera',
                'value' => 'Elke binnenkomst',
                'label' => 'vastgelegd op foto',
            ],
            2 => [
                'icon' => 'clock',
                'value' => '24/7',
                'label' => 'flexibele toegang',
            ],
            3 => [
                'icon' => 'shield',
                'value' => 'Eén plek',
                'label' => 'volledig inzicht',
            ],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Eén verbonden ervaring',
        'title' => 'Van de deur naar je dashboard.',
        'items' => [
            0 => [
                'time' => '01',
                'title' => 'Identificeren',
                'body' => 'Leden gebruiken hun PIN, QR-code, vingerafdruk of RFID-pas.',
            ],
            1 => [
                'time' => '02',
                'title' => 'Controleren',
                'body' => 'Je regels voor lidmaatschappen, toegangstijden en bezoeklimieten worden gecontroleerd.',
            ],
            2 => [
                'time' => '03',
                'title' => 'Vastleggen',
                'body' => 'Er wordt een toegangsfoto opgeslagen die je team kan bekijken.',
            ],
            3 => [
                'time' => '04',
                'title' => 'Verwelkomen',
                'body' => 'Bij goedgekeurde toegang gaat het poortje open en wordt de aanwezigheid bijgewerkt.',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Aan de slag met toegangscontrole in de cloud',
        'highlight' => '',
        'body' => 'Ontdek het platform met een proefperiode van 14 dagen. Vind een slimmere manier om je leden te verwelkomen.',
    ],
];
