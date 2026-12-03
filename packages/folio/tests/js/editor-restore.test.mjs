// Back to an editor from the back/forward cache (0.102): since Save draft and Publish keep the editor
// open, the browser's back button after a save brings back the page from before it, with the old
// "_version". The next save would then be refused as a conflict ("Someone else changed this
// record"). So an editor restored from the cache (pageshow with persisted) loads itself again.
// Run: node --test packages/folio/tests/js/*.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { createWindow, load } from './fake-dom.mjs';

const ADMIN_JS = fileURLToPath(new URL('../../assets/admin.js', import.meta.url));

function page(withEditor) {
    const w = createWindow({ body: { 'data-folio-prefix': '/folio' } });
    const doc = w.document;
    const reloads = [];
    w.location.reload = () => { reloads.push(true); };
    if (withEditor) {
        const wrap = doc.body.appendChild(doc.createElement('div'));
        wrap.className = 'folio-form';
        const form = wrap.appendChild(doc.createElement('form'));
        form.setAttribute('id', 'folio-record');
        const version = form.appendChild(doc.createElement('input'));
        version.setAttribute('type', 'hidden');
        version.setAttribute('name', '_version');
        version.name = '_version';
        version.value = '3';
    }
    load(w, ADMIN_JS);
    const show = (persisted) => (w.listeners.pageshow || []).forEach((fn) => fn({ persisted }));
    return { w, reloads, show };
}

test('an editor restored from the back/forward cache loads itself again', () => {
    const p = page(true);
    p.show(true);
    assert.equal(p.reloads.length, 1);
});

test('a first load (not from the cache) does not reload', () => {
    const p = page(true);
    p.show(false);
    assert.equal(p.reloads.length, 0);
});

test('a page without an editor (a list) is kept as the cache restored it', () => {
    const p = page(false);
    p.show(true);
    assert.equal(p.reloads.length, 0);
});

test('booting twice listens once', () => {
    const p = page(true);
    load(p.w, ADMIN_JS);
    p.show(true);
    assert.ok(p.reloads.length <= 1, 'one reload, not one per boot: ' + p.reloads.length);
});
