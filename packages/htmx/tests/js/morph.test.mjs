// The morph swap (0.105) in the browser, as far as node can tell without a real DOM:
// - the nonce guard (HtmxAssets::NONCE_GUARD) runs before a morph swap: the vendored htmx reads the
//   answer back from htmx:beforeSwap before it swaps (an extension's handleSwap runs inside the
//   swap), and the guard drops a script or style without the answer's nonce from it, so idiomorph
//   never sees one;
// - the morph script (HtmxAssets::MORPH with the vendored idiomorph-ext.min.js) loads on a page
//   whose CSP forbids eval, defines the extension once per page (an answer carries it again), and
//   reads the swaps the driver writes (morph:outerHTML, morph:innerHTML) without eval; a config
//   object in hx-swap would need eval, which is why the driver writes none;
// - preflowMorphDefaults() keeps the focused field's value (ignoreActiveValue) and makes a script
//   in a morphed answer run again (idiomorph would only update the old script's text).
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

/** The morph script as HtmxAssets::requireMorph() adds it (without the call when $call is false). */
function morphScript(call = true) {
    const script = phpScript('MORPH').replace('/*idiomorph-ext*/', () => EXTENSION);
    return call ? script + '\npreflowMorph();' : script;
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
    const context = vm.createContext({ document: {}, htmx: { defineExtension: (name, ext) => defined.push([name, ext]) } }, { codeGeneration: { strings: false } });
    context.window = context;
    return { context, defined };
}

test('the morph extension loads where a CSP forbids eval, once per page', () => {
    const { context, defined } = page();
    vm.runInContext(morphScript(), context);
    vm.runInContext(morphScript(), context); // an answer carries the script again
    assert.equal(defined.length, 1, 'defined once');
    const [name, ext] = defined[0];
    assert.equal(name, 'morph', 'hx-ext="morph"');
    assert.equal(vm.runInContext('typeof Idiomorph', context), 'undefined', "preflow's idiomorph stays inside preflowMorph()");

    // The swaps the driver writes are read without eval.
    assert.equal(ext.isInlineSwap('morph:outerHTML'), true, 'self: the component itself is morphed');
    assert.equal(ext.isInlineSwap('morph:innerHTML'), false, "a region: the region's contents");
    // A config object in hx-swap goes through Function(): refused here, as by the page's CSP.
    assert.throws(() => ext.isInlineSwap('morph:{ignoreActiveValue:true}'), (e) => e.name === 'EvalError');
});

test("the morph script gives preflow's idiomorph its defaults", () => {
    const { context } = page();
    vm.runInContext(morphScript(false), context);
    const seen = [];
    const own = context.preflowMorphDefaults;
    context.preflowMorphDefaults = (defaults, doc) => { seen.push([defaults, doc]); own(defaults, doc); };
    vm.runInContext('preflowMorph();', context);
    assert.equal(seen.length, 1);
    const [defaults, doc] = seen[0];
    assert.equal(doc, context.document);
    assert.equal(defaults.morphStyle, 'outerHTML', "idiomorph's own defaults object");
    assert.equal(defaults.ignoreActiveValue, true, 'the focused field keeps its value (and so its caret and selection)');
    assert.equal(defaults.restoreFocus, true, 'idiomorph puts the focus back where it was');
});

test('a script in a morphed answer runs again; other nodes morph as usual', () => {
    const { context } = page();
    vm.runInContext(morphScript(false), context);
    const imported = [];
    const doc = { importNode: (node, deep) => { const copy = { copyOf: node, deep }; imported.push(copy); return copy; } };
    const defaults = { callbacks: { beforeNodeMorphed: () => {} } };
    context.preflowMorphDefaults(defaults, doc);
    const morphed = defaults.callbacks.beforeNodeMorphed;

    const inserted = [];
    const node = (nodeName, type = null) => ({
        nodeName,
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

    for (const type of ['module', 'text/javascript', 'TEXT/JAVASCRIPT', '']) {
        assert.equal(morphed(node('SCRIPT', type), node('SCRIPT', type)), false, `type "${type}" runs`);
    }
    inserted.length = 0;
    assert.notEqual(morphed(node('SCRIPT', 'application/json'), node('SCRIPT', 'application/json')), false, 'data, not code: morphed in place');
    assert.notEqual(morphed(node('INPUT'), node('INPUT')), false, 'a field is morphed (and keeps its node)');
    assert.notEqual(morphed(node('DIV'), node('SCRIPT')), false);
    assert.equal(inserted.length, 0);
});
