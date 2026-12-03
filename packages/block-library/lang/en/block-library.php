<?php

// The block library's texts: block names, descriptions and groups, field labels, help texts and
// select options, column layouts and column labels, in the editor and in a site's own use. A site
// changes single keys in its own lang/en/block-library.php.
//
// A block's keys: <block>.label and <block>.description (the picker), <block>.fields.<field>.label
// and .help, <block>.options.<field>.<value> (a select option). The columns block keeps its 0.92 keys.
return [
    'groups' => [
        'content' => 'Content',
        'media' => 'Media',
        'layout' => 'Layout',
    ],
    'columns' => [
        'label' => 'Columns',
        'columns' => 'Columns',
        // One column of a layout; :n is its number (1, 2, …).
        'column' => 'Column :n',
    ],
    'layouts' => [
        'full' => 'Full width',
    ],
    'hero' => [
        'label' => 'Hero',
        'description' => 'A section\'s opening: a title, a short text, a button and an image beside them.',
        'fields' => [
            'title' => ['label' => 'Title'],
            'text' => ['label' => 'Text'],
            'image' => ['label' => 'Image', 'help' => 'Beside the text on wide screens, above it on narrow ones. Its alt text comes from the media library.'],
            'button' => ['label' => 'Button', 'help' => 'Shown when the link has a label.'],
        ],
    ],
    'text' => [
        'label' => 'Text',
        'description' => 'Formatted text: paragraphs, headings, lists and links.',
        'fields' => [
            'text' => ['label' => 'Text'],
        ],
    ],
    'image' => [
        'label' => 'Image',
        'description' => 'An image from the media library, with a caption.',
        'fields' => [
            'image' => ['label' => 'Image', 'help' => 'Its alt text comes from the media library.'],
            'caption' => ['label' => 'Caption'],
            'width' => ['label' => 'Width', 'help' => 'As wide as the text, wider, or the whole width.'],
        ],
        'options' => [
            'width' => ['content' => 'As wide as the text', 'wide' => 'Wide', 'full' => 'Full width'],
        ],
    ],
    'gallery' => [
        'label' => 'Gallery',
        'description' => 'Several images in a grid; each opens large.',
        'fields' => [
            'images' => ['label' => 'Images', 'help' => 'Their alt texts come from the media library.'],
            'columns' => ['label' => 'Columns'],
            'lightbox' => ['label' => 'Open in a lightbox', 'help' => 'A click shows the image large on the page, with buttons to the previous and next one. Off: a click opens the image\'s file.'],
        ],
        'options' => [
            'columns' => ['2' => '2 columns', '3' => '3 columns', '4' => '4 columns'],
        ],
        // A thumbnail's name when its image has no alt text in the page's language, and the
        // lightbox's position as it moves; :n is the image's number, :count how many there are.
        'open' => 'Image :n of :count',
        // The lightbox's dialog and its buttons, as a screen reader announces them.
        'lightbox' => [
            'label' => 'Image viewer',
            'close' => 'Close',
            'previous' => 'Previous image',
            'next' => 'Next image',
        ],
    ],
    'quote' => [
        'label' => 'Quote',
        // Between the author and the source in the caption ("Ada Lovelace, Notes").
        'separator' => ', ',
        'description' => 'A quotation, with who said it and where.',
        'fields' => [
            'quote' => ['label' => 'Quote'],
            'author' => ['label' => 'Author'],
            'source' => ['label' => 'Source', 'help' => 'Where it comes from, such as a book, a talk or a website.'],
        ],
    ],
    'quotes' => [
        'label' => 'Quotes',
        'description' => 'Several quotes side by side, in one to three columns.',
        'fields' => [
            'quotes' => ['label' => 'Quotes'],
            'columns' => ['label' => 'Columns'],
        ],
        'options' => [
            'columns' => ['1' => '1 column', '2' => '2 columns', '3' => '3 columns'],
        ],
    ],
    'divider' => [
        'label' => 'Divider',
        'description' => 'A line or some space between two sections.',
        'fields' => [
            'kind' => ['label' => 'Kind', 'help' => 'A line shows; a space only adds room.'],
            'size' => ['label' => 'Size', 'help' => 'How much room it takes.'],
        ],
        'options' => [
            'kind' => ['line' => 'Line', 'space' => 'Space'],
            'size' => ['s' => 'Small', 'm' => 'Medium', 'l' => 'Large'],
        ],
    ],
    'call_to_action' => [
        'label' => 'Call to action',
        'description' => 'A title, a short text and a button, with a second button if you like.',
        'fields' => [
            'title' => ['label' => 'Title'],
            'text' => ['label' => 'Text'],
            'button' => ['label' => 'Button', 'help' => 'Where it leads and what it says. Without a label the block is not shown.'],
            'has_second' => ['label' => 'Second button'],
            'second_button' => ['label' => 'Second button', 'help' => 'Shown beside the first one, less prominent.'],
        ],
    ],
    'cards' => [
        'label' => 'Cards',
        'description' => 'Cards in a grid, each with a title, a text, an image and a link.',
        'fields' => [
            'title' => ['label' => 'Title'],
            'cards' => ['label' => 'Cards'],
            'columns' => ['label' => 'Columns'],
            'image_style' => ['label' => 'Image style', 'help' => 'Logos show the whole image, not cropped.'],
        ],
        'options' => [
            'columns' => ['2' => '2 columns', '3' => '3 columns', '4' => '4 columns'],
            'image_style' => ['cover' => 'Cover (cropped to fill)', 'logo' => 'Logo (whole image)'],
        ],
    ],
    'card' => [
        'label' => 'Card',
        'description' => 'One card: a title, a text, an image and a link.',
        'fields' => [
            'title' => ['label' => 'Title', 'help' => 'Empty: the title of the linked page. A card without a title is not shown.'],
            'text' => ['label' => 'Text'],
            'body' => ['label' => 'Body', 'help' => 'Rich text under the text: bold, links, lists.'],
            'image' => ['label' => 'Image', 'help' => 'Above the title. Its alt text comes from the media library.'],
            'link' => ['label' => 'Link', 'help' => 'A click anywhere on the card follows it. The card\'s title names the link; the link\'s own label is not shown.'],
        ],
        'needs_title' => 'A card needs a title, or a link to a page whose title it shows.',
    ],
    'video' => [
        'label' => 'Video',
        'description' => 'A video from YouTube or Vimeo, with a caption. It loads only when a visitor starts it.',
        'fields' => [
            'video' => ['label' => 'Video', 'help' => 'The video\'s address on YouTube or Vimeo. Nothing loads from there until a visitor clicks play.'],
            'caption' => ['label' => 'Caption'],
        ],
    ],
    'table' => [
        'label' => 'Table',
        'description' => 'A table of text, with an optional header row and a caption.',
        'fields' => [
            'table' => ['label' => 'Table', 'help' => 'The header row names the columns.'],
            'caption' => ['label' => 'Caption', 'help' => 'Above the table; it says what the table shows.'],
        ],
    ],
    'faq' => [
        'label' => 'FAQ',
        'description' => 'Questions and answers; a click on a question opens its answer.',
        'fields' => [
            'title' => ['label' => 'Title'],
            'items' => ['label' => 'Questions'],
        ],
    ],
    'faq_item' => [
        'label' => 'Question',
        'description' => 'One question and its answer.',
        'fields' => [
            'question' => ['label' => 'Question'],
            'answer' => ['label' => 'Answer'],
        ],
    ],
    'section' => [
        'label' => 'Section',
        'description' => 'A section of the page with its title, its blocks and a background; its menu label puts it in the page\'s menu.',
        'fields' => [
            'title' => ['label' => 'Title'],
            'anchor' => ['label' => 'Anchor', 'help' => 'Shown in the address after #. Empty: made from the title.'],
            'menu_label' => ['label' => 'Menu label', 'help' => 'Empty: not in the menu.'],
            'background' => ['label' => 'Background', 'help' => 'A colour your site offers for sections. An image below lies over it.'],
            'image' => ['label' => 'Background image', 'help' => 'Behind the content, cut to the section. Choose one with room for the text.'],
            'parallax' => ['label' => 'Move the image on scroll', 'help' => 'The image scrolls slower than the content. Off for visitors who asked their device for less motion.'],
            'blocks' => ['label' => 'Content'],
        ],
        'options' => [
            'background' => ['none' => 'None'],
        ],
    ],
    'icon_list' => [
        'label' => 'Icon list',
        'description' => 'Short entries, each with an icon and a text, in one to four columns.',
        'fields' => [
            'title' => ['label' => 'Title'],
            'items' => ['label' => 'Entries'],
            'columns' => ['label' => 'Columns'],
        ],
        'options' => [
            'columns' => ['1' => '1 column', '2' => '2 columns', '3' => '3 columns', '4' => '4 columns'],
        ],
    ],
    'icon_list_item' => [
        'label' => 'Entry',
        'description' => 'One entry: an icon and a short text.',
        'fields' => [
            'icon' => ['label' => 'Icon'],
            'text' => ['label' => 'Text', 'help' => 'An entry without a text is not shown.'],
        ],
    ],
    'flip_cards' => [
        'label' => 'Flip cards',
        'description' => 'Cards that turn to show a short intro, and open their details on a click, in one to three columns.',
        // A card's hint on its back when the editor leaves it empty, and the details' close button.
        'hint' => 'Click for details',
        'close' => 'Close',
        'fields' => [
            'cards' => ['label' => 'Cards'],
            'columns' => ['label' => 'Columns'],
        ],
        'options' => [
            'columns' => ['1' => '1 column', '2' => '2 columns', '3' => '3 columns'],
        ],
    ],
    'flip_card' => [
        'label' => 'Flip card',
        'description' => 'One card: a picture and a title on the front, an intro on the back, and details.',
        'fields' => [
            'icon' => ['label' => 'Icon', 'help' => 'Shown on the front, and small on the back.'],
            'image' => ['label' => 'Image', 'help' => 'Shown instead when the card has no icon.'],
            'title' => ['label' => 'Title'],
            'intro' => ['label' => 'Intro', 'help' => 'A few sentences on the back of the card.'],
            'details' => ['label' => 'Details', 'help' => 'Open on a click. Without details the card opens nothing and shows no hint.'],
            'hint' => ['label' => 'Hint', 'help' => 'Under the intro. Empty: "Click for details".'],
        ],
    ],
];
