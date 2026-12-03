# preflow/block-library

Ready-made blocks that a site switches on and restyles: `columns`, and the starter blocks `hero`,
`text`, `image`, `gallery`, `quote`, `quotes` (since 0.100), `divider`, `call_to_action`, `cards`, `video`, `table`,
`faq` (with `card` and `faq_item`, which live inside `cards` and `faq`) and `section` (a page
section with its menu entry, since 0.100), `icon_list` (with `icon_list_item`, since 0.100) and
`flip_cards` (with `flip_card`, since 0.100).

## The problem: every site writes the same blocks again

Almost every site needs an opening section, a block of formatted text, an image, a few images in
a grid, a quote, a box that asks the visitor to do something, a row of cards, a video, a table,
questions with their answers and a line between two sections.

Without a library each site writes them again: its own fields, its own markup, its own CSS, its own
mistakes. One forgets the image's alt text, one loads YouTube before anyone clicks play, one nests
a link inside a link. A site moved to another design has to learn them all anew, and an editor who
works on two sites finds a "Hero" with other fields on each.

## The idea: blocks a site switches on and restyles

The library brings these blocks ready to use: their fields, their labels in English, German and
French, a Twig and a Blade template, and plain CSS. A site decides four things about them:

| Question | Where it lives | Example |
|---|---|---|
| Which blocks does the site get? | `config/blocks.php` `packages` | `'preflow/block-library' => true`, or `['except' => ['gallery']]` |
| Which blocks does a field offer? | the field's `allowed` (a model file, a `#[BlockField]`) | `"allowed": ["hero", "text", "cards"]` |
| What do they look like? | CSS custom properties, on `:root` or one section | `--pf-block-accent: #b4462b;` |
| What if a block should be different? | a site block with the same key | `app/Components/Blocks/Hero/Hero.php` with `key: 'hero'` |

What you don't write: the fields, the templates for two engines, the CSS, the lightbox's script,
the privacy player, the checks of a save, the editor's forms. Everything is core: a site without
Folio renders the same blocks, and a REST write is checked by the same rules as Folio's form.

## Install

```
composer require preflow/block-library
```

Then list the provider in `config/providers.php` (with or without Folio):

```php
return [
    // …
    \Preflow\BlockLibrary\BlockLibraryServiceProvider::class,
];
```

Installing the package registers only the `columns` block (its `composer.json` lists it under
`extra.preflow.blocks`). The provider registers the column layouts the block takes its layouts
from (the area layout set `columns`) and the texts in English, German and French. A site that
installs the package but does not list the provider gets this error when the block registry is
built:

```
Block "columns": field "columns": No package registers the area layout set "columns". The package
that brings the block registers it in its service provider (config/providers.php).
```

## Switching the starter blocks on

Installing the package switches nothing on except `columns` (as since 0.92). The other blocks are
listed under `extra.preflow.blocks-on-request` in the package's `composer.json`, and the site asks
for them by naming the package in `config/blocks.php`:

```php
// config/blocks.php
return [
    'packages' => [
        'preflow/block-library' => true,                          // every block of the package
        // 'preflow/block-library' => ['except' => ['gallery']], // all but these keys
    ],
];
```

`except` takes block keys, and may name `columns` too, to switch it off. A key the package has no
block for is refused when the registry is built, with the keys it does have:

```
config/blocks.php packages "preflow/block-library" except names "galery"; the package's blocks are:
hero, text, image, gallery, quote, quotes, divider, call_to_action, cards, card, video, table, faq, faq_item, section, icon_list, icon_list_item, flip_cards, flip_card, columns.
```

Switched on, the blocks use the template functions of preflow/fields (links, the video player,
tables) and preflow/media (images). A site with Folio has both. A site without Folio lists their
providers:

```php
// config/providers.php
return [
    \Preflow\Blocks\BlocksServiceProvider::class,
    \Preflow\Fields\FieldsServiceProvider::class,
    \Preflow\Media\MediaServiceProvider::class,
    \Preflow\BlockLibrary\BlockLibraryServiceProvider::class,
];
```

Without one of them the boot stops and says what to do:

```
The blocks of preflow/block-library are switched on (config/blocks.php packages) and need the
template functions of preflow/media; add \Preflow\Media\MediaServiceProvider::class to
config/providers.php (a site with Folio has them already), or remove "preflow/block-library" from
config/blocks.php packages to switch them off.
```

Then offer them where editors add blocks: a blocks field without `allowed` offers every block
(except `card`, `faq_item`, `icon_list_item` and `flip_card`, below); one with `allowed` offers the keys it lists.

## The blocks

Every block follows the same rules, so a site can count on them:

- **One root class**, `pf-<key>` with `-` for `_` (`pf-call-to-action`), parts `pf-<key>__part`,
  variants `pf-<key>--variant`. No `style` attributes, no `!important`.
- **Headings only where the editor gave a title.** A block's title is an `<h2>`: the page's own
  template owns the `<h1>`. A block prints no landmark (`<section>`, `<nav>`), except the
  `section` block, which is one.
- **Images keep their alt text** from the media library (`media_image()`).
- **Nothing half-made.** A block whose required value is missing (a hero without a title, a
  gallery whose images are all gone) renders nothing, and an optional part that is empty (a
  caption, a second button) is left out, never printed empty.
  Since 0.96 a required text that is only blank (spaces, line breaks, no-break or zero-width
  characters) counts as missing: the text, a question or answer, a quote, a hero's or call to
  action's title, a caption and a card's title are all judged this way.
- **No link without a name or an address.** A button is printed only when `link_href()` gives an
  address and `link_label()` a text in the page's language, so a `javascript:` link or a link to
  an unpublished page never renders.
- **Words come from the lang files.** A separator, a button text for screen readers, the
  lightbox's labels: `block-library.<key>.…`, in the page's language.

In the tables, *translatable* means one value per language, as every translatable field.

### `hero`: a section's opening

A title, a short text, a button, and an image beside them on a wide block, above them on a narrow
one. Group *Content*.

| field | type | notes |
|---|---|---|
| `title` | string, required, translatable | an `<h2>`; without it the block renders nothing |
| `text` | text, translatable | paragraphs at blank lines |
| `image` | asset (an image) | beside the text from `--pf-hero-breakpoint` up, above it below; never a background image |
| `button` | link | shown only with an address and a label |

| property | default | what it does |
|---|---|---|
| `--pf-hero-breakpoint` | `40rem` | below this width of the block the image goes above the text |
| `--pf-hero-gap` | `2rem` | the space between the text and the image |
| `--pf-hero-title-size` | `2.5em` | the title's font size |
| `--pf-hero-button-color` | `Canvas` | the button's text (the page's background colour) |

The text comes first in the markup, so it is read first; the CSS puts the image above it when the
block stacks. The breakpoint is the block's own width, not the window's: no media query.

### `text`: formatted text

The editor's rich text: paragraphs, headings, lists and links. Group *Content*.

| field | type | notes |
|---|---|---|
| `text` | rich text, required, translatable | cleaned on every save and again on render, as all rich text |

| property | default | what it does |
|---|---|---|
| `--pf-text-measure` | `none` | the longest line; `65ch` reads well |

It renders `<div class="pf-text">` with the cleaned HTML and leaves the typography to the site.

### `image`: one image with its caption

Group *Media*.

| field | type | notes |
|---|---|---|
| `image` | asset (an image), required | its alt text comes from the media library |
| `caption` | string, translatable | a `<figcaption>`; none when empty |
| `width` | select: `content` (as wide as the text, the default), `wide`, `full` | a class, `pf-image--wide` |

| property | default | what it does |
|---|---|---|
| `--pf-image-content` | `40rem` | the width of an image "as wide as the text" |
| `--pf-image-wide` | `64rem` | the width of a "wide" image |

`full` takes the whole width of the block. An image the library no longer has renders nothing.

### `gallery`: several images in a grid

Group *Media*.

| field | type | notes |
|---|---|---|
| `images` | assets (several images), required | in the editor's order; images the library no longer has are left out |
| `columns` | select: `2`, `3` (the default), `4` | at most that many; fewer when the block is too narrow |
| `image_style` | select: `cover` (the default), `logo` | `logo` shows the whole image, not cropped, on the card's surface (since 0.100) |
| `lightbox` | yes or no (default no) | a click opens the image in a dialog on the page; see below |

| property | default | what it does |
|---|---|---|
| `--pf-gallery-gap` | `0.75rem` | the space between thumbnails |
| `--pf-gallery-min` | `8rem` | the narrowest a thumbnail gets before a column goes |
| `--pf-gallery-ratio` | `1` | the thumbnails' shape (`4 / 3`, or `auto` for the image's own) |
| `--pf-gallery-backdrop` | `rgb(0 0 0 / 0.85)` | behind the lightbox's image |
| `--pf-gallery-control` | `rgb(255 255 255 / 0.9)` | the lightbox's buttons |
| `--pf-gallery-control-bg` | `rgb(0 0 0 / 0.5)` | behind the lightbox's buttons |

Each thumbnail is a link to its image's file (`media_url()`), so the large image works without any
script. A thumbnail whose image has no alt text in the page's language is named by its place
("Image 2 of 5", `block-library.gallery.open`), so no link is without a name.

### `quote`: a quotation

Group *Content*.

| field | type | notes |
|---|---|---|
| `quote` | text, required, translatable | paragraphs at blank lines, inside `<blockquote>` |
| `author` | string | who said it |
| `source` | string, translatable | where: a book, a talk, a website; a `<cite>` |

| property | default | what it does |
|---|---|---|
| `--pf-quote-bar` | `0.25rem` | the bar's width at the quote's start (`0` for none) |
| `--pf-quote-indent` | `1.25rem` | the space between the bar and the text |
| `--pf-quote-size` | `1.25em` | the quote's font size |
| `--pf-quote-style` | `italic` | the quote's font style |

It renders `<figure class="pf-quote"><blockquote>…</blockquote><figcaption>`, with no figcaption
when author and source are both empty. The dash before the author is decoration, not read aloud.

### `quotes`: several quotes side by side

Group *Content*. `quotes` holds a list of `quote` blocks in one, two or three columns. `quote` stays
a block of its own that you can place anywhere; `quotes` only lists it in its `allowed`, so each
quote in the grid is the same `<figure>` as a quote on its own (the quote block prints it).

| field | type | notes |
|---|---|---|
| `quotes` | blocks: only `quote`, at least one | |
| `columns` | select: `1`, `2`, `3` (the default) | at most that many; fewer when the block is too narrow |

| property | default | what it does |
|---|---|---|
| `--pf-quotes-gap` | `2rem` | the space between quotes |
| `--pf-quotes-min` | `16rem` | the narrowest a quote gets before a column goes |

```html
<div class="pf-quotes pf-quotes--cols-3"><ul class="pf-quotes__list">
  <li class="pf-quotes__item"><figure class="pf-quote">…</figure></li>
</ul></div>
```

A quote without text is left out; with none left the block renders nothing.

### `divider`: a line or some space

Group *Layout*.

| field | type | notes |
|---|---|---|
| `kind` | select: `line` (the default), `space` | a line is an `<hr>`; a space an empty `<div aria-hidden="true">` |
| `size` | select: `s`, `m` (the default), `l` | a line's space above and below; a space's height |

| property | default | what it does |
|---|---|---|
| `--pf-divider-s` | `1rem` | the small size |
| `--pf-divider-m` | `2rem` | the medium size |
| `--pf-divider-l` | `4rem` | the large size |
| `--pf-divider-thickness` | `1px` | the line's thickness |

An unknown stored value reads as the default, so nothing an import writes reaches a class name.

### `call_to_action`: a box that asks for one thing

A title, a short text and one or two buttons. Group *Content*.

| field | type | notes |
|---|---|---|
| `title` | string, required, translatable | an `<h2>` |
| `text` | text, translatable | paragraphs at blank lines |
| `button` | link, required | without an address and a label the block renders nothing |
| `has_second` | yes or no | switches the second button on |
| `second_button` | link | shown in the form only while `has_second` is on (`show_when`); beside the first, less prominent |

| property | default | what it does |
|---|---|---|
| `--pf-call-to-action-padding` | `2rem` | the space inside the box |
| `--pf-call-to-action-title-size` | `1.75em` | the title's font size |
| `--pf-call-to-action-button-color` | `Canvas` | the first button's text |

Switching `has_second` off keeps the second button's stored value (a field its `show_when` hides
keeps its value on every write, the API's too); switching it on again shows it.

### `cards` and `card`: cards in a grid

`cards` holds a list of `card` blocks in two, three or four columns. Group *Content*. `card` is
offered only inside `cards` (it is `nested`; below).

| `cards` field | type | notes |
|---|---|---|
| `title` | string, translatable | an `<h2>`; the cards' titles are then `<h3>`, else `<h2>` |
| `cards` | blocks: only `card`, at least one | |
| `columns` | select: `2`, `3` (the default), `4` | at most that many; fewer when the block is too narrow |

| `card` field | type | notes |
|---|---|---|
| `title` | string, translatable | empty: the linked record's title (see "A card that links to a record") |
| `text` | text, translatable | paragraphs at blank lines |
| `body` | richtext, translatable | optional, under `text`: bold, links, lists (since 0.100); printed cleaned, as it is |
| `image` | asset (an image) | shown above the title; after it in the markup, so the title is read first |
| `link` | link | the whole card is clickable; the card's title names the link |

| property | default | what it does |
|---|---|---|
| `--pf-cards-gap` | `1.5rem` | the space between cards |
| `--pf-cards-min` | `14rem` | the narrowest a card gets before a column goes |
| `--pf-cards-padding` | `1rem` | the space inside a card |
| `--pf-cards-ratio` | `16 / 9` | the images' shape (or `auto` for the image's own) |
| `--pf-cards-logo-height` | `6rem` | a logo's height with `image_style` `logo` |

With `image_style` `logo` the block gets `pf-cards--logo`: the image keeps its shape (`object-fit:
contain`, a set height) and a card with a link is clickable as a whole, as before. A card with
neither `text` nor `body` prints neither a `<p>` nor a body element.

A card has one link: an `<a>` around its title, stretched over the card by CSS. The image is never
a second link, and no link sits inside another. A card left without a title is not shown, and
neither is a `cards` block with no card to show. Since 0.96 every checked write (Folio's form,
publishing, an import, a seed, a REST write) refuses a card with neither a title nor a link to a
page: "A card needs a title, or a link to a page whose title it shows." A draft is checked when it
is published.

### `video`: a video that loads only when played

Group *Media*.

| field | type | notes |
|---|---|---|
| `video` | embed (YouTube, Vimeo), required | a value that is no video, or does not match its address, renders nothing |
| `caption` | string, translatable | a `<figcaption>`; it also names the player (else "Video") |

| property | default | what it does |
|---|---|---|
| `--pf-video-width` | `40rem` | the player's width (`none` for the whole width) |
| `--pf-video-background` | `color-mix(in srgb, currentColor 8%, transparent)` | the play area before the video loads |

It renders preflow/fields' privacy player (`embed_player()`): a play button, and nothing loads
from the video's host before a click. The player brings its own small script from preflow/fields;
the library adds none.

### `table`: a table of text

Group *Media*.

| field | type | notes |
|---|---|---|
| `table` | table, required | the header row names the columns (`<th scope="col">`); an empty table renders nothing |
| `caption` | string, translatable | above the table: what it shows |

| property | default | what it does |
|---|---|---|
| `--pf-table-padding` | `0.5em 0.75em` | the space inside a cell |
| `--pf-table-head` | `transparent` | the header row's background |
| `--pf-table-head-rule` | `2px` | the line under the header row |
| `--pf-table-stripe` | `transparent` | every second row's background |

It renders `table_html()` inside `<figure class="pf-table">`; a table wider than the block scrolls
sideways inside it, not the page.

### `faq` and `faq_item`: questions and answers

`faq` holds a list of `faq_item` blocks. Group *Content*. `faq_item` is offered only inside `faq`.

| `faq` field | type | notes |
|---|---|---|
| `title` | string, translatable | an `<h2>` |
| `items` | blocks: only `faq_item`, at least one | |

| `faq_item` field | type | notes |
|---|---|---|
| `question` | string, required, translatable | the `<summary>` |
| `answer` | rich text, required, translatable | cleaned like every rich text |

| property | default | what it does |
|---|---|---|
| `--pf-faq-padding` | `0.75rem 1rem` | the space inside a question and an answer |
| `--pf-faq-spacing` | `0.5rem` | the space between two questions |
| `--pf-faq-weight` | `600` | the question's font weight |

Each question is a `<details>` with its `<summary>`: it opens and closes without a script and works
with the keyboard. An item without a question or an answer is left out.

### `section`: a page section with its menu entry

A one-page site is a list of sections, and its menu links to them (`#about`). `section` is such a
section: a title, an anchor, a menu label, a background, and the blocks inside it. Group *Layout*.
Since 0.100.

| field | type | notes |
|---|---|---|
| `title` | string, translatable | an `<h2>`; none: no heading |
| `anchor` | string | the section's `id`, shown in the address after `#`; empty: made from the title |
| `menu_label` | string, translatable | the menu entry's text; empty: not in the menu |
| `background` | select | `none`, or a variant the site names in `config/blocks.php` (below) |
| `image` | asset (images) | lies behind the content; its alt text is left empty (a decoration) |
| `parallax` | boolean | shown with an image only; the image moves slower than the content |
| `blocks` | blocks: every block but `section` | the content (`except: ['section']`) |

```html
<section id="about" class="pf-section pf-section--cream">
  <h2 class="pf-section__title">About me</h2>
  <div class="pf-section__body">… the inner blocks …</div>
</section>
```

**The anchor.** The `id` is the anchor field as a slug, else the title's slug in the page's
language (`Über mich` → `ueber-mich`), the same value the menu links to (`Preflow\Blocks\Menu\Anchors`).
A section with neither gets no `id`. Two sections of one list with the same anchor are refused on
save, and Folio's *Duplicate* gives the copy the next free one (`kontakt-2`).

**The menu.** `section` implements `Preflow\Blocks\Menu\MenuSection`, so the page template asks
for the menu of its sections field:

```twig
<nav>{% for entry in blocks_menu(page.sections) %}<a href="#{{ entry.anchor }}">{{ entry.label }}</a>{% endfor %}</nav>
```

A section without a menu label is not listed.

**The backgrounds.** A site names its own variants; the block sets no colours:

```php
// config/blocks.php
'section_backgrounds' => [
    'cream' => 'Cream',                   // a text …
    'dark' => 'site.backgrounds.dark',    // … or a translation key
],
```

The editor's select lists *None* and these, in this order. The key becomes the class
`pf-section--<key>`, which the site's CSS styles. Keys are lower-case letters, digits, `-` and `_`;
`none` is taken. The blocks registry fills the list in on every request (through
`BlockFieldConfigSources`), so its cache never needs clearing for a change. `config/blocks.php`
itself is held by the boot manifest, though: in production, run `preflow optimize` after changing
`section_backgrounds`, as after any config change. A section whose stored variant the list no longer has
renders as `pf-section--none`; a save with a key the list does not have is refused.

**The image and parallax.** With an image the section gets `pf-section--image`, and the image sits in
`<div class="pf-section__backdrop" aria-hidden="true">` behind the content. With parallax on (and an
image) the section also gets `pf-section--parallax`, and `src/Section/Section.js` is added once per
page, inline with the page's CSP nonce. While the page scrolls, it moves the image by 0.3 × the
section's distance from the middle of the window, once per animation frame. It does nothing for a
visitor whose device asks for less motion (`prefers-reduced-motion: reduce`); without the script
the image simply stands still. Each section is started once (`data-pf-section-ready`), and the
script starts again on `htmx:load`, so a section the live preview or a site's swap puts in moves too.

| property | default | what it does |
|---|---|---|
| `--pf-section-padding` | `4rem` | the space above and below the content |
| `--pf-section-width` | `72rem` | the widest the title and content get (centred) |
| `--pf-section-title-size` | `2rem` | the title's font size |
| `--pf-section-overlay` | `transparent` | a layer over the image that keeps the text readable |
| `--pf-section-scroll-margin` | `0` | room above the section when a menu link scrolls to it (a fixed header) |

An empty section (no title, no blocks) renders the bare `<section>` with no empty heading or body.

### `icon_list` and `icon_list_item`: short entries with icons

`icon_list` holds a list of `icon_list_item` blocks, each an icon and a short text, in one to four
columns. Group *Content*. `icon_list_item` is offered only inside `icon_list`. It needs
`preflow/fields` 0.100 and an icon set in `config/icons.php` (see that package's README).

| `icon_list` field | type | notes |
|---|---|---|
| `title` | string, translatable | an `<h3>` |
| `items` | blocks: only `icon_list_item` | may be empty |
| `columns` | select: 1, 2, 3, 4 | default 4; anything else renders as 4 |

| `icon_list_item` field | type | notes |
|---|---|---|
| `icon` | icon | from the site's first icon set |
| `text` | text, required, translatable | |

| property | default | what it does |
|---|---|---|
| `--pf-icon-list-gap` | `1.5rem` | the space between entries |
| `--pf-icon-list-min` | `10rem` | the narrowest an entry gets before a column goes |
| `--pf-icon-list-icon` | `3rem` | the icon's size |

```html
<div class="pf-icon-list pf-icon-list--cols-4"><h3>Title</h3><ul>
  <li><span class="pf-icon-list__icon"><svg class="pf-icon">…</svg></span><p>Text</p></li>
</ul></div>
```

The icon comes from `IconSets::html()`, so it takes the text colour (or `--pf-block-accent`). An
entry without text is left out; an entry without an icon, or with a name its set no longer has,
shows its text alone. With neither a title nor an entry the block renders nothing; with a title
alone it renders the title.

### `flip_cards` and `flip_card`: cards that turn and open their details

`flip_cards` holds a list of `flip_card` blocks in one to three columns. Each card shows a picture
and its title on the front. Point at it, or move the keyboard focus to it, and it turns to its back:
the picture small, the title, a short intro and a hint. A click (or Enter) opens the card's details
over the grid, with a close button; Escape closes them too, and the focus goes back to the card.
Group *Content*. `flip_card` is offered only inside `flip_cards`. It needs `preflow/fields` 0.100 for
the icon (see that package's README for `config/icons.php`).

| `flip_cards` field | type | notes |
|---|---|---|
| `cards` | blocks: only `flip_card` | at least one |
| `columns` | select: 1, 2, 3 | default 3; anything else renders as 3 |

| `flip_card` field | type | notes |
|---|---|---|
| `icon` | icon | from the site's first icon set |
| `image` | asset (images) | shown when the card has no icon |
| `title` | string, required, translatable | |
| `intro` | text, translatable | on the back; line breaks kept |
| `details` | rich text, translatable | headings and lists inside; opens on a click |
| `hint` | string, translatable | under the intro; empty: "Click for details" in the page's language |

```html
<div class="pf-flip-cards pf-flip-cards--cols-3"><ul class="pf-flip-cards__grid">
  <li class="pf-flip-cards__item">
    <button type="button" class="pf-flip-cards__card">
      <span class="pf-flip-cards__front">
        <span class="pf-flip-cards__media" aria-hidden="true"><svg class="pf-icon">…</svg></span>
        <span class="pf-flip-cards__title" id="…-1-title">Title</span></span>
      <span class="pf-flip-cards__back">
        <span class="pf-flip-cards__media pf-flip-cards__media--small" aria-hidden="true">…</span>
        <span class="pf-flip-cards__title pf-flip-cards__title--small" aria-hidden="true">Title</span>
        <span class="pf-flip-cards__intro">Intro</span>
        <span class="pf-flip-cards__hint">Click for details</span></span>
    </button>
    <div class="pf-flip-cards__details" id="…-1" role="region" aria-labelledby="…-1-title" tabindex="-1">
      <div class="pf-flip-cards__text">… the details …</div>
      <button type="button" class="pf-flip-cards__close" aria-label="Close">×</button>
    </div>
  </li>
</ul></div>
```

**The script.** `src/FlipCards/FlipCards.js` is added once per page, inline with the page's CSP
nonce. It marks each block `data-pf-flip-cards-ready`, gives each card button `aria-expanded` and
`aria-controls` (its details panel) and hides the details; the CSS turns the cards only on a block
marked so. The markup carries no `aria-expanded`: without the script the card opens nothing, and the
details are in view already. Without the script (or before it runs) each card shows its front, its
intro and its details one below the other, so nothing is out of reach. One card of a block is open
at a time: it takes the whole grid, its back beside its details (below them when the block is
narrow), and the block gets `pf-flip-cards--open`. Each block is started once, and the script starts
again on `htmx:load`, so a block the live preview or a site's swap puts in works too. For a visitor
whose device asks for less motion (`prefers-reduced-motion: reduce`) the cards turn and the details
open without moving.

**Editing.** In an editor's preview (the render in which the blocks get their click-to-edit marks)
the block gets `pf-flip-cards--editing` and no script: the front, the back (hint included) and the
details show one below the other and stand still, so every field can be clicked.

**Empty fields.** A card without a title is left out; with no card left the block renders nothing.
A card without details is a plain box (`pf-flip-cards__card--static`), not a button: it opens
nothing, shows no hint and never turns, since nothing could focus it and a tap is no reliable hover.
It shows its front with its intro below.
A card with neither an icon nor an image (or an image the library no longer has) shows its title
alone, with no empty frame.

| property | default | what it does |
|---|---|---|
| `--pf-flip-cards-gap` | `2rem` | the space between cards |
| `--pf-flip-cards-min` | `16rem` | the narrowest a card gets before a column goes |
| `--pf-flip-cards-height` | `20rem` | a card's height while it can turn |
| `--pf-flip-cards-padding` | `1.5rem` | the space inside a card and the details |
| `--pf-flip-cards-icon` | `6rem` | the front's icon or image |
| `--pf-flip-cards-icon-small` | `3rem` | the back's icon or image |
| `--pf-flip-cards-title-size` | `1.25rem` | the title's font size |
| `--pf-flip-cards-front` | `--pf-block-surface` | the front's background |
| `--pf-flip-cards-back` | `--pf-block-surface` | the back's and the details' background |
| `--pf-flip-cards-duration` | `0.6s` | how long a card takes to turn |

### Blocks that live inside another: `card`, `faq_item`, `icon_list_item` and `flip_card`

A card on its own at the top of a page means nothing. So `card`, `faq_item`, `icon_list_item` and `flip_card` are declared
`#[Block(..., nested: true)]` (preflow/blocks): a blocks field offers them only when its `allowed`
lists them, as `cards`, `faq`, `icon_list` and `flip_cards` do. They are data only: their parent's template prints them. A
save that puts one anywhere else is refused, through Folio's form and the API alike:

```
sections.<uid>._block: "Card" can only be placed inside a block that offers it.
```

## Restyling every block at once

Each block reads the same shared custom properties, each with its default, so one rule changes
them all, on `:root` or on one section:

```css
:root { --pf-block-gap: 2rem; --pf-block-accent: #b4462b; }
```

| property | default | what it does |
|---|---|---|
| `--pf-block-gap` | `1.5rem` | the space around a block |
| `--pf-block-radius` | `0.5rem` | the corners of boxes and images |
| `--pf-block-accent` | `currentColor` | a quote's bar, links, the hero's and the call to action's buttons |
| `--pf-block-muted` | `color-mix(in srgb, currentColor 60%, transparent)` | captions, a quote's author |
| `--pf-block-surface` | `transparent` | the background of boxes: a call to action, a card, a question |
| `--pf-block-border` | `color-mix(in srgb, currentColor 20%, transparent)` | lines: a divider, a table's rules, a question's outline |

A site with design tokens maps them once, and the blocks follow its dark mode too:

```css
:root {
    --pf-block-accent: var(--accent);
    --pf-block-border: var(--line);
    --pf-block-surface: var(--card);
}
```

A block's own properties (the tables above) are named after it and listed at the top of its CSS
file (`src/Quote/Quote.css`). Set them on the block's class (`.pf-quote { --pf-quote-bar: 0; }`)
or on any parent. Each block adds its CSS once per page, into the page's style element with its
CSP nonce, outside the component's CSS scope, so a site's rules on `.pf-…` apply as written.

## The gallery's lightbox

With `lightbox` switched on, a click on a thumbnail opens the image in a `<dialog>`: previous and
next buttons and the arrow keys move through the gallery's images, each move is announced ("Image
2 of 5"), Esc, the close button or a click beside the image close it, and the focus goes back to
the thumbnail of the image shown last. A click with a modifier key (to open the file in a new tab)
is left to the browser.

`src/Gallery/Gallery.js` is one of the library's two scripts (the other is the section block's
parallax, `src/Section/Section.js`). It is added once per page, inline with the
page's CSP nonce, and only when a gallery on the page has the lightbox on and images to show. Its
words for screen readers come from the lang files (`block-library.gallery.lightbox.*`, on the
gallery as `data-pf-gallery-*` attributes), so the script holds no words. Without the script, or
in a browser without `<dialog>`, each thumbnail is still the link to its image's file.

The dialog loads a large variant, not the file: the widest WebP variant the media package makes of
the image (`ImageTag::sizes()`), which the link carries as `data-pf-gallery-large` (since 0.96).
An image without variants opens its file, as the link does.

## A card that links to a record

A card whose own title is empty and whose link points to a record shows the record's title, as the
page reads the record: the published title on the site, the working copy's in a preview.

The cards block does not read the record itself (the data manager always reads working copies,
which would leak a draft's title onto the site). It asks the bound `Preflow\Fields\RecordAddresses`,
when that object also implements `Preflow\Fields\RecordTitles`:

```php
interface RecordTitles
{
    public function titleOf(string $type, string $id, string $locale): ?string;
}
```

Folio's does. A site without Folio implements it on its own `RecordAddresses` (the fields README).
The title is used only while the record has an address on the page: none when it is not in the
page's language or its type has no pages. A card that ends up without a title is not shown. So the
site shows no card for an unpublished or deleted record, no link without a name and no record card
that links nowhere. Without `RecordTitles`, a record card needs a title of its own.

The card's rule (`Preflow\BlockLibrary\Card\TitleOrPage`, on its `title`) makes the same test as
the page: a card without a title of its own is saved only when its record has an address and a
title (in its working copy, see below). Without `RecordTitles` the rule cannot know the title, so
any card that links to a record is saved (and shows only with a title of its own).

The rule checks the default language of the type's locales only, as `required` does for a
translatable field: a card whose title is written only in another language is refused, and the
record must have its address and title in the default language.

Every write judges the linked record by one fixed read, its working copy, whatever the request
reads (since 0.96). Folio's form, its publish action, REST, `RecordInput` in a script, a seed and an
import give the same verdict for the same value. The rule asks the bound `RecordAddresses` for its
`asWritten()` view when it also implements `Preflow\Fields\RecordsAsWritten`; Folio's does, through
publishing's `LiveContent::findWorkingCopy()`. So a card that links to a draft is saved, and the
site leaves the card out until the record is published. A site without Folio implements
`RecordsAsWritten` on its own `RecordAddresses` for the same verdict; without it the rule asks the
`RecordAddresses` as it is.

## Replacing a block

A site that wants other markup or other fields for one block writes its own block with the same
key. A site block (in `app/Components`, `app/Blocks` or config `classes`) replaces a package block
with that key; nothing else changes. `BlockRegistry::replaced()` names each replacement, so a
replacement is never silent:

```php
$container->get(\Preflow\Blocks\BlockRegistry::class)->replaced();
// ['hero' => ['site' => App\Components\Blocks\Hero\Hero::class, 'package' => Preflow\BlockLibrary\Hero\Hero::class]]
```

To start from the library's block, copy its folder (`src/Hero/`) into `app/Components/Blocks/`,
change the namespace, and edit the template. The class's comment lists what its template gets;
the template calls only template functions every site with the library has (`link_href`,
`link_attrs`, `link_label`, `embed_player`, `table_html`, `media_image`, `media_url`, `t` and
`blocks`), so the copy works as it is. Keep the field names when records already store the block:
stored values are matched by name.

To drop a block instead, list its key in `except`.

## Columns: one section, many column layouts

A page section is sometimes one column, sometimes two with a wide left side, sometimes three
cards in a row. Without a columns block, a site either writes a block per variant (`two_columns`,
`three_columns`, `wide_left`), each with its own template and CSS, or it gives editors raw HTML.
Both break when an editor changes their mind: the content has to be moved by hand into another
block, and something gets lost on the way.

The `columns` block holds a **column layout** and the blocks of each column. The site lists the
layouts an editor can pick from; a default set ships. One template renders every layout. When an
editor switches to fewer columns, the blocks of the columns that are gone are kept and shown in a
"Not shown in this layout" panel. They are never rendered and never dropped.

| Question | Where it lives | Example |
|---|---|---|
| Which layouts can an editor pick? | `config/blocks.php` `column_layouts` | `full`, `1-1`, `2-1`, `1-2`, `1-1-1`, `1-1-1-1` |
| How wide is each column? | the layout's `widths` (shares of the row, 1–12) | `[2, 1]`: two thirds and one third |
| Which blocks may go into a column? | `config/blocks.php` `column_blocks` | every block except `columns` (the default) |
| How is it stored? | the block's `columns` field (an `areas` field) | `{"layout": "2-1", "areas": {"c1": [...], "c2": [...]}}` |
| How does it look? | `Columns.css` and two CSS custom properties | `--pf-columns-gap`, `--pf-columns-breakpoint` |

## Column layouts

Without any config the editor picks from the default set:

| key | label | widths |
|---|---|---|
| `full` | Full width | `[1]` |
| `1-1` | 1/2 + 1/2 | `[1, 1]` |
| `2-1` | 2/3 + 1/3 | `[2, 1]` |
| `1-2` | 1/3 + 2/3 | `[1, 2]` |
| `1-1-1` | 1/3 × 3 | `[1, 1, 1]` |
| `1-1-1-1` | 1/4 × 4 | `[1, 1, 1, 1]` |

A site's own list replaces the default set. To add to the defaults, spread them:

```php
// config/blocks.php
use Preflow\BlockLibrary\ColumnLayouts;

return [
    'column_layouts' => [
        ...ColumnLayouts::defaults(),
        ['key' => '3-1', 'label' => '3/4 + 1/4', 'widths' => [3, 1]],
    ],
];
```

Each entry has a `key` (stored with the block, so keep it once editors use it; lower-case letters,
digits, `-` and `_`), a `label` (a text, or a translation key such as `block-library.layouts.full`)
and `widths` (1 to 6 columns, each a whole number from 1 to 12). The columns are named `c1`, `c2`,
… in that order, and the editor labels them "Column 1", "Column 2", … in its language (the key
`block-library.columns.column` with the column's number).

A mistake is refused when the block registry is built (when `preflow optimize` builds the boot
manifest, or on the first request without one), naming the entry, for example:

```
Block "columns": field "columns": config/blocks.php column_layouts[2] ("1-1-1-1-1-1-1"): 7 column
widths; a layout has 1 to 6 columns, one width each, such as [2, 1].
```

### A layout that is removed

Removing a layout from the list is safe. A block still stored with that key renders with the
list's first layout that has as many columns, else `full`, else the list's first layout. Columns
the new layout lacks are kept and shown in the editor's "Not shown in this layout" panel;
`preflow db:check` lists the records.

### Which blocks a column takes

```php
'column_blocks' => ['except' => ['columns']],        // the default: every block but columns itself
'column_blocks' => ['allowed' => ['text', 'image']], // only these
'column_blocks' => ['except' => []],                 // columns inside columns too (within max_depth)
```

Use one of `allowed` and `except`, not both.

## Rendering

The block renders through its own Twig or Blade template, whichever engine the site uses:

```html
<div class="pf-columns pf-columns--2-1">
  <div class="pf-columns__cell pf-columns__cell--w2">…the blocks of c1…</div>
  <div class="pf-columns__cell pf-columns__cell--w1">…the blocks of c2…</div>
</div>
```

The blocks inside a column render like any other blocks: in the page's language, with rich text
cleaned, and with the preview marks in Folio's live preview.

You don't write a template per layout, and you don't add the CSS yourself: the block adds
`Columns.css` to the page's style element once (with the page's CSP nonce, no `style` attributes).

### Restyling

The columns stack below a breakpoint without a media query: the breakpoint is the block's own
width, so it works the same in a narrow sidebar as in a full-width section. Two custom properties
change the look, on `.pf-columns` or any parent:

```css
.pf-columns { --pf-columns-gap: 2rem; --pf-columns-breakpoint: 48rem; }
```

| property | default | what it does |
|---|---|---|
| `--pf-columns-gap` | `1.5rem` | space between columns, and between stacked cells |
| `--pf-columns-breakpoint` | `40rem` | below this block width every column takes a row of its own |

`pf-columns--{key}` lets a site style one layout differently, for example `.pf-columns--1-1-1`.

## Without Folio

Everything above is core: the switch in `config/blocks.php`, the blocks and their templates, the
layouts, the stored values, the rules a save is checked against (required fields, which blocks a
column or a list takes, nested blocks) and the CSS. Folio only draws the editor: the block picker,
each block's form, the layout picker, one block list per column and the "Not shown in this layout"
panel. A REST or import write of a page with library blocks is checked by the same rules as
Folio's form, and `ContentDescription` describes every library block's fields like a site's own.

**One sentence to remember:** a site lists the package in `config/blocks.php` to get ready-made,
accessible blocks, restyles them with `--pf-block-*` custom properties, and replaces any one of
them by writing a block with the same key.
