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
    'quotes' => [
        'label' => 'Citations',
        'description' => 'Plusieurs citations côte à côte, sur une à trois colonnes.',
        'fields' => [
            'quotes' => ['label' => 'Citations'],
            'columns' => ['label' => 'Colonnes'],
        ],
        'options' => [
            'columns' => ['1' => '1 colonne', '2' => '2 colonnes', '3' => '3 colonnes'],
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
    'call_to_action' => [
        'label' => 'Appel à l’action',
        'description' => 'Un titre, un court texte et un bouton, avec un second bouton si vous le souhaitez.',
        'fields' => [
            'title' => ['label' => 'Titre'],
            'text' => ['label' => 'Texte'],
            'button' => ['label' => 'Bouton', 'help' => 'Où il mène et ce qu’il dit. Sans libellé, le bloc n’est pas affiché.'],
            'has_second' => ['label' => 'Second bouton'],
            'second_button' => ['label' => 'Second bouton', 'help' => 'Affiché à côté du premier, plus discret.'],
        ],
    ],
    'cards' => [
        'label' => 'Cartes',
        'description' => 'Des cartes en grille, chacune avec un titre, un texte, une image et un lien.',
        'fields' => [
            'title' => ['label' => 'Titre'],
            'cards' => ['label' => 'Cartes'],
            'columns' => ['label' => 'Colonnes'],
            'image_style' => ['label' => 'Style d\'image', 'help' => 'Les logos montrent l\'image entière, sans recadrage.'],
        ],
        'options' => [
            'columns' => ['2' => '2 colonnes', '3' => '3 colonnes', '4' => '4 colonnes'],
            'image_style' => ['cover' => 'Remplissage (recadrée)', 'logo' => 'Logo (image entière)'],
        ],
    ],
    'card' => [
        'label' => 'Carte',
        'description' => 'Une carte : un titre, un texte, une image et un lien.',
        'fields' => [
            'title' => ['label' => 'Titre', 'help' => 'Vide : le titre de la page liée. Une carte sans titre n’est pas affichée.'],
            'text' => ['label' => 'Texte'],
            'body' => ['label' => 'Contenu', 'help' => 'Texte mis en forme sous le texte : gras, liens, listes.'],
            'image' => ['label' => 'Image', 'help' => 'Au-dessus du titre. Son texte alternatif vient de la médiathèque.'],
            'link' => ['label' => 'Lien', 'help' => 'Un clic n’importe où sur la carte le suit. Le titre de la carte nomme le lien ; le libellé propre du lien n’est pas affiché.'],
        ],
        'needs_title' => 'Une carte a besoin d\'un titre, ou d\'un lien vers une page dont elle affiche le titre.',
    ],
    'video' => [
        'label' => 'Vidéo',
        'description' => 'Une vidéo de YouTube ou de Vimeo, avec une légende. Elle ne se charge que lorsqu’un visiteur la lance.',
        'fields' => [
            'video' => ['label' => 'Vidéo', 'help' => 'L’adresse de la vidéo sur YouTube ou Vimeo. Rien n’en est chargé avant qu’un visiteur clique sur lecture.'],
            'caption' => ['label' => 'Légende'],
        ],
    ],
    'table' => [
        'label' => 'Tableau',
        'description' => 'Un tableau de texte, avec une ligne d’en-tête et une légende si vous le souhaitez.',
        'fields' => [
            'table' => ['label' => 'Tableau', 'help' => 'La ligne d’en-tête nomme les colonnes.'],
            'caption' => ['label' => 'Légende', 'help' => 'Au-dessus du tableau ; elle dit ce que le tableau montre.'],
        ],
    ],
    'faq' => [
        'label' => 'FAQ',
        'description' => 'Des questions et leurs réponses ; un clic sur une question ouvre sa réponse.',
        'fields' => [
            'title' => ['label' => 'Titre'],
            'items' => ['label' => 'Questions'],
        ],
    ],
    'faq_item' => [
        'label' => 'Question',
        'description' => 'Une question et sa réponse.',
        'fields' => [
            'question' => ['label' => 'Question'],
            'answer' => ['label' => 'Réponse'],
        ],
    ],
    'section' => [
        'label' => 'Section',
        'description' => 'Une section de la page avec son titre, ses blocs et un fond ; son libellé de menu la place dans le menu de la page.',
        'fields' => [
            'title' => ['label' => 'Titre'],
            'anchor' => ['label' => 'Ancre', 'help' => 'Affichée dans l\'adresse après #. Vide : formée à partir du titre.'],
            'menu_label' => ['label' => 'Libellé du menu', 'help' => 'Vide : absente du menu.'],
            'background' => ['label' => 'Fond', 'help' => 'Une couleur que votre site propose pour les sections. Une image ci-dessous la recouvre.'],
            'image' => ['label' => 'Image de fond', 'help' => 'Derrière le contenu, recadrée à la section. Choisissez-en une qui laisse de la place au texte.'],
            'parallax' => ['label' => 'Déplacer l\'image au défilement', 'help' => 'L\'image défile plus lentement que le contenu. Désactivé pour les visiteurs qui ont demandé moins d\'animations à leur appareil.'],
            'blocks' => ['label' => 'Contenu'],
        ],
        'options' => [
            'background' => ['none' => 'Aucun'],
        ],
    ],
    'icon_list' => [
        'label' => 'Liste d\'icônes',
        'description' => 'De courtes entrées, chacune avec une icône et un texte, sur une à quatre colonnes.',
        'fields' => [
            'title' => ['label' => 'Titre'],
            'items' => ['label' => 'Entrées'],
            'columns' => ['label' => 'Colonnes'],
        ],
        'options' => [
            'columns' => ['1' => '1 colonne', '2' => '2 colonnes', '3' => '3 colonnes', '4' => '4 colonnes'],
        ],
    ],
    'icon_list_item' => [
        'label' => 'Entrée',
        'description' => 'Une entrée : une icône et un court texte.',
        'fields' => [
            'icon' => ['label' => 'Icône'],
            'text' => ['label' => 'Texte', 'help' => 'Une entrée sans texte n\'est pas affichée.'],
        ],
    ],
    'flip_cards' => [
        'label' => 'Cartes retournables',
        'description' => 'Des cartes qui se retournent pour montrer une courte introduction et ouvrent leurs détails d\'un clic, sur une à trois colonnes.',
        // A card's hint on its back when the editor leaves it empty, and the details' close button.
        'hint' => 'Cliquer pour les détails',
        'close' => 'Fermer',
        'fields' => [
            'cards' => ['label' => 'Cartes'],
            'columns' => ['label' => 'Colonnes'],
        ],
        'options' => [
            'columns' => ['1' => '1 colonne', '2' => '2 colonnes', '3' => '3 colonnes'],
        ],
    ],
    'flip_card' => [
        'label' => 'Carte retournable',
        'description' => 'Une carte : une image et un titre au recto, une introduction au verso, et des détails.',
        'fields' => [
            'icon' => ['label' => 'Icône', 'help' => 'Au recto, et en petit au verso.'],
            'image' => ['label' => 'Image', 'help' => 'Affichée à la place quand la carte n\'a pas d\'icône.'],
            'title' => ['label' => 'Titre'],
            'intro' => ['label' => 'Introduction', 'help' => 'Quelques phrases au verso de la carte.'],
            'details' => ['label' => 'Détails', 'help' => 'S\'ouvrent d\'un clic. Sans détails, la carte n\'ouvre rien et n\'affiche pas d\'indication.'],
            'hint' => ['label' => 'Indication', 'help' => 'Sous l\'introduction. Vide : « Cliquer pour les détails ».'],
        ],
    ],
];
