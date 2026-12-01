<?php

// Textes d'administration de la page Analytics (preflow/analytics dans Folio). Un site modifie des clés isolées dans son propre lang/fr/analytics-admin.php.
return [
    'screen' => ['label' => 'Analytics'],
    'off' => 'Analytics est désactivé. Pour l\'activer, mettez \'enabled\' => true dans config/analytics.php.',
    'not_migrated' => 'Les tables d\'Analytics n\'existent pas encore. Créez-les avec php preflow migrate.',
    'period' => [
        'label' => 'Période',
        'from' => 'Du',
        'to' => 'Au',
        'apply' => 'Appliquer',
        'today' => 'Aujourd\'hui',
        '7d' => '7 derniers jours',
        '30d' => '30 derniers jours',
        'month' => 'Ce mois',
        'last-month' => 'Mois dernier',
        '12m' => '12 derniers mois',
        'custom' => 'Période libre',
        'problem' => [
            'order' => 'La date de début est après la date de fin. Affichage des 30 derniers jours.',
            'length' => 'Une période dure au plus 366 jours. Affichage des 30 derniers jours.',
            'date' => 'Saisissez les dates sous la forme année-mois-jour. Affichage des 30 derniers jours.',
            'future' => 'La date de fin est dans le futur. Affichage des 30 derniers jours.',
        ],
    ],
    'metric' => [
        'label' => 'Comptage',
        'visitors' => 'Visiteurs',
        'visits' => 'Visites',
        'page_views' => 'Pages vues',
    ],
    'chart' => [
        'title' => 'Évolution',
        'label' => 'Visiteurs par jour du :from au :to ; la ligne en pointillés est la période précédente.',
        'legend_period' => 'Cette période',
        'legend_previous' => 'Période précédente',
        'unit' => ['visitors' => 'visiteurs', 'visits' => 'visites', 'page_views' => 'pages vues'],
        'bar' => ':day : :value :unit',
        'bar_provisional' => ':day : :value :unit (peut encore changer)',
    ],
    'extension' => ['label' => 'Analytics'],
];
