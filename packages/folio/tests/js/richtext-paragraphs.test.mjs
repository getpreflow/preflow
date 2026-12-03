// Rich text keeps its paragraphs (0.102.1). Trix's own block is a <div>; a <p> it reads (an import,
// an API write, "Write a draft") it takes in with the paragraph's margins as line breaks and writes
// back at once as "<div><br>text<br><br></div>": every editor load (and so every live-preview
// refresh and save) changed the stored text, with an empty first line. admin.js, which loads before
// trix.js, makes Trix's block a <p> as the first editor starts (trix-before-initialize), so
// "<p>text</p>" comes back unchanged. Checked in Chrome against the vendored Trix 2.1.19: <p> in,
// the same <p> out; a <div> paragraph comes back as <p>.
// Run: node --test packages/folio/tests/js/*.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { createWindow, load } from './fake-dom.mjs';

const ADMIN_JS = fileURLToPath(new URL('../../assets/admin.js', import.meta.url));

function page() {
    const w = createWindow({ body: { 'data-folio-prefix': '/folio' } });
    load(w, ADMIN_JS);
    // trix.js comes after admin.js: Trix and its config exist once the first editor starts.
    w.Trix = { config: { blockAttributes: { default: { tagName: 'div', parse: false }, quote: { tagName: 'blockquote' } } } };
    const start = () => w.document.dispatchEvent(new w.Event('trix-before-initialize', { bubbles: true }));
    return { w, start };
}

test('the first rich text editor starts with <p> as its paragraph', () => {
    const p = page();
    p.start();
    assert.equal(p.w.Trix.config.blockAttributes.default.tagName, 'p');
    assert.equal(p.w.Trix.config.blockAttributes.default.parse, false, 'the rest of the block config stays');
    assert.equal(p.w.Trix.config.blockAttributes.quote.tagName, 'blockquote');
});

test('a page without Trix (no rich text field) is left alone', () => {
    const w = createWindow({ body: { 'data-folio-prefix': '/folio' } });
    load(w, ADMIN_JS);
    assert.doesNotThrow(() => w.document.dispatchEvent(new w.Event('trix-before-initialize', { bubbles: true })));
});

test('booting twice listens once', () => {
    const p = page();
    load(p.w, ADMIN_JS);
    p.w.Trix.config.blockAttributes.default.tagName = 'div';
    let calls = 0;
    const def = p.w.Trix.config.blockAttributes.default;
    Object.defineProperty(def, 'tagName', { get: () => 'div', set: () => { calls++; }, configurable: true });
    p.start();
    assert.equal(calls, 1, 'one listener, not one per boot');
});
