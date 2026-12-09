// The morph swap (0.105) in the browser, as far as node can tell without a real DOM:
// - the nonce guard (HtmxAssets::NONCE_GUARD) runs before a morph swap: the vendored htmx reads the
//   answer back from htmx:beforeSwap before it swaps (an extension's handleSwap runs inside the
//   swap), and the guard drops a script or style without the answer's nonce from it, so idiomorph
//   never sees one;
// - the morph script (HtmxAssets::MORPH with the vendored idiomorph-ext.min.js) loads on a page
//   whose CSP forbids eval, defines the extension once per page (an answer carries it again), and
//   reads the swaps the driver writes (morph:outerHTML, morph:innerHTML) without eval; a config
//   object in hx-swap would need eval, which is why the driver writes none;
// - preflowMorphDefaults() keeps the focused field's value (ignoreActiveValue) and the typed value
//   of every field edited since its last answer (a save still waiting in the queue reads it when it
//   leaves), and makes a script in a morphed answer run again (idiomorph would only update the old
//   script's text);
// - once set up, every htmx request of the page names the morph script in the page-assets header,
//   so answers leave it out (ComponentEndpoint::PAGE_ASSETS_HEADER).
// Run: node --test packages/htmx/tests/js/morph.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const ASSETS_PHP = readFileSync(new URL('../../src/HtmxAssets.php', import.meta.url), 'utf8');
const HTMX = readFileSync(new URL('../../assets/htmx.min.js', import.meta.url), 'utf8');
const EXTENSION = readFileSync(new URL('../../assets/idiomorph-ext.min.js', import.meta.url), 'utf8');

/** A JS constant of HtmxAssets (a nowdoc), as the PHP class holds it. */
function phpScript(name) {
    const found = ASSETS_PHP.match(new RegExp(`const (?:string )?${name} = <<<'JS'\\n([\\s\\S]*?)\\nJS;`));
    assert.ok(found, `HtmxAssets::${name} is a JS nowdoc`);
    return found[1];
}

const HEADER = 'X-Preflow-Page-Assets';

/** The morph script as HtmxAssets::requireMorph() adds it (without the call when $call is false). */
function morphScript(call = true) {
    // '</' written '<\/' (the same string in JS), so nothing looking for </body> finds one inside.
    const script = phpScript('MORPH').replace('/*idiomorph-ext*/', () => EXTENSION.replaceAll('</', '<\\/'));
    return call ? script + `\npreflowMorph('${HEADER}', 'preflow-htmx-morph', '--component');` : script;
}

/**
 * A <template> good enough for the nonce guard: innerHTML is split into text and the <script> and
 * <style> elements in it; content.querySelectorAll('script, style') finds those; innerHTML writes
 * them back.
 */
function fakeTemplate() {
    let parts = [];
    const element = (tag, attrs, body) => {
        const el = {
            tagName: tag.toUpperCase(),
            attrs,
            body,
            getAttribute: (name) => (name in attrs ? attrs[name] : null),
            setAttribute: (name, value) => { attrs[name] = String(value); },
        };
        el.parentNode = { removeChild: (child) => { parts = parts.filter((p) => p !== child); } };
        return el;
    };
    const template = {
        set innerHTML(html) {
            parts = [];
            let at = 0;
            for (const m of html.matchAll(/<(script|style)\b([^>]*)>([\s\S]*?)<\/\1>/gi)) {
                parts.push(html.slice(at, m.index));
                const attrs = {};
                for (const a of m[2].matchAll(/([^\s=]+)(?:="([^"]*)")?/g)) { attrs[a[1]] = a[2] ?? ''; }
                parts.push(element(m[1], attrs, m[3]));
                at = m.index + m[0].length;
            }
            parts.push(html.slice(at));
        },
        get innerHTML() {
            return parts.map((p) => (typeof p === 'string' ? p
                : `<${p.tagName.toLowerCase()}${Object.entries(p.attrs).map(([k, v]) => ` ${k}="${v}"`).join('')}>${p.body}</${p.tagName.toLowerCase()}>`)).join('');
        },
        content: { querySelectorAll: () => parts.filter((p) => typeof p !== 'string') },
    };
    return template;
}

test('nonce guard still runs before a morph swap', () => {
    // 1. The vendored htmx fires htmx:beforeSwap, takes the answer back from the event, and only
    //    then swaps it: the swap (whose default branch asks the extensions' handleSwap) gets the
    //    answer the guard left. Pinned for htmx 2.0.11: a new htmx needs this checked again.
    const order = HTMX.match(/"htmx:beforeSwap",(\w+)\)\)return;[^;]*;(\w+)=\1\.serverResponse;([\s\S]{0,1200}?)\b(\w+)\(\w+,\2,\w+,\{select:/);
    assert.ok(order, 'htmx reads serverResponse back from htmx:beforeSwap, then swaps that value');
    const styled = HTMX.match(/default:var \w+=\w+\(\w+\);for\(let \w+=0;\w+<\w+\.length;\w+\+\+\)\{const \w+=\w+\[\w+\];try\{const \w+=\w+\.handleSwap\(/);
    assert.ok(styled, "a swap style htmx doesn't know (morph:…) goes to the extensions' handleSwap");

    // 2. The guard, on the htmx:beforeSwap of a morph answer: a script or style without the answer's
    //    nonce is dropped; the answer's own stay (styles get the page nonce).
    const listeners = {};
    const context = vm.createContext({
        document: {
            addEventListener: (type, fn) => { (listeners[type] ||= []).push(fn); },
            createElement: (tag) => { assert.equal(tag, 'template'); return fakeTemplate(); },
        },
        DOMParser: function () { throw new Error('not a whole document'); },
        htmx: { config: { inlineStyleNonce: 'page-nonce' } },
    });
    context.window = context;
    vm.runInContext(phpScript('NONCE_GUARD'), context);
    assert.equal(listeners['htmx:beforeSwap'].length, 1);

    const detail = {
        serverResponse: '<input id="Box-1-a" name="a" value="saved">'
            + '<script nonce="answer-nonce">preflowBusyMarker("preflow-busy");</script>'
            + '<script>stolen()</script><script nonce="guessed">stolen()</script>'
            + '<style nonce="answer-nonce">.a{}</style><style>.evil{}</style>',
        xhr: { getResponseHeader: (name) => (name === 'HX-Nonce' ? 'answer-nonce' : null) },
        requestConfig: { elt: { getAttribute: (n) => (n === 'hx-swap' ? 'morph:innerHTML' : null) } },
    };
    listeners['htmx:beforeSwap'][0]({ detail });
    assert.equal(
        detail.serverResponse,
        '<input id="Box-1-a" name="a" value="saved">'
            + '<script nonce="answer-nonce">preflowBusyMarker("preflow-busy");</script>'
            + '<style nonce="page-nonce">.a{}</style>',
        'what the morph gets: only the answer\'s own script and style',
    );
});

/** A context like a page whose CSP has no 'unsafe-eval': Function() and eval() throw. */
function page() {
    const defined = [];
    const listeners = {};
    const document = { fields: [], addEventListener: (type, fn) => { (listeners[type] ||= []).push(fn); }, querySelectorAll() { return this.fields; } };
    const context = vm.createContext({ document, htmx: { defineExtension: (name, ext) => defined.push([name, ext]) } }, { codeGeneration: { strings: false } });
    context.window = context;
    return { context, defined, listeners };
}

test('the morph extension loads where a CSP forbids eval, once per page', () => {
    const { context, defined, listeners } = page();
    vm.runInContext(morphScript(), context);
    vm.runInContext(morphScript(), context); // an answer that carries the script again
    assert.equal(defined.length, 1, 'defined once');
    const [name, ext] = defined[0];
    assert.equal(name, 'morph', 'hx-ext="morph"');
    assert.equal(vm.runInContext('typeof Idiomorph', context), 'undefined', "preflow's idiomorph stays inside preflowMorph()");
    assert.equal(listeners['htmx:configRequest'].length, 1, 'one listener, not one per answer');
    assert.equal(listeners['htmx:beforeSend'].length, 1);

    // The swaps the driver writes are read without eval.
    assert.equal(ext.isInlineSwap('morph:outerHTML'), true, 'self: the component itself is morphed');
    assert.equal(ext.isInlineSwap('morph:innerHTML'), false, "a region: the region's contents");
    // A config object in hx-swap goes through Function(): refused here, as by the page's CSP.
    assert.throws(() => ext.isInlineSwap('morph:{ignoreActiveValue:true}'), (e) => e.name === 'EvalError');
});

test('the inlined extension has no closing-tag text and still works', () => {
    const script = morphScript();
    assert.ok(EXTENSION.includes('"</template></body>"'), 'the vendored file has one, in a string');
    assert.ok(!script.includes('</'), 'no </body> for a toolbar or injectInto() to write into');
    // '<\/' in a JS string is '</': the escaped literal means the same.
    assert.equal(vm.runInNewContext('"<template>"+"x"+"<\\/template><\\/body>"'), '<template>x</template></body>');
});

test('once set up, the page tells its component calls that it has the morph script', () => {
    const { context, listeners } = page();
    vm.runInContext(morphScript(), context);
    const configure = listeners['htmx:configRequest'][0];
    for (const path of ['/--component/action', '/de/--component/action?x=1', 'https://example.com/t/acme/--component/render']) {
        const detail = { path, headers: { 'HX-Request': 'true' } };
        configure({ detail });
        assert.deepEqual(detail.headers, { 'HX-Request': 'true', [HEADER]: 'preflow-htmx-morph' }, path);
    }
    const own = { path: '/--component/action', headers: { [HEADER]: 'preflow-other' } };
    configure({ detail: own });
    assert.equal(own.headers[HEADER], 'preflow-other, preflow-htmx-morph', 'added to what is there');
    for (const path of ['/search', '/--components/x', '/a--component/x', '/?q=/--component/x']) {
        const detail = { path, headers: {} };
        configure({ detail });
        assert.deepEqual(detail.headers, {}, `not a component call: ${path}`);
    }
    configure({ detail: {} }); // no headers: nothing to do
});

test("the morph script gives preflow's idiomorph its defaults", () => {
    const { context } = page();
    vm.runInContext(morphScript(false), context);
    const seen = [];
    const own = context.preflowMorphDefaults;
    context.preflowMorphDefaults = (defaults, doc) => { seen.push([defaults, doc]); own(defaults, doc); };
    vm.runInContext(`preflowMorph('${HEADER}', 'preflow-htmx-morph', '--component');`, context);
    assert.equal(seen.length, 1);
    const [defaults, doc] = seen[0];
    assert.equal(doc, context.document);
    assert.equal(defaults.morphStyle, 'outerHTML', "idiomorph's own defaults object");
    assert.equal(defaults.ignoreActiveValue, true, 'the focused field keeps its value (and so its caret and selection)');
    assert.equal(defaults.restoreFocus, true, 'idiomorph puts the focus back where it was');
    assert.equal(typeof defaults.callbacks.beforeAttributeUpdated, 'function');
});

/** Fake nodes: just what the callbacks read. */
function field(nodeName, props = {}) {
    return { nodeName, type: '', getAttribute(n) { return n === 'type' ? (this.typeAttr ?? null) : null; }, ...props };
}

function defaultsIn(context) {
    vm.runInContext(morphScript(false), context);
    const imported = [];
    const doc = { importNode: (node, deep) => { const copy = { copyOf: node, deep }; imported.push(copy); return copy; } };
    const defaults = { callbacks: { beforeNodeMorphed: () => {}, beforeAttributeUpdated: () => {} } };
    context.preflowMorphDefaults(defaults, doc);
    return { defaults, imported };
}

test('a script in a morphed answer runs again; other nodes morph as usual', () => {
    const { context } = page();
    const { defaults, imported } = defaultsIn(context);
    const morphed = defaults.callbacks.beforeNodeMorphed;

    const inserted = [];
    const node = (nodeName, type = null) => ({
        nodeName,
        type: type ?? '',
        getAttribute: (n) => (n === 'type' ? type : null),
        nextSibling: { next: true },
        parentNode: { insertBefore: (n, before) => inserted.push([n, before]) },
    });

    const old = node('SCRIPT');
    const answer = node('SCRIPT');
    assert.equal(morphed(old, answer), false, 'the old script is left as it is (its text would change, but never run)');
    assert.equal(imported.length, 1);
    assert.equal(imported[0].copyOf, answer, "a copy of the answer's script (htmx's copy, with the page nonce)");
    assert.equal(imported[0].deep, true);
    assert.deepEqual(inserted, [[imported[0], old.nextSibling]], 'inserted after the old one: it runs, and the morph goes on after it');

    for (const type of ['module', 'text/javascript', '']) {
        assert.equal(morphed(node('SCRIPT', type), node('SCRIPT', type)), false, `type "${type}" runs`);
    }
    inserted.length = 0;
    // What htmx runs, compared as htmx does (case-sensitive): other types are morphed in place.
    for (const type of ['application/json', 'TEXT/JAVASCRIPT']) {
        assert.notEqual(morphed(node('SCRIPT', type), node('SCRIPT', type)), false, `type "${type}": morphed in place`);
    }
    assert.notEqual(morphed(node('DIV'), node('SCRIPT')), false);
    assert.equal(inserted.length, 0);

    // A copy that fails to go in never stops the morph of the rest.
    const failing = node('SCRIPT');
    failing.parentNode = { insertBefore: () => { throw new Error('refused'); } };
    assert.equal(morphed(failing, node('SCRIPT')), false);
});

test('an edited field keeps its typed value until an answer has it; a waiting save sends what was typed', () => {
    const { context, listeners } = page();
    vm.runInContext(morphScript(), context);
    const { defaults } = defaultsIn(context);
    const keep = (attr, el) => defaults.callbacks.beforeAttributeUpdated(attr, el, 'update') === false;
    const morphed = defaults.callbacks.beforeNodeMorphed;

    // B: typed "22" (rendered ""), its save waits in the queue (not sent): A's answer, which still
    // renders B empty, must not put "" back, or the waiting save would read "" when it leaves.
    const b = field('INPUT', { type: 'text', value: '22', defaultValue: '' });
    assert.notEqual(morphed(b, field('INPUT', { type: 'text', value: '', defaultValue: '' })), false, 'the field itself is morphed');
    assert.equal(keep('value', b), true, 'edited, answer not in: kept');
    assert.equal(b.defaultValue, '', 'still edited');

    // An untouched field takes the answer's value.
    assert.equal(keep('value', field('INPUT', { type: 'text', value: '5', defaultValue: '5' })), false);
    // Other attributes of an edited field are updated as usual.
    assert.equal(keep('class', b), false);

    // B's save leaves with "22" (htmx:beforeSend), the server normalises it to "22.0": its answer wins.
    listeners['htmx:beforeSend'][0]({ detail: { elt: b } });
    assert.equal(keep('value', b), false, 'sent as it is now: the answer has it');
    // Typed again after the save left: kept until an answer has that.
    b.value = '23';
    assert.equal(keep('value', b), true);

    // An answer that renders what the field holds makes it clean again (its default is the answer's).
    const c = field('INPUT', { type: 'text', value: '7', defaultValue: '' });
    morphed(c, field('INPUT', { type: 'text', value: '7', defaultValue: '7' }));
    assert.equal(c.defaultValue, '7');
    assert.equal(keep('value', c), false);

    // A textarea; a checkbox (checked); an option of a select (selected); a form sends its fields.
    assert.equal(keep('value', field('TEXTAREA', { value: 'typed', defaultValue: '' })), true);
    const box = field('INPUT', { type: 'checkbox', checked: true, defaultChecked: false, value: 'on', defaultValue: 'on' });
    assert.equal(keep('checked', box), true);
    assert.equal(keep('value', box), false, "a checkbox's value is not typed");
    const option = field('OPTION', { selected: true, defaultSelected: false });
    assert.equal(keep('selected', option), true);
    const select = field('SELECT', { options: [option] });
    const text = field('INPUT', { type: 'text', value: 'x', defaultValue: '' });
    listeners['htmx:beforeSend'][0]({ detail: { elt: field('FORM', { elements: [select, text, box] }) } });
    assert.equal(keep('selected', option), false, "the form's select was sent");
    assert.equal(keep('value', text), false);
    assert.equal(keep('checked', box), false);
    // A file field or a hidden one is never kept (nothing typed; a hidden value is the page's).
    assert.equal(keep('value', field('INPUT', { type: 'hidden', value: 'a', defaultValue: 'a' })), false);
    assert.equal(keep('value', field('INPUT', { type: 'file', value: 'C:\\\\f', defaultValue: '' })), false);
    listeners['htmx:beforeSend'][0]({ detail: {} }); // no element: nothing to do
});

/** FormData as htmx's requestConfig.formData: forEach(value, name). */
function formData(pairs) {
    return { forEach: (fn) => pairs.forEach(([name, value]) => fn(value, name)) };
}

test('fields a request carried without being its element take their answer too', () => {
    const { context, listeners } = page();
    vm.runInContext(morphScript(), context);
    const { defaults } = defaultsIn(context);
    const keep = (attr, el) => defaults.callbacks.beforeAttributeUpdated(attr, el, 'update') === false;
    const sent = (detail) => listeners['htmx:beforeSend'][0]({ detail });

    // A button inside a form posts: htmx sends the form's fields. "milk" typed, Add clicked, the
    // answer renders the input empty: it must be cleared.
    const item = field('INPUT', { type: 'text', name: 'item', value: 'milk', defaultValue: '' });
    const note = field('INPUT', { type: 'text', name: 'note', value: 'x', defaultValue: '' });
    const button = field('BUTTON', { form: { elements: [item, note] } });
    sent({ elt: button, requestConfig: { verb: 'post', formData: formData([['item', 'milk'], ['note', 'x']]) } });
    assert.equal(keep('value', item), false, 'sent with the form: the answer wins');
    assert.equal(keep('value', note), false);

    // A get from a button in a form sends no form fields: they stay kept.
    const typed = field('INPUT', { type: 'text', name: 'q', value: 'typed', defaultValue: '' });
    sent({ elt: field('BUTTON', { form: { elements: [typed] } }), requestConfig: { verb: 'get', formData: formData([]) } });
    assert.equal(keep('value', typed), true);

    // A button with hx-include of a field (include: 'item'): htmx sends it by name.
    const included = field('INPUT', { type: 'text', name: 'row', value: 'eggs', defaultValue: '' });
    const other = field('INPUT', { type: 'text', name: 'row', value: 'not sent', defaultValue: '' });
    const unnamed = field('INPUT', { type: 'text', name: 'free', value: 'mine', defaultValue: '' });
    const box = field('INPUT', { type: 'checkbox', name: 'done', value: 'on', checked: true, defaultChecked: false });
    const off = field('INPUT', { type: 'checkbox', name: 'done', value: 'later', checked: false, defaultChecked: true });
    context.document.fields = [included, other, unnamed, box, off];
    sent({ elt: field('BUTTON', {}), requestConfig: { verb: 'post', formData: formData([['row', 'eggs'], ['done', 'on']]) } });
    assert.equal(keep('value', included), false, 'sent by name with its value: the answer wins');
    assert.equal(keep('value', other), true, 'same name, a value that was not sent: still kept');
    assert.equal(keep('value', unnamed), true, 'not sent: kept');
    assert.equal(keep('checked', box), false, 'a checked box whose value went');
    assert.equal(keep('checked', off), false, 'an unchecked box of a sent name: its state went too (by absence)');

    // The reported flow still works: B typed, left, its save waiting, not sent.
    const b = field('INPUT', { type: 'text', name: 'h_b', value: '22', defaultValue: '' });
    context.document.fields = [b];
    sent({ elt: field('INPUT', { type: 'text', name: 'h_a', value: '11', defaultValue: '' }), requestConfig: { verb: 'post', formData: formData([['h_a', '11']]) } });
    assert.equal(keep('value', b), true);
});
