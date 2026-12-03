// The flip cards block's script (src/FlipCards/FlipCards.js): it marks each block ready
// (data-pf-flip-cards-ready, which turns the cards on in FlipCards.css), gives each card button its
// aria-expanded and aria-controls (the markup has none: without the script it opens nothing), hides
// the details, and a
// click on a card (or Enter, which a button turns into a click) opens its details over the grid;
// the close button, Escape or a second click closes them and focus goes back to the card. A block
// in an editing render (pf-flip-cards--editing) is left alone. Calling the init again adds no second
// listener; a block the live preview swapped in works again.
// Run: node --test packages/block-library/tests/js/flip-cards.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { createWindow, load } from '../../../folio/tests/js/fake-dom.mjs';

const FLIP_JS = fileURLToPath(new URL('../../src/FlipCards/FlipCards.js', import.meta.url));

/** One card as FlipCards.twig renders it: a button and its details panel, or (no details) a div. */
function card(doc, list, id, { details = true } = {}) {
    const item = list.appendChild(doc.createElement('li'));
    item.className = 'pf-flip-cards__item';
    const face = item.appendChild(doc.createElement(details ? 'button' : 'div'));
    face.className = 'pf-flip-cards__card';
    if (!details) {
        return { item, button: face };
    }
    face.setAttribute('type', 'button');
    const panel = item.appendChild(doc.createElement('div'));
    panel.className = 'pf-flip-cards__details';
    panel.setAttribute('id', id);
    panel.setAttribute('role', 'region');
    panel.setAttribute('tabindex', '-1');
    const close = panel.appendChild(doc.createElement('button'));
    close.className = 'pf-flip-cards__close';
    close.setAttribute('type', 'button');
    return { item, button: face, panel, close };
}

/** A flip cards block (inside its component wrapper) with two cards with details and one without. */
function block(w, { prefix = 'fc', editing = false } = {}) {
    const doc = w.document;
    const wrapper = doc.body.appendChild(doc.createElement('div'));
    const root = wrapper.appendChild(doc.createElement('div'));
    root.className = 'pf-flip-cards pf-flip-cards--cols-3' + (editing ? ' pf-flip-cards--editing' : '');
    const list = root.appendChild(doc.createElement('ul'));
    list.className = 'pf-flip-cards__grid';
    return { wrapper, root, cards: [card(doc, list, prefix + '-1'), card(doc, list, prefix + '-2'), card(doc, list, prefix + '-3', { details: false })] };
}

function page() {
    const w = createWindow();
    w.matchMedia = (query) => ({ matches: false, media: query });
    return w;
}

test('init marks the block ready and hides the details; a click opens them, a second click closes them', () => {
    const w = page();
    const { root, cards: [a, b] } = block(w);
    load(w, FLIP_JS);

    assert.equal(root.getAttribute('data-pf-flip-cards-ready'), '');
    assert.equal(a.button.getAttribute('aria-expanded'), 'false', 'the script, not the markup, says the card opens something');
    assert.equal(a.button.getAttribute('aria-controls'), 'fc-1', 'and which panel');
    assert.equal(b.button.getAttribute('aria-controls'), 'fc-2');
    assert.equal(a.panel.hidden, true);
    assert.equal(b.panel.hidden, true);

    a.button.click();
    assert.equal(a.button.getAttribute('aria-expanded'), 'true');
    assert.equal(a.panel.hidden, false);
    assert.ok(root.classList.contains('pf-flip-cards--open'));
    assert.ok(a.item.classList.contains('pf-flip-cards__item--open'));
    assert.equal(w.document.activeElement, a.panel, 'focus goes to the details');

    // Another card closes the first.
    b.button.click();
    assert.equal(a.button.getAttribute('aria-expanded'), 'false');
    assert.equal(a.panel.hidden, true);
    assert.equal(b.button.getAttribute('aria-expanded'), 'true');
    assert.ok(!a.item.classList.contains('pf-flip-cards__item--open'));

    b.button.click();
    assert.equal(b.button.getAttribute('aria-expanded'), 'false');
    assert.equal(b.panel.hidden, true);
    assert.ok(!root.classList.contains('pf-flip-cards--open'));
});

test('Escape and the close button close the details and return focus to the card', () => {
    const w = page();
    const { root, cards: [a] } = block(w);
    load(w, FLIP_JS);

    a.button.click();
    const escape = a.panel.keydown('Escape');
    assert.equal(a.button.getAttribute('aria-expanded'), 'false');
    assert.equal(a.panel.hidden, true);
    assert.equal(w.document.activeElement, a.button);
    assert.ok(escape.defaultPrevented);
    assert.ok(!root.classList.contains('pf-flip-cards--open'));

    // Escape with nothing open does nothing (and leaves the key to others).
    assert.equal(a.button.keydown('Escape').defaultPrevented, false);

    a.button.click();
    a.close.click();
    assert.equal(a.button.getAttribute('aria-expanded'), 'false');
    assert.equal(a.panel.hidden, true);
    assert.equal(w.document.activeElement, a.button);
});

test('a block in an editing render is left alone', () => {
    const w = page();
    const { root, cards: [a] } = block(w, { editing: true });
    load(w, FLIP_JS);

    assert.equal(root.hasAttribute('data-pf-flip-cards-ready'), false);
    assert.equal(a.panel.hidden, false, 'the details stay in view');
    a.button.click();
    assert.equal(a.button.getAttribute('aria-expanded'), null, 'nothing opens, so nothing claims to');
    assert.equal(a.button.getAttribute('aria-controls'), null);
});

test('a second init adds no listener; a block the live preview swapped in works again', () => {
    const w = page();
    const first = block(w, { prefix: 'one' });
    load(w, FLIP_JS);

    w.initFlipCards(w.document);
    w.initFlipCards(first.wrapper);
    assert.equal((first.cards[0].button.listeners.click || []).length + (first.root.listeners.click || []).length, 1, 'one click listener after three inits');
    first.cards[0].button.click();
    assert.equal(first.cards[0].button.getAttribute('aria-expanded'), 'true', 'one toggle, not three');
    assert.equal((w.document.listeners['htmx:load'] || []).length, 1);

    // The live preview replaces the block's element: htmx:load re-runs the init on it.
    first.wrapper.remove();
    const swapped = block(w, { prefix: 'two' });
    w.document.dispatchEvent(new w.CustomEvent('htmx:load', { detail: { elt: swapped.wrapper } }));
    assert.equal(swapped.root.getAttribute('data-pf-flip-cards-ready'), '');
    assert.equal(swapped.cards[1].panel.hidden, true);
    swapped.cards[1].button.click();
    assert.equal(swapped.cards[1].button.getAttribute('aria-expanded'), 'true');
    swapped.cards[1].panel.keydown('Escape');
    assert.equal(w.document.activeElement, swapped.cards[1].button);
    assert.equal((w.document.listeners['htmx:load'] || []).length, 1, 'no second swap listener');
});

test('under prefers-reduced-motion the cards still open (the motion is FlipCards.css\'s, which drops it)', () => {
    const w = createWindow();
    w.matchMedia = (query) => ({ matches: query.includes('prefers-reduced-motion: reduce'), media: query });
    const { root, cards: [a] } = block(w);
    load(w, FLIP_JS);

    assert.equal(root.getAttribute('data-pf-flip-cards-ready'), '');
    a.button.click();
    assert.equal(a.panel.hidden, false);
});
