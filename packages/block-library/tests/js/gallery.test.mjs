// The gallery block's lightbox (src/Gallery/Gallery.js): a click on a thumbnail of a gallery with the
// lightbox on opens its image in a <dialog> with previous, next and close buttons (labelled with the
// words the server put on the gallery), the arrow keys move, Esc and the close button close it and
// focus goes back to the thumbnail. Without the script, or without the lightbox, a thumbnail is the
// plain link to the image's file.
// Run: node --test packages/block-library/tests/js/gallery.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { createWindow, load } from '../../../folio/tests/js/fake-dom.mjs';

const GALLERY_JS = fileURLToPath(new URL('../../src/Gallery/Gallery.js', import.meta.url));

const settle = (ms = 0) => new Promise((resolve) => setTimeout(resolve, ms));

const WORDS = {
    'data-pf-gallery-label': 'Bildansicht',
    'data-pf-gallery-close': 'Schließen',
    'data-pf-gallery-previous': 'Vorheriges Bild',
    'data-pf-gallery-next': 'Nächstes Bild',
    'data-pf-gallery-position': 'Bild :n von :count',
};

/** A gallery as Gallery.twig renders it: images (file, alt[, the link's aria-label[, the large variant]]) as linked thumbnails; lightbox: the hooks and words. */
function gallery(w, images, { lightbox = true } = {}) {
    const doc = w.document;
    const root = doc.body.appendChild(doc.createElement('div'));
    root.className = 'pf-gallery pf-gallery--columns-3';
    if (lightbox) {
        root.setAttribute('data-pf-gallery', '');
        Object.entries(WORDS).forEach(([name, value]) => root.setAttribute(name, value));
    }
    const list = root.appendChild(doc.createElement('ul'));
    list.className = 'pf-gallery__list';
    const links = images.map(([file, alt, label, large]) => {
        const item = list.appendChild(doc.createElement('li'));
        item.className = 'pf-gallery__item';
        const link = item.appendChild(doc.createElement('a'));
        link.className = 'pf-gallery__link';
        link.setAttribute('href', file);
        if (large) { link.setAttribute('data-pf-gallery-large', large); }
        if (label) { link.setAttribute('aria-label', label); }
        const picture = link.appendChild(doc.createElement('picture'));
        const img = picture.appendChild(doc.createElement('img'));
        img.setAttribute('src', file.replace('.png', '-480.webp'));
        img.setAttribute('alt', alt);
        return link;
    });
    return { root, links };
}

/** A page with a gallery of three images and the script loaded (script: false, without it). */
function page({ script = true, lightbox = true } = {}) {
    const w = createWindow();
    const g = gallery(w, [['/media/a.png', 'The sea'], ['/media/b.png', 'A hill'], ['/media/c.png', 'A door']], { lightbox });
    if (script) { load(w, GALLERY_JS); }
    return { w, ...g };
}

const dialogOf = (root) => root.querySelector('dialog.pf-gallery__dialog');
const shown = (dialog) => {
    const img = dialog.querySelector('img.pf-gallery__full');
    return [img.getAttribute('src'), img.getAttribute('alt')];
};
const button = (dialog, part) => dialog.querySelector('button.pf-gallery__' + part);

test('a click on a thumbnail opens its image in a modal dialog, labelled with the gallery\'s words', () => {
    const { w, root, links } = page();

    const event = links[1].querySelector('img').click();

    assert.equal(event.defaultPrevented, true, 'the link is not followed');
    const dialog = dialogOf(root);
    assert.ok(dialog, 'a dialog in the gallery');
    assert.equal(dialog.open, true);
    assert.equal(w.document.modals, 1, 'opened with showModal()');
    assert.equal(dialog.getAttribute('aria-label'), 'Bildansicht');
    assert.deepEqual(shown(dialog), ['/media/b.png', 'A hill'], 'the image\'s file, with the thumbnail\'s alt text');
    assert.deepEqual(['close', 'previous', 'next'].map((part) => [button(dialog, part).getAttribute('type'), button(dialog, part).getAttribute('aria-label')]), [
        ['button', 'Schließen'], ['button', 'Vorheriges Bild'], ['button', 'Nächstes Bild'],
    ]);
    assert.equal(w.document.activeElement, button(dialog, 'close'), 'focus moves into the dialog');
});

test('the arrow keys and the buttons move through the images, round from the last to the first', () => {
    const { root, links } = page();
    links[0].click();
    const dialog = dialogOf(root);

    dialog.keydown('ArrowRight');
    assert.deepEqual(shown(dialog), ['/media/b.png', 'A hill']);
    const left = dialog.keydown('ArrowLeft');
    assert.equal(left.defaultPrevented, true);
    assert.deepEqual(shown(dialog), ['/media/a.png', 'The sea']);
    dialog.keydown('ArrowLeft');
    assert.deepEqual(shown(dialog), ['/media/c.png', 'A door'], 'from the first back to the last');
    button(dialog, 'next').click();
    assert.deepEqual(shown(dialog), ['/media/a.png', 'The sea'], 'from the last on to the first');
    button(dialog, 'previous').click();
    assert.deepEqual(shown(dialog), ['/media/c.png', 'A door']);
    assert.equal(dialog.keydown('a').defaultPrevented, false, 'other keys are left alone');
});

test('Esc closes the dialog and focus returns to the thumbnail of the image shown', async () => {
    const { w, root, links } = page();
    links[0].focus();
    links[0].click();
    const dialog = dialogOf(root);
    dialog.keydown('ArrowRight');

    dialog.escape();
    await settle();

    assert.equal(dialog.open, false);
    assert.equal(w.document.modals, 0);
    assert.equal(w.document.activeElement, links[1], 'the thumbnail of the image it showed last');
});

test('the close button closes it, and the next click opens the same dialog again', async () => {
    const { w, root, links } = page();
    links[2].click();
    const dialog = dialogOf(root);

    button(dialog, 'close').click();
    await settle();

    assert.equal(dialog.open, false);
    assert.equal(w.document.activeElement, links[2]);
    links[0].click();
    assert.equal(root.querySelectorAll('dialog').length, 1, 'one dialog per gallery');
    assert.equal(dialog.open, true);
    assert.deepEqual(shown(dialog), ['/media/a.png', 'The sea']);
});

test('each move is announced, and an image without alt text takes its link\'s name', async () => {
    const w = createWindow();
    const { root, links } = gallery(w, [['/media/a.png', 'The sea'], ['/media/b.png', '', 'Bild 2 von 2']]);
    load(w, GALLERY_JS);

    links[0].click();
    const dialog = dialogOf(root);
    const status = dialog.querySelector('.pf-gallery__status');

    assert.equal(status.getAttribute('aria-live'), 'polite');
    await settle(150);
    assert.equal(status.textContent, 'Bild 1 von 2', 'the gallery\'s words with the place filled in');
    dialog.keydown('ArrowRight');
    assert.equal(status.textContent, 'Bild 2 von 2');
    assert.deepEqual(shown(dialog), ['/media/b.png', 'Bild 2 von 2'], 'no empty alt in the lightbox');
});

test('on opening, the status is empty and filled a moment after the dialog opened, so it is announced', async () => {
    const { w, root, links } = page();

    links[1].click();
    const dialog = dialogOf(root);
    const status = dialog.querySelector('.pf-gallery__status');

    assert.equal(dialog.open, true);
    assert.ok(w.document.body.contains(status), 'the live region is in the open dialog');
    assert.equal(status.textContent, '', 'empty when the dialog opens: a screen reader announces a change, not a region shown with its text');
    await settle(150);
    assert.equal(status.textContent, 'Bild 2 von 3', 'its text set after the dialog opened');
    button(dialog, 'next').click();
    assert.equal(status.textContent, 'Bild 3 von 3', 'a move inside the open dialog changes the region at once');
});

test('a reopened dialog announces again, also on the same image', async () => {
    const { root, links } = page();
    links[0].click();
    const dialog = dialogOf(root);
    const status = dialog.querySelector('.pf-gallery__status');
    await settle(150);
    assert.equal(status.textContent, 'Bild 1 von 3');

    for (const [link, text] of [[links[2], 'Bild 3 von 3'], [links[2], 'Bild 3 von 3']]) {
        button(dialog, 'close').click();
        await settle();
        link.click();
        assert.equal(dialog.open, true);
        assert.equal(status.textContent, '', 'emptied on opening, before its text is set again');
        await settle(150);
        assert.equal(status.textContent, text);
    }
});

test('the dialog loads the large variant the link names, the file without one', () => {
    const w = createWindow();
    const { root, links } = gallery(w, [['/media/a.png', 'The sea', null, '/media/a-1600.webp'], ['/media/b.png', 'A hill']]);
    load(w, GALLERY_JS);

    links[0].click();
    const dialog = dialogOf(root);

    assert.deepEqual(shown(dialog), ['/media/a-1600.webp', 'The sea'], 'data-pf-gallery-large, not the file');
    dialog.keydown('ArrowRight');
    assert.deepEqual(shown(dialog), ['/media/b.png', 'A hill'], 'without one: the link\'s href');
    assert.equal(links[0].getAttribute('href'), '/media/a.png', 'the link itself still leads to the file');
});

test('a gallery with one image has no previous and next buttons', () => {
    const w = createWindow();
    const { root, links } = gallery(w, [['/media/a.png', 'The sea']]);
    load(w, GALLERY_JS);

    links[0].click();

    const dialog = dialogOf(root);
    assert.equal(button(dialog, 'previous').hidden, true);
    assert.equal(button(dialog, 'next').hidden, true);
    dialog.keydown('ArrowRight');
    assert.deepEqual(shown(dialog), ['/media/a.png', 'The sea']);
});

test('without the script, or without the lightbox, a thumbnail is a plain link', () => {
    for (const options of [{ script: false }, { lightbox: false }]) {
        const { root, links } = page(options);

        const event = links[0].click();

        assert.equal(event.defaultPrevented, false, 'the browser follows the link to the file');
        assert.equal(dialogOf(root), null, 'no dialog');
    }
});

test('a click with a modifier key (a new tab) is left to the browser', () => {
    const { root, links } = page();

    for (const init of [{ metaKey: true }, { ctrlKey: true }, { shiftKey: true }, { button: 1 }]) {
        assert.equal(links[0].click(init).defaultPrevented, false);
    }
    assert.equal(dialogOf(root), null);
});

test('loading the script twice adds one listener', () => {
    const { w, root, links } = page();
    load(w, GALLERY_JS);

    links[0].click();
    dialogOf(root).keydown('ArrowRight');

    assert.deepEqual(shown(dialogOf(root)), ['/media/b.png', 'A hill'], 'one step, not two');
});
