// The analytics page script (resources/script.js): it sums the time the page is visible, notes
// whether the visitor scrolled, typed, clicked or touched, and sends both once with
// navigator.sendBeacon when the page is hidden or left, carrying the token of its script tag.
// Run: node --test packages/analytics/tests/js/script.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const SCRIPT = readFileSync(fileURLToPath(new URL('../../resources/script.js', import.meta.url)), 'utf8');

/** A page with stubbed document, window, navigator and performance; the script runs in it. */
function page({ token = 'TOKEN.SIG', visibility = 'visible', hosts = 'example.test www.example.test', downloads = 'pdf zip mp3', src = 'https://example.test/--p/s.js' } = {}) {
    const listeners = { window: {}, document: {} };
    const on = (target) => (type, fn, options) => {
        (listeners[target][type] ??= []).push({ fn, options });
    };
    const sent = [];
    const clock = { now: 1000 };
    const document = {
        currentScript: token === null ? null : { src, dataset: token === 'absent' ? {} : { analytics: token, hosts, downloads } },
        visibilityState: visibility,
        addEventListener: on('document'),
    };
    const sandbox = {
        document,
        navigator: { sendBeacon: (url, body) => { sent.push({ url, body: Object.fromEntries(body) }); return true; } },
        performance: { now: () => clock.now },
        URLSearchParams,
        Math,
        addEventListener: on('window'),
    };
    sandbox.window = sandbox;
    const fire = (target, type) => {
        for (const { fn, options } of [...(listeners[target][type] ?? [])]) {
            fn({ type });
            if (options && options.once) {
                listeners[target][type] = listeners[target][type].filter((l) => l.fn !== fn);
            }
        }
    };
    vm.runInNewContext(SCRIPT, sandbox);
    return {
        sent,
        listeners,
        wait(ms) { clock.now += ms; },
        hide() { document.visibilityState = 'hidden'; fire('document', 'visibilitychange'); },
        show() { document.visibilityState = 'visible'; fire('document', 'visibilitychange'); },
        leave() { fire('window', 'pagehide'); },
        on(type) { fire('window', type); },
        /** A click on a link (null: on something that is not in a link), through the capturing document listener. */
        click(href) {
            const link = href === null ? null : Object.assign(new URL(href, 'https://example.test/'), {});
            const target = { closest: (sel) => (sel === 'a[href]' ? link : null) };
            for (const { fn } of listeners.document.click ?? []) {
                fn({ type: 'click', target });
            }
        },
    };
}

test('minified file is at most 1536 bytes, uses no storage and no cookie', () => {
    assert.ok(Buffer.byteLength(SCRIPT) <= 1536, `${Buffer.byteLength(SCRIPT)} bytes`);
    assert.doesNotMatch(SCRIPT, /cookie|localStorage|sessionStorage|indexedDB/i);
    assert.doesNotMatch(SCRIPT, /^\s*\(/, 'no leading-( IIFE (joined with other scripts it would call the one before)');
});

test('sends once on pagehide with the token, the visible time and engaged 0', () => {
    const p = page();
    p.wait(2500);
    p.leave();
    p.leave();
    assert.equal(p.sent.length, 1);
    assert.equal(p.sent[0].url, 'https://example.test/--p/e');
    assert.deepEqual(p.sent[0].body, { t: 'TOKEN.SIG', left: '2500', engaged: '0' });
});

// Only the file name at the end becomes the beacon: a host or path that contains "s.js" stays as it is,
// or the beacon would go to another site (news.jsx.test would become newex.test).
test('the beacon url replaces only the trailing s.js', () => {
    const p = page({ src: 'https://news.jsx.test/--p/s.js' });
    p.leave();
    assert.equal(p.sent[0].url, 'https://news.jsx.test/--p/e');
    const q = page({ src: 'https://example.test/s.jsdocs/--p/s.js' });
    q.leave();
    assert.equal(q.sent[0].url, 'https://example.test/s.jsdocs/--p/e');
});

test('sends on the first hidden and not again on pagehide or a later hidden', () => {
    const p = page();
    p.wait(1200);
    p.hide();
    assert.equal(p.sent.length, 1);
    assert.equal(p.sent[0].body.left, '1200');
    p.show();
    p.wait(5000);
    p.hide();
    p.leave();
    assert.equal(p.sent.length, 1);
});

test('left excludes hidden time', () => {
    const p = page({ visibility: 'hidden' });
    p.wait(10000); // opened in a background tab
    p.show();
    p.wait(3000);
    p.leave();
    assert.equal(p.sent.length, 1);
    assert.equal(p.sent[0].body.left, '3000');
});

test('left excludes the time after it was hidden when pagehide comes later', () => {
    const p = page();
    p.wait(800);
    p.leave();
    p.wait(60000);
    p.hide();
    assert.equal(p.sent[0].body.left, '800');
});

test('engaged is 1 after a scroll, a key, a click or a touch', () => {
    for (const type of ['scroll', 'keydown', 'click', 'touchstart']) {
        const p = page();
        const opts = p.listeners.window[type]?.[0]?.options;
        assert.ok(opts && opts.passive, `${type} listener is passive`);
        p.on(type);
        p.leave();
        assert.equal(p.sent[0].body.engaged, '1', type);
    }
});

test('left is whole milliseconds, capped at 1800000', () => {
    const p = page();
    p.wait(1800000 + 99999.6);
    p.leave();
    assert.equal(p.sent[0].body.left, '1800000');
    const q = page();
    q.wait(1234.6);
    q.leave();
    assert.equal(q.sent[0].body.left, '1235');
});

// A request that would not be counted gets no tag, or (a stored page filled for it) data-analytics="".
test('without a token it does nothing', () => {
    for (const token of [null, '', 'absent']) {
        const p = page({ token });
        p.wait(1000);
        p.leave();
        p.on('scroll');
        p.hide();
        assert.equal(p.sent.length, 0);
        assert.deepEqual(p.listeners, { window: {}, document: {} }, 'no listener either');
    }
});

test('outbound click sends ev=outbound with host and path, no query', () => {
    const p = page();
    p.click('https://other.example/some/page?secret=1#frag');
    assert.deepEqual(p.sent, [{ url: 'https://example.test/--p/e', body: { t: 'TOKEN.SIG', ev: 'outbound', url: 'other.example/some/page' } }]);
});

test('the capturing click listener is on the document', () => {
    const p = page();
    assert.equal(p.listeners.document.click.length, 1);
    assert.equal(p.listeners.document.click[0].options, true);
});

test('link to a data-hosts host is not outbound', () => {
    const p = page();
    p.click('https://www.example.test/about');
    p.click('/relative/page');
    p.click('https://EXAMPLE.test/other');
    assert.deepEqual(p.sent, []);
});

test('pdf link on the site sends ev=download, also from a data-hosts host, any case', () => {
    const p = page();
    p.click('/files/Report.PDF?x=1');
    p.click('https://www.example.test/a/b.zip');
    assert.deepEqual(p.sent.map((m) => m.body), [
        { t: 'TOKEN.SIG', ev: 'download', url: 'example.test/files/Report.PDF' },
        { t: 'TOKEN.SIG', ev: 'download', url: 'www.example.test/a/b.zip' },
    ]);
});

test('an outbound link to a download is outbound; an extension not listed is nothing', () => {
    const p = page();
    p.click('https://cdn.test/a.pdf');
    p.click('/file.docx');
    assert.deepEqual(p.sent.map((m) => m.body.ev), ['outbound']);
});

test('link without http(s) (mailto:, tel:, #anchor) sends nothing, nor does a click outside a link', () => {
    const p = page();
    p.click('mailto:someone@other.example');
    p.click('tel:+41000000000');
    p.click('javascript:void(0)');
    p.click('#top');
    p.click(null);
    assert.deepEqual(p.sent, []);
});

test('the url is cut to 200 characters, and clicks do not use up the leave report', () => {
    const p = page();
    p.click('https://other.example/' + 'a'.repeat(300));
    assert.equal(p.sent[0].body.url.length, 200);
    p.leave();
    assert.equal(p.sent.length, 2);
    assert.equal(p.sent[1].body.left, '0');
});
