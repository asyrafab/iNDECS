import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

class Node {
    children = [];
    nodes = {};
    dataset = {};
    listeners = {};
    attributes = {};

    querySelector(selector) { return this.nodes[selector] || null; }
    querySelectorAll() { return this.children.flatMap(node => node.children); }
    addEventListener(name, listener) { this.listeners[name] = listener; }
    emit(name, target = this) { return this.listeners[name]?.({ target, preventDefault() {} }); }
    closest() { return this; }
    setAttribute(name, value) { this.attributes[name] = value; }
    replaceChildren(...nodes) { this.children = nodes; }
    append(...nodes) { this.children.push(...nodes); }
}

async function participant() {
    const root = new Node();
    const elements = [
        'stage', 'items', 'return', 'page-input', 'hall-error', 'hall-status', 'item-reference', 'item-title',
        'views', 'paper-tools', 'page-label', 'paper-prev', 'paper-next',
    ];
    for (const element of elements) root.nodes[`[data-${element}]`] = new Node();
    const data = new Node();
    data.textContent = JSON.stringify({ mode: 'peserta', regionBbox: [100.33, 5.10, 100.60, 5.62], stateUrl: '/hall', agendasUrl: '/agendas' });
    const timers = [];
    const requests = [];
    const views = [];
    const agenda = { version: 1, items: [
        { id: 'first', position: 1, title: 'Item pertama', map_url: '/map', paper: { url: '/paper' } },
        { id: 'second', position: 2, title: 'Item kedua', map_url: '/second-map' },
    ] };
    let state = { revision: 1, visible_items: ['first', 'second'], version: 1, item: 'first', view: 'paper', page: 2, camera: null };
    const context = {
        AbortController, AbortSignal,
        Image: Node,
        URL: { createObjectURL: image => image, revokeObjectURL() {} },
        ol: { proj: { fromLonLat: lonlat => [...lonlat], toLonLat: lonlat => [...lonlat] } },
        document: { querySelector: selector => selector.startsWith('meta') ? { content: '' } : root, getElementById: () => data, createElement: () => new Node() },
        fetch: async (url, options) => {
            requests.push({ url, method: options.method || 'GET' });
            return {
                ok: true, headers: { get: () => '3' }, blob: async () => url,
                json: async () => url === '/hall' ? structuredClone(state) : url === '/agendas/1' ? agenda : { geometry: null, layers: [] },
            };
        },
        window: { setTimeout: fn => timers.push(fn), GisMap: { create() {
            const view = { center: null, zoom: null, cancelAnimations() {}, setCenter(value) { this.center = value; },
                setZoom(value) { this.zoom = value; }, getCenter() { return this.center; }, getZoom() { return this.zoom; } };
            const map = { getView: () => view, on: (name, handler) => { view[name] = handler; } };
            views.push(view);
            return { map, destroy() {} };
        } } },
    };
    vm.runInNewContext(readFileSync(new URL('../../public/js/nadi-hall.js', import.meta.url), 'utf8'), context);
    const settle = () => new Promise(resolve => setImmediate(resolve));
    await settle();

    return {
        element: name => root.querySelector(`[data-${name}]`), requests, views, settle,
        async advance(update) {
            state = { ...state, ...update, revision: state.revision + 1 };
            await timers.shift()();
            await settle();
        },
    };
}

test('participants follow the exact PDF page and map camera, browse locally, and rejoin the latest view', async () => {
    const ui = await participant();
    assert.equal(ui.element('page-label').textContent, 'Halaman 2 / 3');
    assert.equal(ui.element('stage').children[0].src, '/paper/pages/2');

    ui.element('paper-prev').emit('click');
    await ui.settle();
    await ui.advance({ page: 3 });
    assert.equal(ui.element('page-label').textContent, 'Halaman 1 / 3');
    assert.match(ui.element('hall-status').textContent, /Semak sendiri/);
    await ui.element('return').emit('click');
    await ui.settle();
    assert.equal(ui.element('stage').children[0].src, '/paper/pages/3');

    await ui.advance({ view: 'map', page: null, camera: { lon: 100.4, lat: 5.4, zoom: 17.25 } });
    assert.deepEqual(ui.views[0].center, [100.4, 5.4]);
    assert.equal(ui.views[0].zoom, 17.25);
    ui.views[0].setCenter([100.42, 5.42]);
    ui.views[0].setZoom(18);
    ui.views[0].moveend();
    await ui.advance({ camera: { lon: 100.41, lat: 5.41, zoom: 16.5 } });
    assert.deepEqual(ui.views[0].center, [100.42, 5.42]);
    assert.equal(ui.views[0].zoom, 18);
    await ui.advance({ item: 'second', view: 'summary', camera: null });
    assert.equal(ui.element('item-title').textContent, 'Item pertama');
    await ui.element('return').emit('click');
    assert.equal(ui.element('item-title').textContent, 'Item kedua');
    assert.equal(ui.element('return').hidden, true);
    assert.ok(ui.requests.every(request => request.method === 'GET'));
});

test('the chair can only open and submit confirmation for the currently endorsed proposal', async () => {
    const root = new Node();
    const panel = new Node();
    root.nodes['[data-decision-panel]'] = panel;
    for (const element of [
        'proposal-form', 'chair-actions', 'decision-message', 'decision-item', 'conditions-field', 'peraku',
        'decision-review', 'review-outcome', 'review-text', 'review-conditions', 'confirm-decision', 'confirm-submit', 'confirm-cancel',
    ]) panel.nodes[`[data-${element}]`] = new Node();
    const form = panel.querySelector('[data-proposal-form]');
    form.elements = { outcome: {}, text: {}, conditions: {} };
    form.nodes['button[type="submit"]'] = new Node();
    const approve = new Node();
    approve.dataset.outcome = 'approved_with_conditions';
    approve.textContent = 'Diluluskan dengan Syarat';
    const defer = new Node();
    defer.dataset.outcome = 'deferred';
    defer.textContent = 'Tangguh';
    panel.querySelector('[data-chair-actions]').querySelectorAll = () => [approve, defer];

    const requests = [];
    const proposal = { revision: 1, outcome: 'approved_with_conditions', text: 'Cadangan', conditions: 'Syarat asal' };
    let snapshot = { item: 'first', item_label: 'Item 1', presentation_revision: 2, is_chair: true, is_open: true, can_decide: false, proposal, peraku_id: null };
    const context = {
        document: { querySelector: selector => selector.startsWith('meta') ? { content: 'csrf' } : root,
            getElementById: () => ({ textContent: '{"decisionUrl":"/decision"}' }) },
        fetch: async (url, options) => {
            if (options.method === 'POST') requests.push({ url, body: JSON.parse(options.body) });
            return { ok: true, json: async () => structuredClone(snapshot) };
        },
    };
    vm.runInNewContext(readFileSync(new URL('../../public/js/nadi-decision.js', import.meta.url), 'utf8'), context);
    const settle = () => new Promise(resolve => setImmediate(resolve));
    const announce = async stamp => {
        root.listeners['nadi:decision-state']({ detail: { item: 'first', decision: { can_review: true, stamp } } });
        await settle();
    };

    await announce('draft');
    assert.equal(approve.disabled, true);
    snapshot = { ...snapshot, peraku_id: 12, can_decide: true };
    await announce('endorsed');
    assert.equal(approve.disabled, false);
    defer.emit('click');
    assert.equal(panel.querySelector('[data-confirm-decision]').hidden, true);
    approve.emit('click');
    assert.equal(panel.querySelector('[data-confirm-decision]').hidden, false);

    snapshot = { ...snapshot, proposal: { ...proposal, revision: 2, conditions: 'Syarat pindaan' }, peraku_id: null, can_decide: false };
    await announce('revised');
    assert.equal(approve.disabled, true);
    assert.equal(panel.querySelector('[data-confirm-decision]').hidden, true);
    panel.querySelector('[data-confirm-submit]').emit('click');
    assert.equal(requests.length, 0);

    snapshot = { ...snapshot, peraku_id: 13, can_decide: true };
    await announce('endorsed again');
    assert.equal(panel.querySelector('[data-review-conditions]').textContent, 'Syarat pindaan');
    approve.emit('click');
    panel.querySelector('[data-confirm-submit]').emit('click');
    await settle();
    assert.deepEqual(requests, [{ url: '/decision/confirm', body: {
        outcome: 'approved_with_conditions', peraku_id: 13, item: 'first', presentation_revision: 2, proposal_revision: 2,
    } }]);
});

test('STENO receives the exact confirmed terms without replacing unsaved notes', async () => {
    const root = new Node();
    const decision = new Node();
    decision.dataset.minuteDecisionUrl = '/minutes/first/decision';
    root.nodes = { '[data-minute-decision-url]': decision, '[data-minute-form]': new Node(), '[data-minute-actions]': new Node() };
    for (const name of ['pending', 'confirmed', 'decision-note', 'outcome', 'confirmed-at', 'decision-id', 'text', 'text-row', 'conditions', 'conditions-row']) {
        decision.nodes[`[data-minute-${name}]`] = new Node();
    }
    const refresh = new Node();
    decision.nodes['[data-refresh-minute-decision]'] = refresh;
    const form = root.querySelector('[data-minute-form]');
    const notes = new Node();
    notes.value = 'Ringkasan belum disimpan';
    form.nodes['[name="discussion"]'] = notes;
    const terms = 'Kemukakan pelan saliran.\nKekalkan akses sedia ada.';
    const context = {
        AbortSignal,
        document: { querySelector: () => root, hidden: false },
        window: { addEventListener() {}, setTimeout() {} },
        fetch: async () => ({ ok: true, json: async () => ({ decision: {
            id: 'decision-1', outcome_label: 'Diluluskan dengan Syarat', text: null, conditions: terms, confirmed_at: '01/12/2026 10:00',
        } }) }),
    };
    vm.runInNewContext(readFileSync(new URL('../../public/js/nadi-minutes.js', import.meta.url), 'utf8'), context);
    form.emit('input');
    await refresh.emit('click');

    assert.equal(decision.querySelector('[data-minute-pending]').hidden, true);
    assert.equal(decision.querySelector('[data-minute-confirmed]').hidden, false);
    assert.equal(decision.querySelector('[data-minute-conditions]').textContent, terms);
    assert.equal(notes.value, 'Ringkasan belum disimpan');
});
