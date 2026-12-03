// The map's script (assets/map.js): a click on the load button puts one iframe with the stored
// address in the box; before that, the page holds no iframe.
// Run: node --test packages/fields/tests/js/map.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const SCRIPT = readFileSync(fileURLToPath(new URL('../../assets/map.js', import.meta.url)), 'utf8');

/** Just enough of the DOM: elements with attributes, closest(), querySelector() by tag and/or attribute, append(), remove(). */
class El {
    constructor(tag, attrs = {}) {
        this.tagName = tag.toUpperCase();
        this.attrs = { ...attrs };
        this.children = [];
        this.parentNode = null;
        this.classes = new Set();
        this.classList = { add: (c) => this.classes.add(c) };
        this.focused = false;
    }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
    append(...nodes) { for (const n of nodes) { n.parentNode = this; this.children.push(n); } return this; }
    matches(selector) {
        const m = /^([a-z]*)(?:\[([a-z-]+)\])?$/.exec(selector);
        return m !== null && (m[1] === '' || m[1].toUpperCase() === this.tagName) && (m[2] === undefined || m[2] in this.attrs);
    }
    closest(selector) { let n = this; while (n instanceof El) { if (n.matches(selector)) { return n; } n = n.parentNode; } return null; }
    querySelector(selector) {
        for (const c of this.children) {
            if (c.matches(selector)) { return c; }
            const found = c.querySelector(selector);
            if (found) { return found; }
        }
        return null;
    }
    querySelectorAll(selector) {
        const found = [];
        for (const c of this.children) {
            if (c.matches(selector)) { found.push(c); }
            found.push(...c.querySelectorAll(selector));
        }
        return found;
    }
    remove() { if (this.parentNode) { const s = this.parentNode.children; s.splice(s.indexOf(this), 1); this.parentNode = null; } }
    focus() { this.focused = true; }
}

function page() {
    const listeners = [];
    const document = {
        documentElement: new El('html'),
        addEventListener: (type, fn) => listeners.push([type, fn]),
        createElement: (tag) => new El(tag),
    };
    const button = new El('button', { 'data-preflow-map-load': '' });
    const note = new El('p', { 'data-preflow-map-note': '' });
    const box = new El('div', {
        'data-preflow-map': '',
        'data-map-src': 'https://www.google.com/maps?q=47.3769,8.5417&z=15&output=embed',
        'data-map-title': 'Our practice',
    }).append(note, button, new El('a', {}));
    const context = vm.createContext({ document, Element: El });
    const click = (target) => {
        let prevented = false;
        for (const [type, fn] of listeners) {
            if (type === 'click') { fn({ target, preventDefault: () => { prevented = true; } }); }
        }
        return prevented;
    };
    return { context, listeners, box, button, note, click, document };
}

test('a click on the load button puts one iframe with the stored address and title in the box', () => {
    const p = page();
    vm.runInContext(SCRIPT, p.context);
    assert.equal(p.box.querySelector('iframe'), null, 'no iframe before the click');

    assert.equal(p.click(p.button), true);
    const frames = p.box.querySelectorAll('iframe');
    assert.equal(frames.length, 1);
    assert.equal(frames[0].attrs.src, 'https://www.google.com/maps?q=47.3769,8.5417&z=15&output=embed');
    assert.equal(frames[0].attrs.title, 'Our practice');
    assert.equal(p.box.querySelector('button'), null, 'the button is gone');
    assert.equal(p.box.querySelector('p'), null, 'the note is gone with it');
    assert.ok(p.box.classes.has('is-loaded'));
    assert.ok(frames[0].focused);
    assert.equal(frames[0].attrs.referrerpolicy, 'no-referrer', 'the provider learns nothing of the page');
});

test('the script marks the page, so the CSS shows the button and note only where they work', () => {
    const p = page();
    assert.equal(p.document.documentElement.getAttribute('data-preflow-maps'), null);
    vm.runInContext(SCRIPT, p.context);
    assert.equal(p.document.documentElement.getAttribute('data-preflow-maps'), '');
});

test('a second click, a click elsewhere and a second run of the script change nothing more', () => {
    const p = page();
    vm.runInContext(SCRIPT, p.context);
    vm.runInContext(SCRIPT, p.context);
    assert.equal(p.listeners.length, 1, 'one listener however often the script runs');

    assert.equal(p.click(new El('a', {})), false);
    assert.equal(p.click('not an element'), false);
    assert.equal(p.box.querySelector('iframe'), null);

    p.click(p.button);
    p.click(p.button);
    assert.equal(p.box.querySelectorAll('iframe').length, 1, 'one iframe only');
});

test('a box without a stored address loads nothing', () => {
    const p = page();
    delete p.box.attrs['data-map-src'];
    vm.runInContext(SCRIPT, p.context);

    assert.equal(p.click(p.button), false);
    assert.equal(p.box.querySelector('iframe'), null);
});
