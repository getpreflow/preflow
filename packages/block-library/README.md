# preflow/block-library

Ready-made blocks that a site switches on and restyles: `columns`, and the starter blocks `hero`,
`text`, `image`, `gallery`, `quote`, `divider`, `call_to_action`, `cards`, `video`, `table` and
`faq`.

## The problem: every site writes the same blocks again

Almost every site needs an opening section, a block of formatted text, an image, a few images in
a grid, a quote and a line between two sections.
Without a library each site writes them again, each with its own fields, its own markup and its own
CSS, and a site that is moved to another design has to learn them all anew.

## The idea: blocks a site switches on and restyles

The library brings these blocks with their fields, labels in English, German and French, a Twig and
a Blade template and plain CSS that a site restyles through custom properties.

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

Installing the package registers the `columns` block (its `composer.json` lists it under
`extra.preflow.blocks`). The provider registers the column layouts the block takes its layouts
from (the area layout set `columns`) and the texts in English, German and French. A site that
installs the package but does not list the provider gets this error when the block registry is
built:

```
Block "columns": field "columns": No package registers the area layout set "columns". The package
that brings the block registers it in its service provider (config/providers.php).
```

## Switching the starter blocks on

Installing the package switches nothing on except `columns` (as since 0.92); the site lists the
package in `config/blocks.php` to get the others:

```php
// config/blocks.php
return [
    'packages' => [
        'preflow/block-library' => true,                         // every block of the package
        // 'preflow/block-library' => ['except' => ['quote']],   // all but these keys
    ],
];
```

Switched on, the blocks use the template functions of preflow/fields and preflow/media. A site
without Folio lists both providers (a site with Folio has them already):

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

A site that already has a block with one of these keys (its own `text`, say) keeps its own: a site
block replaces a package block with the same key, and `BlockRegistry::replaced()` names each one.

| block | group | fields | renders |
|---|---|---|---|
| `hero` | Content | `title` string, required, translatable; `text` text, translatable; `image` asset; `button` link | `<div class="pf-hero">` with an `<h2>`, the text, the button (only with a label and an address) and the image beside the text (above it when the block is narrow) |
| `text` | Content | `text` rich text, required, translatable | `<div class="pf-text">` with the cleaned rich text |
| `image` | Media | `image` asset, required; `caption` string, translatable; `width` `content`, `wide` or `full` (default `content`) | `<figure class="pf-image pf-image--content">` with `media_image()` (the alt text from the media library) and a `<figcaption>` when there is a caption |
| `gallery` | Media | `images` assets (several), required; `columns` `2`, `3` or `4` (default `3`); `lightbox` yes or no (default no) | `<div class="pf-gallery pf-gallery--columns-3"><ul>`, each image a link to its file (`media_url()`); with `lightbox`, the image opens in a dialog instead |
| `quote` | Content | `quote` text, required, translatable; `author` string; `source` string, translatable | `<figure class="pf-quote"><blockquote>…</blockquote><figcaption>` (no figcaption without author and source) |
| `divider` | Layout | `kind` `line` or `space` (default `line`); `size` `s`, `m` or `l` (default `m`) | `<hr class="pf-divider …">`, or an empty `<div aria-hidden="true">` for a space |
| `call_to_action` | Content | `title` string, required, translatable; `text` text, translatable; `button` link, required; `has_second` yes or no; `second_button` link, shown while `has_second` is on | `<div class="pf-call-to-action">` with an `<h2>`, the text and the buttons; nothing without a title or a button that has a label and an address |
| `cards` | Content | `title` string, translatable; `cards` blocks (only `card`, at least one); `columns` `2`, `3` or `4` (default `3`) | `<div class="pf-cards pf-cards--columns-3">` with an `<h2>` when there is a title and a `<ul>` of cards |
| `card` (only inside `cards`) | Content | `title` string, translatable; `text` text, translatable; `image` asset; `link` link | an `<li>` with the title (an `<h3>` under the cards' title, else an `<h2>`), the text and the image above them; with an address, one link around the title that covers the whole card |
| `video` | Media | `video` embed (YouTube, Vimeo), required; `caption` string, translatable | `<figure class="pf-video">` with `embed_player()` (preflow/fields' privacy player: nothing loads from the video's host before a click; the caption, else "Video", names it) and a `<figcaption>` when there is a caption |
| `table` | Media | `table` table, required; `caption` string, translatable | `<figure class="pf-table">` with a `<figcaption>` when there is a caption, then `table_html()` (header cells `<th scope="col">`), scrolling sideways when wider than the block |
| `faq` | Content | `title` string, translatable; `items` blocks (only `faq_item`, at least one) | `<div class="pf-faq">` with an `<h2>` when there is a title, then a `<details>` per question, in order; no script |
| `faq_item` (only inside `faq`) | Content | `question` string, required, translatable; `answer` rich text, required, translatable | `<details><summary>` the question `</summary>` the cleaned answer `</details>`; left out without a question or an answer |

#### A card that links to a record

A card whose own title is empty and whose link points to a record shows the record's title, as the
page reads the record: the published title on the site, the working copy's in a preview. The cards
block asks the bound `Preflow\Fields\RecordAddresses` for it when it also implements
`Preflow\Fields\RecordTitles` (Folio's does; see preflow/fields), and only while the record has an
address on the page (none when it is not in the page's language, or its type has no pages). A
card without a title (its own or its record's) is not shown, so the site shows no card for an
unpublished or deleted record, no link without a name and no record card that links nowhere. A site without a `RecordTitles` gives its record cards a title of their own.

### Restyling every block at once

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

A block's own properties are named after it (`--pf-quote-bar`, `--pf-divider-l`, …) and listed at
the top of its CSS file (`src/Quote/Quote.css`). Each block adds its CSS once per page, into the
page's style element with its CSP nonce; there are no `style` attributes. The only script of the
library is the gallery's lightbox (below); the video block's player brings its own small script
from preflow/fields (added once per page the same way).

### The gallery's lightbox

With `lightbox` switched on, a click on a thumbnail opens the image in a `<dialog>`: previous and
next buttons and the arrow keys move through the gallery's images, Esc, the close button or a click
beside the image close it, and the focus goes back to the thumbnail of the image shown last.

`src/Gallery/Gallery.js` is added once per page, inline with the page's CSP nonce, and only when a
gallery on the page has the lightbox on. Its buttons' labels for screen readers come from the lang
files (`block-library.gallery.lightbox.*`, on the gallery as `data-pf-gallery-*` attributes), so the
script holds no words. Without the script (or in a browser without `<dialog>`), each thumbnail is
still the link to its image's file.

### Changing a block's markup

A site that wants other markup writes its own block with the same key (see above) and copies the
library's template as a start: it gets the same values, ready to print.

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

Everything above is core: the layouts, the stored value, the rules a save is checked against
(which blocks a column takes, values of blocks in a column) and the template. Folio only draws the
layout picker, one block list per column and the "Not shown in this layout" panel. A REST or import
write of a page with a columns block is checked by the same rules as Folio's form.

**One sentence to remember:** the site lists the column layouts, the editor picks one, one template
renders them all, and a switch never loses a block.
