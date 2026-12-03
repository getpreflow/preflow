// Click-to-edit (0.102): a click on an entry a block prints itself (an icon list entry, a flip card,
// marked by block_mark()) opens that entry's card in the form and focuses its first text field (0.102.1: not the icon picker's search box), its parent
// cards opened around it. Only the editor's form pane scrolls: the Folio window never moves (a
// scrolled window hid the sidebar's top and left a grey band at the bottom), and inside the preview
// frame only the frame scrolls. Run: node --test packages/folio/tests/js/*.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { createWindow, load } from './fake-dom.mjs';

const ADMIN_JS = fileURLToPath(new URL('../../assets/admin.js', import.meta.url));
const BLOCKS_JS = fileURLToPath(new URL('../../assets/blocks.js', import.meta.url));
const PREVIEW_JS = fileURLToPath(new URL('../../assets/preview-editor.js', import.meta.url));

const LIST = 'a000000000000001';
const ENTRY_1 = 'e000000000000001';
const ENTRY_2 = 'e000000000000002';

/** The split editor: a blocks field with an icon list card (closed) holding two entry cards (closed). */
function editor() {
    const w = createWindow();
    const doc = w.document;
    doc.documentElement.setAttribute('lang', 'en');
    const log = { intoView: [], windowScrolls: 0, focusOptions: [] };
    const origCreate = doc.createElement;
    doc.createElement = (tag) => {
        const e = origCreate(tag);
        e.scrollIntoView = () => { log.intoView.push(e); };
        return e;
    };
    const el = (parent, tag, attrs = {}, cls = '') => {
        const e = parent.appendChild(doc.createElement(tag));
        Object.entries(attrs).forEach(([k, v]) => e.setAttribute(k, v));
        if (cls) { e.className = cls; }
        return e;
    };
    w.innerWidth = 800; // starts in form mode: no preview render is posted
    w.scrollTo = () => { log.windowScrolls++; };
    w.scrollBy = () => { log.windowScrolls++; };
    const splitEl = el(doc.body, 'div', { 'data-folio-split': '', 'data-mode': 'form' }, 'folio-split');
    splitEl.style = { setProperty() {} };
    // The form pane: the element that scrolls (overflow-y: auto), 600 px tall, 100 px below the window's top.
    const pane = el(splitEl, 'div', {}, 'folio-split-form');
    pane.scrollTop = 0;
    pane.scrollHeight = 3000;
    pane.clientHeight = 600;
    pane.getBoundingClientRect = () => ({ top: 100, left: 0, width: 600, height: 600, bottom: 700 });
    pane.scrollTo = (opts) => { pane.scrollTop = typeof opts === 'object' ? opts.top : opts; };
    w.getComputedStyle = (node) => ({ overflowY: node === pane ? 'auto' : (node === doc.documentElement || node === doc.body ? 'hidden' : 'visible') });
    const stage = el(splitEl, 'section', { 'data-folio-stage': '', 'data-preview-url': '/folio/page/preview' });
    const frame = el(stage, 'iframe', { name: 'folio-preview-frame' }, 'folio-preview-frame');
    frame.contentWindow.location = { href: 'https://site.test/folio/page/preview' };
    frame.contentWindow.postMessage = () => {};
    const wrap = el(pane, 'div', {}, 'folio-form');
    const form = el(wrap, 'form', { id: 'folio-record' });
    const title = el(form, 'input', { name: 'title' });
    title.name = 'title';
    const field = el(form, 'div', { 'data-blocks-field': '' }, 'folio-blocks');
    const list = el(field, 'div', { 'data-blocks-list': '' }, 'folio-blocks-list');
    const card = (parent, uid, inputs) => {
        const c = el(parent, 'div', { id: 'block-' + uid, 'data-block-card': '', 'data-block-uid': uid }, 'folio-block-card');
        const h = el(c, 'div', {}, 'folio-block-head');
        el(h, 'button', { type: 'button', 'data-block-collapse': '', 'aria-expanded': 'false' }, 'folio-block-toggle');
        const body = el(c, 'div', {}, 'folio-block-body');
        const controls = inputs.map(([name, type, extra = {}]) => {
            const group = el(body, 'div', {}, 'form-group');
            const input = type === 'textarea' ? el(group, 'textarea', { name, ...extra }) : el(group, 'input', { name, type, ...extra });
            input.name = name;
            if (type !== 'textarea') { input.type = type; }
            const focus = input.focus.bind(input);
            input.focus = (opts) => { log.focusOptions.push(opts); focus(opts); };
            return input;
        });
        return { c, body, controls };
    };
    // The list's own fields first (a "1 column" radio), then its entries.
    const parent = card(list, LIST, [[`sections[${LIST}][columns]`, 'radio'], [`sections[${LIST}][title]`, 'text']]);
    const nested = el(parent.body, 'div', { 'data-blocks-field': '' }, 'folio-blocks');
    const nestedList = el(nested, 'div', { 'data-blocks-list': '' }, 'folio-blocks-list');
    // An entry as a flip card has it: the icon picker first (its search box, then the icons as radios),
    // then its text fields; "details" far below the card's top, past the icon grid.
    const entries = [ENTRY_1, ENTRY_2].map((uid) => card(nestedList, uid, [
        [`icon-search-${uid}`, 'search', { 'data-folio-no-edit': '' }],
        [`sections[${LIST}][items][${uid}][icon]`, 'radio'],
        [`sections[${LIST}][items][${uid}][text]`, 'text'],
        [`sections[${LIST}][items][${uid}][details]`, 'textarea'],
    ]));
    entries[1].c.getBoundingClientRect = () => ({ top: 1500, left: 0, width: 600, height: 1200, bottom: 2700 });
    entries[1].controls.forEach((input, i) => {
        const top = [1550, 1600, 1900, 2300][i];
        input.parentElement.getBoundingClientRect = () => ({ top, left: 0, width: 600, height: 80, bottom: top + 80 });
    });
    el(doc.body, 'div', { 'data-folio-toasts': '' });
    load(w, ADMIN_JS);
    load(w, BLOCKS_JS);
    frame.dispatchEvent(new w.Event('load'));
    const select = (uid, fieldName = null) => w.receive({ source: 'folio-preview', type: 'select', uid, field: fieldName }, 'https://site.test', frame.contentWindow);
    return { w, doc, log, pane, parent, entries, select };
}

test('a click on a nested entry opens its card, the cards around it, and focuses its first text field', () => {
    const e = editor();
    e.select(ENTRY_2);

    assert.equal(e.parent.c.classList.contains('is-open'), true, 'the list around it opens');
    assert.equal(e.entries[1].c.classList.contains('is-open'), true, 'the entry opens');
    assert.equal(e.entries[0].c.classList.contains('is-open'), false, 'its sibling stays closed');
    // 0.102.1: not the icon picker's search box (it focused that, the details far below), not a radio.
    assert.equal(e.doc.activeElement, e.entries[1].controls[2], 'its first text field, not the search box, an icon or the list\'s "1 column" radio');
});

test('a click on a field inside a nested entry focuses that field', () => {
    const e = editor();
    e.select(ENTRY_1, 'text');
    assert.equal(e.doc.activeElement, e.entries[0].controls[2]);
});

test('a clicked field far below its card\'s top is scrolled into the pane, the pane only', () => {
    const e = editor();
    e.select(ENTRY_2, 'details');

    assert.equal(e.doc.activeElement, e.entries[1].controls[3], 'the field that was clicked');
    assert.equal(e.log.windowScrolls, 0, 'the window stays where it is');
    // The card's top (1500) would leave the field (2300..2380) below the 600 px pane: the field's
    // group comes to the top of the pane instead (pane top 100, a little room above).
    assert.ok(e.pane.scrollTop > 2100 && e.pane.scrollTop <= 2200, 'the pane brings the field into view: ' + e.pane.scrollTop);
});

test('an entry with no text field falls back to its first control that is not a search box', () => {
    const e = editor();
    e.entries[0].controls[2].parentElement.remove();
    e.entries[0].controls[3].parentElement.remove();
    e.select(ENTRY_1);
    assert.equal(e.doc.activeElement, e.entries[0].controls[1], 'the icon radio, the one field it has');
});

test('selecting scrolls only the form pane, never the Folio window', () => {
    const e = editor();
    e.select(ENTRY_2);

    assert.equal(e.log.intoView.length, 0, 'no scrollIntoView: it scrolls every ancestor, the window included');
    assert.equal(e.log.windowScrolls, 0, 'the window stays where it is');
    assert.ok(e.log.focusOptions.length > 0 && e.log.focusOptions.every((o) => o && o.preventScroll === true), 'the focus does not scroll');
    // The card's top (1500, the pane's at 100) with a little room above it.
    assert.ok(e.pane.scrollTop > 1300 && e.pane.scrollTop <= 1400, 'the pane brings the card into view: ' + e.pane.scrollTop);
});

// ---- Inside the preview frame --------------------------------------------------------------------

function preview() {
    const w = createWindow();
    const doc = w.document;
    const sent = [];
    const log = { intoView: 0, frameScrolls: [] };
    w.parent = { postMessage(msg) { sent.push(msg); }, document: { getElementById: () => null } };
    w.requestAnimationFrame = (fn) => { fn(); return 0; };
    w.CSS = { escape: (s) => s };
    w.innerHeight = 800;
    w.scrollY = 0;
    w.Object = Object;
    w.scrollTo = (opts) => { log.frameScrolls.push(typeof opts === 'object' ? opts.top : opts); };
    const origCreate = doc.createElement;
    doc.createElement = (tag) => {
        const e = origCreate(tag);
        e.style = {};
        e.scrollIntoView = () => { log.intoView++; };
        return e;
    };
    const el = (parent, tag, attrs = {}) => {
        const e = parent.appendChild(doc.createElement(tag));
        Object.entries(attrs).forEach(([k, v]) => e.setAttribute(k, v));
        return e;
    };
    // An icon list (block) with two entries marked by block_mark(), the second with a field target.
    const block = el(doc.body, 'div', { 'data-folio-block': LIST, 'data-folio-label': 'Icon list' });
    const ul = el(block, 'ul');
    const first = el(ul, 'li', { 'data-folio-block': ENTRY_1, 'data-folio-label': 'Entry' });
    const firstText = el(first, 'p');
    const second = el(ul, 'li', { 'data-folio-block': ENTRY_2, 'data-folio-label': 'Entry' });
    const secondText = el(second, 'p', { 'data-folio-edit': 'text' });
    const heading = el(block, 'h3', { 'data-folio-edit': 'title' });
    const far = el(doc.body, 'section', { 'data-folio-block': 'f000000000000009', 'data-folio-label': 'Far' });
    far.getBoundingClientRect = () => ({ left: 0, top: 2400, width: 300, height: 200, bottom: 2600 });
    const team = el(doc.body, 'section', { id: 'team' });
    team.getBoundingClientRect = () => ({ left: 0, top: 1200, width: 300, height: 200, bottom: 1400 });
    load(w, PREVIEW_JS);
    const last = () => sent.filter((m) => m.type === 'select').pop();
    return { w, doc, sent, log, first, firstText, secondText, heading, last };
}

test('in the preview, a click on a nested entry selects the entry, not the block around it', () => {
    const p = preview();
    p.firstText.click();
    assert.deepEqual({ uid: p.last().uid, field: p.last().field }, { uid: ENTRY_1, field: null });
    p.secondText.click();
    assert.deepEqual({ uid: p.last().uid, field: p.last().field }, { uid: ENTRY_2, field: 'text' }, 'and the field clicked in it');
    p.heading.click();
    assert.deepEqual({ uid: p.last().uid, field: p.last().field }, { uid: LIST, field: 'title' }, 'the block\'s own parts select the block');
});

test('in the preview, bringing a block into view scrolls the frame only', () => {
    const p = preview();
    p.w.receive({ source: 'folio-editor', type: 'highlight', uid: 'f000000000000009', field: null, scroll: true, sticky: true }, p.w.location.origin, p.w.parent);

    assert.equal(p.log.intoView, 0, 'no scrollIntoView: from a frame it scrolls the Folio window too');
    assert.equal(p.log.frameScrolls.length, 1);
    assert.equal(p.log.frameScrolls[0], 2400 - (800 - 200) / 2, 'the block centred in the frame');
});

test('in the preview, an in-page anchor scrolls the frame only', () => {
    const p = preview();
    const link = p.doc.body.appendChild(p.doc.createElement('a'));
    link.setAttribute('href', '#team');

    assert.equal(link.click().defaultPrevented, true);
    assert.equal(p.log.intoView, 0);
    assert.deepEqual(p.log.frameScrolls, [1200]);
});
