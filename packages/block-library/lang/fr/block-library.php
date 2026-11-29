<?php

// The block library's texts: block names, descriptions and groups, field labels, help texts and
// select options, column layouts and column labels, in the editor and in a site's own use. A site
// changes single keys in its own lang/fr/block-library.php.
return [
    'groups' => [
        'content' => 'Contenu',
        'media' => 'Médias',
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
    'hero' => [
        'label' => 'Bannière',
        'description' => 'L’ouverture d’une section : un titre, un court texte, un bouton et une image à côté.',
        'fields' => [
            'title' => ['label' => 'Titre'],
            'text' => ['label' => 'Texte'],
            'image' => ['label' => 'Image', 'help' => 'À côté du texte sur les écrans larges, au-dessus sur les écrans étroits. Son texte alternatif vient de la médiathèque.'],
            'button' => ['label' => 'Bouton', 'help' => 'Affiché quand le lien a un libellé.'],
        ],
    ],
    'text' => [
        'label' => 'Texte',
        'description' => 'Texte mis en forme : paragraphes, titres, listes et liens.',
        'fields' => [
            'text' => ['label' => 'Texte'],
        ],
    ],
    'image' => [
        'label' => 'Image',
        'description' => 'Une image de la médiathèque, avec une légende.',
        'fields' => [
            'image' => ['label' => 'Image', 'help' => 'Son texte alternatif vient de la médiathèque.'],
            'caption' => ['label' => 'Légende'],
            'width' => ['label' => 'Largeur', 'help' => 'Aussi large que le texte, plus large, ou toute la largeur.'],
        ],
        'options' => [
            'width' => ['content' => 'Aussi large que le texte', 'wide' => 'Large', 'full' => 'Pleine largeur'],
        ],
    ],
    'gallery' => [
        'label' => 'Galerie',
        'description' => 'Plusieurs images en grille ; chacune s’ouvre en grand.',
        'fields' => [
            'images' => ['label' => 'Images', 'help' => 'Leurs textes alternatifs viennent de la médiathèque.'],
            'columns' => ['label' => 'Colonnes'],
            'lightbox' => ['label' => 'Ouvrir dans une visionneuse', 'help' => 'Un clic affiche l’image en grand sur la page, avec des boutons vers la précédente et la suivante. Désactivé : un clic ouvre le fichier de l’image.'],
        ],
        'options' => [
            'columns' => ['2' => '2 colonnes', '3' => '3 colonnes', '4' => '4 colonnes'],
        ],
        // A thumbnail's name when its image has no alt text in the page's language, and the
        // lightbox's position as it moves; :n is the image's number, :count how many there are.
        'open' => 'Image :n sur :count',
        // The lightbox's dialog and its buttons, as a screen reader announces them.
        'lightbox' => [
            'label' => 'Visionneuse d’images',
            'close' => 'Fermer',
            'previous' => 'Image précédente',
            'next' => 'Image suivante',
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
