// The section block's parallax (src/Section/Section.js): a section with an image background and
// parallax on (pf-section--parallax) moves its image (.pf-section__bg) by 0.3 × the section's
// offset from the viewport's centre while the page scrolls, once per animation frame, at most
// 0.3 × the section's height either way (the room Section.css gives the image). Under
// prefers-reduced-motion: reduce nothing moves; calling the init again (after the live preview or
// an htmx swap put a section in) adds no second listener and starts only the new sections.
// Run: node --test packages/block-library/tests/js/section-parallax.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { createWindow, load } from '../../../folio/tests/js/fake-dom.mjs';

const SECTION_JS = fileURLToPath(new URL('../../src/Section/Section.js', import.meta.url));

/** A section as Section.twig renders it: with parallax, the image inside its backdrop; top: its box's top on screen. */
function section(w, { parallax = true, top = 0, height = 400 } = {}) {
    const doc = w.document;
    const el = doc.body.appendChild(doc.createElement('section'));
    el.className = 'pf-section pf-section--none pf-section--image' + (parallax ? ' pf-section--parallax' : '');
    el.box = { top, height };
    el.getBoundingClientRect = () => ({ left: 0, top: el.box.top, width: 800, height: el.box.height });
    const backdrop = el.appendChild(doc.createElement('div'));
    backdrop.className = 'pf-section__backdrop';
    const bg = backdrop.appendChild(doc.createElement('img'));
    bg.className = 'pf-section__bg';
    bg.style = {};
    return { el, bg };
}

/** A window of 600px height with requestAnimationFrame run by flush() and prefers-reduced-motion as given. */
function page({ reduce = false } = {}) {
    const w = createWindow();
    w.innerHeight = 600;
    w.frames = [];
    w.requestAnimationFrame = (fn) => { w.frames.push(fn); return w.frames.length; };
    w.matchMedia = (query) => ({ matches: reduce && query.includes('prefers-reduced-motion: reduce'), media: query });
    w.flush = () => { const run = w.frames.splice(0); run.forEach((fn) => fn(0)); return run.length; };
    w.scroll = () => (w.listeners.scroll || []).forEach((fn) => fn(new w.Event('scroll')));
    return w;
}

test('scrolling moves the image by 0.3 × the section\'s offset from the viewport centre, once per frame', () => {
    const w = page();
    const { el, bg } = section(w, { top: 500, height: 400 });
    load(w, SECTION_JS);
    w.flush();

    // centre of the section at 700, the viewport's at 300: offset 400 → -120px.
    assert.equal(bg.style.transform, 'translate3d(0, -120px, 0)', 'placed on start');
    assert.equal(el.getAttribute('data-pf-section-ready'), '');

    el.box.top = 100; // centre 300: no offset
    w.scroll();
    w.scroll();
    assert.equal(w.frames.length, 1, 'two scroll events, one frame');
    w.flush();
    assert.equal(bg.style.transform, 'translate3d(0, 0px, 0)');

    el.box.top = -100; // centre 100: offset -200 → 60px
    w.scroll();
    w.flush();
    assert.equal(bg.style.transform, 'translate3d(0, 60px, 0)');
});

test('the shift never exceeds the image\'s slack of 0.3 × the section\'s height, so no gap shows', () => {
    const w = page();
    w.innerHeight = 900;
    // A short section (300px) at the viewport's bottom edge: its centre at 1050, the viewport's at 450.
    // Unbounded, 0.3 × 600 = -180px; the image has only 0.3 × 300 = 90px of room above and below.
    const { el, bg } = section(w, { top: 900, height: 300 });
    load(w, SECTION_JS);
    w.flush();
    assert.equal(bg.style.transform, 'translate3d(0, -90px, 0)', 'clamped to -0.3 × the height');

    el.box.top = -300; // centre at -150: offset -600 → unbounded 180px
    w.scroll();
    w.flush();
    assert.equal(bg.style.transform, 'translate3d(0, 90px, 0)', 'clamped to +0.3 × the height');
});

test('a section without parallax, or a page without one, is left alone', () => {
    const w = page();
    const { bg } = section(w, { parallax: false, top: 500 });
    load(w, SECTION_JS);
    w.flush();

    assert.equal(bg.style.transform, undefined);
    assert.equal((w.listeners.scroll || []).length, 0, 'no listener for a page without a parallax section');
});

test('under prefers-reduced-motion nothing moves and no listener is added', () => {
    const w = page({ reduce: true });
    const { el, bg } = section(w, { top: 500 });
    load(w, SECTION_JS);
    w.flush();
    w.scroll();
    w.flush();

    assert.equal(bg.style.transform, undefined);
    assert.equal((w.listeners.scroll || []).length, 0);
    assert.equal(el.hasAttribute('data-pf-section-ready'), false);
});

test('a second init adds no listener and starts only the sections a swap added', () => {
    const w = page();
    const first = section(w, { top: 500 });
    load(w, SECTION_JS);
    w.flush();
    assert.equal(w.listeners.scroll.length, 1);

    w.initSectionParallax(w.document);
    assert.equal(w.listeners.scroll.length, 1, 'the same page: no second listener');
    assert.equal((w.listeners.resize || []).length, 1);

    // The live preview (or an htmx swap) replaces the section with a new one: htmx:load re-runs the init on it.
    first.el.remove();
    const swapped = section(w, { top: 100 });
    const load_ = new w.CustomEvent('htmx:load', { detail: { elt: swapped.el } });
    w.document.dispatchEvent(load_);
    w.flush();
    assert.equal(swapped.el.getAttribute('data-pf-section-ready'), '');
    assert.equal(swapped.bg.style.transform, 'translate3d(0, 0px, 0)', 'the swapped-in section moves too');
    assert.equal(w.listeners.scroll.length, 1);

    first.bg.style.transform = 'kept';
    w.scroll();
    w.flush();
    assert.equal(first.bg.style.transform, 'kept', 'a section swapped out is no longer moved');
});
