<?php

// The block library's texts: block names, descriptions and groups, field labels, help texts and
// select options, column layouts and column labels, in the editor and in a site's own use. A site
// changes single keys in its own lang/fr/block-library.php.
return [
    'groups' => [
        'content' => 'Contenu',
        'layout' => 'Mise en page',
    ],
    'columns' => [
        'label' => 'Colonnes',
        'columns' => 'Colonnes',
        // One column of a layout; :n is its number (1, 2, …).
        'column' => 'Colonne :n',
    ],
    'layouts' => [
        'full' => 'Pleine largeur',
    ],
    'text' => [
        'label' => 'Texte',
        'description' => 'Texte mis en forme : paragraphes, titres, listes et liens.',
        'fields' => [
            'text' => ['label' => 'Texte'],
        ],
    ],
    'quote' => [
        'label' => 'Citation',
        // Between the author and the source in the caption ("Ada Lovelace, Notes").
        'separator' => ', ',
        'description' => 'Une citation, avec son auteur et sa source.',
        'fields' => [
            'quote' => ['label' => 'Citation'],
            'author' => ['label' => 'Auteur'],
            'source' => ['label' => 'Source', 'help' => 'D’où elle vient, par exemple un livre, une conférence ou un site web.'],
        ],
    ],
    'divider' => [
        'label' => 'Séparateur',
        'description' => 'Une ligne ou un espace entre deux sections.',
        'fields' => [
            'kind' => ['label' => 'Type', 'help' => 'Une ligne se voit ; un espace ajoute seulement de la place.'],
            'size' => ['label' => 'Taille', 'help' => 'La place qu’il occupe.'],
        ],
        'options' => [
            'kind' => ['line' => 'Ligne', 'space' => 'Espace'],
            'size' => ['s' => 'Petit', 'm' => 'Moyen', 'l' => 'Grand'],
        ],
    ],
];
