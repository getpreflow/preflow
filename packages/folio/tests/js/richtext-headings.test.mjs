// Heading levels in the rich text editor (0.103). Trix has one heading button (heading1, an h1). The
// field's data-folio-headings ("2,3") lists the levels that get a button; the editor defines all six
// heading block attributes either way, so a stored h1 or h4 survives load and save in a field that
// offers h2 and h3 only (the buttons are limited, not what the editor keeps).
// Run: node --test packages/folio/tests/js/*.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { createWindow, load } from './fake-dom.mjs';

const ADMIN_JS = fileURLToPath(new URL('../../assets/admin.js', import.meta.url));
const TEXTS = { heading_level_2: 'Heading', heading_level_3: 'Subheading', heading_level_n: 'Heading :level' };

function page(headings) {
    const w = createWindow({ body: { 'data-folio-prefix': '/folio' } });
    const script = w.document.body.appendChild(w.document.createElement('script'));
    script.setAttribute('type', 'application/json');
    script.setAttribute('id', 'folio-i18n');
    script.textContent = JSON.stringify(TEXTS);
    load(w, ADMIN_JS);
    w.Trix = { config: { blockAttributes: { default: { tagName: 'div' }, heading1: { tagName: 'h1', terminal: true, breakOnReturn: true, group: false } } } };
    const before = () => w.document.dispatchEvent(new w.Event('trix-before-initialize', { bubbles: true }));

    const editor = w.document.body.appendChild(w.document.createElement('trix-editor'));
    if (headings !== null) { editor.setAttribute('data-folio-headings', headings); }
    const toolbar = w.document.createElement('trix-toolbar');
    const group = toolbar.appendChild(w.document.createElement('span'));
    group.setAttribute('data-trix-button-group', 'block-tools');
    const h1 = group.appendChild(w.document.createElement('button'));
    h1.setAttribute('data-trix-attribute', 'heading1');
    const quote = group.appendChild(w.document.createElement('button'));
    quote.setAttribute('data-trix-attribute', 'quote');
    editor.toolbarElement = toolbar;
    const init = () => editor.dispatchEvent(new w.Event('trix-initialize', { bubbles: true }));
    const buttons = () => Array.from(toolbar.querySelectorAll('[data-trix-attribute]')).map((b) => b.getAttribute('data-trix-attribute'));

    return { w, before, init, editor, toolbar, group, buttons };
}

test('defines block attributes heading1..heading6 with tagName h1..h6', () => {
    const p = page('2,3');
    p.before();
    for (let n = 1; n <= 6; n++) {
        const def = p.w.Trix.config.blockAttributes['heading' + n];
        assert.ok(def, 'heading' + n);
        assert.equal(def.tagName, 'h' + n);
        assert.equal(def.terminal, true);
        assert.equal(def.breakOnReturn, true);
        assert.equal(def.group, false);
    }
    assert.equal(p.w.Trix.config.blockAttributes.quote, undefined, 'only headings are added');
});

test('heading toolbar buttons follow data-folio-headings', () => {
    const p = page('2,3');
    p.before();
    p.init();
    assert.deepEqual(p.buttons(), ['heading2', 'heading3', 'quote']);
    const labels = Array.from(p.toolbar.querySelectorAll('[data-trix-attribute]')).slice(0, 2).map((b) => b.getAttribute('title'));
    assert.deepEqual(labels, ['Heading', 'Subheading']);

    const none = page('');
    none.before();
    none.init();
    assert.deepEqual(none.buttons(), ['quote'], 'no heading button, the default one removed');

    const four = page('2,4');
    four.before();
    four.init();
    assert.equal(four.toolbar.querySelectorAll('[data-trix-attribute="heading4"]')[0].getAttribute('title'), 'Heading 4');
    assert.equal(four.toolbar.querySelectorAll('[data-trix-attribute="heading4"]')[0].getAttribute('aria-label'), 'Heading 4', 'the button is named for a screen reader');
});

test('an editor started twice gets its buttons once', () => {
    const p = page('2,3');
    p.before();
    p.init();
    p.init();
    assert.deepEqual(p.buttons(), ['heading2', 'heading3', 'quote']);
});

test('a heading button toggles its block attribute', () => {
    const p = page('2');
    p.before();
    p.init();
    const button = p.toolbar.querySelectorAll('[data-trix-attribute="heading2"]')[0];
    assert.equal(button.getAttribute('data-trix-attribute'), 'heading2', 'Trix toggles the block attribute named here');
    assert.equal(button.getAttribute('type'), 'button');
    assert.equal(button.hasAttribute('data-trix-key'), false);
});
